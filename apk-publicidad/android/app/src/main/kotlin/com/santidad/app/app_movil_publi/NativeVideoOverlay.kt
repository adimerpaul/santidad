package com.santidad.app.app_movil_publi

import android.app.Activity
import android.graphics.Color
import android.graphics.Matrix
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.net.Uri
import android.os.Handler
import android.os.Looper
import android.util.Log
import android.util.TypedValue
import android.view.Gravity
import android.view.TextureView
import android.view.View
import android.view.ViewGroup
import android.widget.FrameLayout
import android.widget.TextView
import androidx.annotation.OptIn
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale
import androidx.media3.common.AudioAttributes
import androidx.media3.common.C
import androidx.media3.common.MediaItem
import androidx.media3.common.PlaybackException
import androidx.media3.common.PlaybackParameters
import androidx.media3.common.Player
import androidx.media3.common.VideoSize
import androidx.media3.common.util.UnstableApi
import androidx.media3.exoplayer.DefaultLoadControl
import androidx.media3.exoplayer.DefaultRenderersFactory
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.SeekParameters
import androidx.media3.exoplayer.analytics.AnalyticsListener
import io.flutter.plugin.common.MethodCall
import io.flutter.plugin.common.MethodChannel
import java.io.File

/**
 * Reproductor de video nativo basado en AndroidX Media3 (ExoPlayer) montado
 * directamente sobre la jerarquia Android de MainActivity.
 *
 * Usa un unico TextureView persistente oculto mediante View.INVISIBLE cuando
 * hay imagenes o dialogos, evitando por completo el bloqueo sincronico
 * "Detaching surface timed out" en Android TV economicos.
 */
@OptIn(UnstableApi::class)
class NativeVideoOverlay(
    private val activity: Activity,
    private val channel: MethodChannel,
) {
    companion object {
        private const val TAG = "SantidadVideo"
    }

    private val mainHandler = Handler(Looper.getMainLooper())
    private val container = FrameLayout(activity).apply {
        layoutParams = FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT,
        )
        visibility = View.INVISIBLE
        background = null
        isFocusable = false
        isFocusableInTouchMode = false
        isClickable = false
    }

    private val textureView = TextureView(activity).apply {
        layoutParams = FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.MATCH_PARENT,
            ViewGroup.LayoutParams.MATCH_PARENT,
        )
        isOpaque = false
        alpha = 0.01f
        isFocusable = false
        isFocusableInTouchMode = false
        isClickable = false
        addOnLayoutChangeListener { _, _, _, _, _, _, _, _, _ ->
            applyTransform()
        }
    }

    private val clockFormat = SimpleDateFormat("HH:mm", Locale.getDefault())
    private val clockDensity = activity.resources.displayMetrics.density
    private val clockMarginPx = (14f * clockDensity).toInt()
    private val clockView = TextView(activity).apply {
        setTextColor(Color.WHITE)
        setTextSize(TypedValue.COMPLEX_UNIT_SP, 18f)
        typeface = Typeface.create(Typeface.MONOSPACE, Typeface.BOLD)
        val hPad = (12f * clockDensity).toInt()
        val vPad = (6f * clockDensity).toInt()
        setPadding(hPad, vPad, hPad, vPad)
        background = GradientDrawable().apply {
            setColor(0x99000000.toInt())
            cornerRadius = 10f * clockDensity
            setStroke((1f * clockDensity).toInt().coerceAtLeast(1), 0x33FFFFFF)
        }
        isFocusable = false
        isFocusableInTouchMode = false
        isClickable = false
        visibility = View.INVISIBLE
        text = clockFormat.format(Date())
        addOnLayoutChangeListener { _, _, _, _, _, _, _, _, _ ->
            positionClockView()
        }
    }

    private val clockTicker = object : Runnable {
        override fun run() {
            val formatted = clockFormat.format(Date())
            if (clockView.text.toString() != formatted) {
                clockView.text = formatted
            }
            mainHandler.postDelayed(this, 5000L)
        }
    }

    private var attached = false
    private var exoPlayer: ExoPlayer? = null
    private var currentGeneration = 0
    private var currentPath: String? = null
    private var rotationTurns = 1
    private var videoWidth = 0
    private var videoHeight = 0
    private var pixelWidthHeightRatio = 1f
    private var unappliedRotationDegrees = 0
    private var hasRenderedFirstFrame = false
    private var isCompleted = false
    private var hiddenForDialog = false
    private var pausedByActivity = false

    private val playerListener = object : Player.Listener {
        override fun onVideoSizeChanged(videoSize: VideoSize) {
            if (videoSize.width > 0 && videoSize.height > 0) {
                videoWidth = videoSize.width
                videoHeight = videoSize.height
                pixelWidthHeightRatio =
                    if (videoSize.pixelWidthHeightRatio > 0f) videoSize.pixelWidthHeightRatio else 1f
                unappliedRotationDegrees = videoSize.unappliedRotationDegrees
                Log.i(
                    TAG,
                    "VideoSize ${videoWidth}x${videoHeight} ratio=$pixelWidthHeightRatio unappliedRot=$unappliedRotationDegrees turns=$rotationTurns",
                )
                applyTransform()
            }
        }

        override fun onRenderedFirstFrame() {
            hasRenderedFirstFrame = true
            applyTransform()
            if (!hiddenForDialog && currentPath != null) {
                container.setBackgroundColor(Color.BLACK)
                textureView.isOpaque = true
                textureView.alpha = 1f
                clockView.visibility = View.VISIBLE
                positionClockView()
                container.visibility = View.VISIBLE
                container.bringToFront()
            }
            Log.i(TAG, "First frame rendered gen=$currentGeneration path=$currentPath")
            emitToDart("onFirstFrame", mapOf("generation" to currentGeneration))
        }

        override fun onPlaybackStateChanged(playbackState: Int) {
            if (playbackState == Player.STATE_ENDED) {
                isCompleted = true
                Log.i(TAG, "Playback ended gen=$currentGeneration")
                emitToDart("onCompleted", mapOf("generation" to currentGeneration))
            } else if (playbackState == Player.STATE_READY) {
                isCompleted = false
            }
        }

        override fun onPlayerError(error: PlaybackException) {
            val gen = currentGeneration
            val message = "${error.errorCodeName}: ${error.message}"
            Log.e(TAG, "ExoPlayer error gen=$gen -> $message", error)
            hideSurface(clearMedia = true)
            emitToDart("onError", mapOf("generation" to gen, "message" to message))
        }
    }

    private val analyticsListener = object : AnalyticsListener {
        override fun onVideoDecoderInitialized(
            eventTime: AnalyticsListener.EventTime,
            decoderName: String,
            initializedTimestampMs: Long,
            initializationDurationMs: Long,
        ) {
            Log.i(TAG, "Decoder initialized: $decoderName (${initializationDurationMs}ms)")
        }

        override fun onDroppedVideoFrames(
            eventTime: AnalyticsListener.EventTime,
            droppedFrames: Int,
            elapsedMs: Long,
        ) {
            if (droppedFrames > 5) {
                Log.w(TAG, "Dropped $droppedFrames frames in ${elapsedMs}ms")
            }
        }
    }

    fun handleMethodCall(call: MethodCall, result: MethodChannel.Result) {
        when (call.method) {
            "play" -> {
                val path = call.argument<String>("path")
                val generation = call.argument<Int>("generation") ?: 0
                val turns = call.argument<Int>("rotationTurns") ?: rotationTurns
                val looping = call.argument<Boolean>("looping") ?: false
                val seekMs = (call.argument<Number>("seekMs")?.toLong() ?: 0L).coerceAtLeast(0L)
                val autoPlay = call.argument<Boolean>("autoPlay") ?: true
                if (path.isNullOrBlank()) {
                    result.error("INVALID_PATH", "Ruta de video vacia", null)
                    return
                }
                playFile(path, generation, turns, looping, seekMs, autoPlay, result)
            }

            "stop" -> {
                currentGeneration = call.argument<Int>("generation") ?: (currentGeneration + 1)
                hideSurface(clearMedia = true)
                result.success(true)
            }

            "pauseForDialog" -> {
                hiddenForDialog = true
                exoPlayer?.pause()
                container.background = null
                textureView.isOpaque = false
                textureView.alpha = 0.01f
                container.visibility = View.INVISIBLE
                result.success(true)
            }

            "resumeFromDialog" -> {
                val turns = call.argument<Int>("rotationTurns")
                if (turns != null) rotationTurns = turns.mod(4)
                hiddenForDialog = false
                val player = exoPlayer
                if (player != null && currentPath != null && player.mediaItemCount > 0) {
                    applyTransform()
                    if (hasRenderedFirstFrame) {
                        container.setBackgroundColor(Color.BLACK)
                        textureView.isOpaque = true
                        textureView.alpha = 1f
                        clockView.visibility = View.VISIBLE
                        positionClockView()
                    } else {
                        container.background = null
                        textureView.isOpaque = false
                        textureView.alpha = 0.01f
                        clockView.visibility = View.INVISIBLE
                    }
                    container.visibility = View.VISIBLE
                    container.bringToFront()
                    if (!pausedByActivity && !isCompleted) {
                        player.playWhenReady = true
                        player.play()
                    }
                }
                result.success(true)
            }

            "pause" -> {
                exoPlayer?.pause()
                result.success(true)
            }

            "resume" -> {
                val player = exoPlayer
                if (player != null && currentPath != null && player.mediaItemCount > 0 && !hiddenForDialog) {
                    applyTransform()
                    if (hasRenderedFirstFrame) {
                        container.setBackgroundColor(Color.BLACK)
                        textureView.isOpaque = true
                        textureView.alpha = 1f
                        clockView.visibility = View.VISIBLE
                        positionClockView()
                    } else {
                        container.background = null
                        textureView.isOpaque = false
                        textureView.alpha = 0.01f
                        clockView.visibility = View.INVISIBLE
                    }
                    container.visibility = View.VISIBLE
                    container.bringToFront()
                    if (!isCompleted) {
                        player.playWhenReady = true
                        player.play()
                    }
                }
                result.success(true)
            }

            "seekTo" -> {
                val posMs = (call.argument<Number>("positionMs")?.toLong() ?: 0L).coerceAtLeast(0L)
                exoPlayer?.seekTo(posMs)
                result.success(true)
            }

            "setRotation" -> {
                val turns = call.argument<Int>("rotationTurns") ?: 0
                rotationTurns = turns.mod(4)
                applyTransform()
                positionClockView()
                result.success(true)
            }

            "setLooping" -> {
                val looping = call.argument<Boolean>("looping") ?: false
                exoPlayer?.repeatMode = if (looping) Player.REPEAT_MODE_ALL else Player.REPEAT_MODE_OFF
                result.success(true)
            }

            "getState" -> {
                val player = exoPlayer
                val duration = player?.duration ?: C.TIME_UNSET
                result.success(
                    mapOf(
                        "generation" to currentGeneration,
                        "playing" to (player?.isPlaying == true),
                        "completed" to (isCompleted || player?.playbackState == Player.STATE_ENDED),
                        "hasFirstFrame" to hasRenderedFirstFrame,
                        "positionMs" to (player?.currentPosition?.coerceAtLeast(0L) ?: 0L),
                        "durationMs" to (if (duration > 0L) duration else 0L),
                        "path" to currentPath,
                    ),
                )
            }

            else -> result.notImplemented()
        }
    }

    fun onActivityPause() {
        pausedByActivity = true
        exoPlayer?.pause()
    }

    fun onActivityResume() {
        pausedByActivity = false
    }

    fun release() {
        mainHandler.removeCallbacks(clockTicker)
        hideSurface(clearMedia = true)
        exoPlayer?.removeListener(playerListener)
        exoPlayer?.removeAnalyticsListener(analyticsListener)
        exoPlayer?.clearVideoTextureView(textureView)
        exoPlayer?.release()
        exoPlayer = null
        if (attached) {
            container.removeAllViews()
            (container.parent as? ViewGroup)?.removeView(container)
            attached = false
        }
    }

    private fun ensureAttached() {
        if (attached) return
        val content = activity.findViewById<ViewGroup>(android.R.id.content) ?: return
        if (textureView.parent == null) {
            container.addView(textureView)
        }
        if (clockView.parent == null) {
            container.addView(clockView, buildClockLayoutParams())
        }
        content.addView(container)
        attached = true
        mainHandler.removeCallbacks(clockTicker)
        mainHandler.post(clockTicker)
        positionClockView()
    }

    private fun buildClockLayoutParams(): FrameLayout.LayoutParams {
        val gravity = when (rotationTurns.mod(4)) {
            1 -> Gravity.TOP or Gravity.START
            2 -> Gravity.TOP or Gravity.END
            3 -> Gravity.BOTTOM or Gravity.END
            else -> Gravity.BOTTOM or Gravity.START
        }
        return FrameLayout.LayoutParams(
            ViewGroup.LayoutParams.WRAP_CONTENT,
            ViewGroup.LayoutParams.WRAP_CONTENT,
            gravity,
        ).apply {
            setMargins(clockMarginPx, clockMarginPx, clockMarginPx, clockMarginPx)
        }
    }

    private fun positionClockView() {
        val turns = rotationTurns.mod(4)
        val params = buildClockLayoutParams()
        val currentParams = clockView.layoutParams as? FrameLayout.LayoutParams
        if (currentParams == null || currentParams.gravity != params.gravity) {
            clockView.layoutParams = params
        }
        clockView.rotation = (turns * 90).toFloat()
        val w = clockView.width.toFloat()
        val h = clockView.height.toFloat()
        if (w > 0f && h > 0f) {
            val dx = (w - h) / 2f
            when (turns) {
                1 -> {
                    clockView.translationX = -dx
                    clockView.translationY = dx
                }
                3 -> {
                    clockView.translationX = dx
                    clockView.translationY = -dx
                }
                else -> {
                    clockView.translationX = 0f
                    clockView.translationY = 0f
                }
            }
        }
        clockView.bringToFront()
    }

    private fun ensurePlayer(): ExoPlayer {
        exoPlayer?.let { return it }

        val renderersFactory = DefaultRenderersFactory(activity)
            .setEnableDecoderFallback(true)
            .setExtensionRendererMode(DefaultRenderersFactory.EXTENSION_RENDERER_MODE_OFF)

        val loadControl = DefaultLoadControl.Builder()
            .setBufferDurationsMs(
                /* minBufferMs = */ 1500,
                /* maxBufferMs = */ 10000,
                /* bufferForPlaybackMs = */ 500,
                /* bufferForPlaybackAfterRebufferMs = */ 1000,
            )
            .build()

        val audioAttributes = AudioAttributes.Builder()
            .setUsage(C.USAGE_MEDIA)
            .setContentType(C.AUDIO_CONTENT_TYPE_MOVIE)
            .build()

        return ExoPlayer.Builder(activity, renderersFactory)
            .setLoadControl(loadControl)
            .setDetachSurfaceTimeoutMs(5000L)
            .build()
            .apply {
                setVideoChangeFrameRateStrategy(C.VIDEO_CHANGE_FRAME_RATE_STRATEGY_OFF)
                setVideoScalingMode(C.VIDEO_SCALING_MODE_SCALE_TO_FIT)
                setSeekParameters(SeekParameters.CLOSEST_SYNC)
                setAudioAttributes(audioAttributes, /* handleAudioFocus = */ false)
                setPlaybackParameters(PlaybackParameters.DEFAULT)
                volume = 1f
                setVideoTextureView(textureView)
                addListener(playerListener)
                addAnalyticsListener(analyticsListener)
                exoPlayer = this
            }
    }

    private fun playFile(
        rawPath: String,
        generation: Int,
        turns: Int,
        looping: Boolean,
        seekMs: Long,
        autoPlay: Boolean,
        result: MethodChannel.Result,
    ) {
        try {
            val file = File(rawPath).canonicalFile
            val dataRoot = File(activity.applicationInfo.dataDir).canonicalPath + File.separator
            if (!file.path.startsWith(dataRoot) || !file.exists() || file.length() <= 0L) {
                result.error("INVALID_FILE", "Archivo de video invalido o inaccesible", null)
                return
            }

            ensureAttached()
            val player = ensurePlayer()

            currentGeneration = generation
            currentPath = file.path
            rotationTurns = turns.mod(4)
            videoWidth = 0
            videoHeight = 0
            pixelWidthHeightRatio = 1f
            unappliedRotationDegrees = 0
            hasRenderedFirstFrame = false
            isCompleted = false

            // Ocultar frame anterior mientras decodifica el nuevo video sin desmontar SurfaceTexture.
            container.background = null
            textureView.isOpaque = false
            textureView.alpha = 0.01f
            clockView.visibility = View.INVISIBLE
            positionClockView()
            if (!hiddenForDialog) {
                container.visibility = View.VISIBLE
                container.bringToFront()
            } else {
                container.visibility = View.INVISIBLE
            }

            player.repeatMode = if (looping) Player.REPEAT_MODE_ALL else Player.REPEAT_MODE_OFF
            player.volume = 1f
            player.setPlaybackParameters(PlaybackParameters.DEFAULT)
            player.setMediaItem(MediaItem.fromUri(Uri.fromFile(file)), seekMs)
            player.prepare()
            player.playWhenReady = autoPlay && !hiddenForDialog && !pausedByActivity

            Log.i(TAG, "Starting native playback gen=$generation seekMs=$seekMs looping=$looping turns=$rotationTurns file=${file.name}")
            result.success(true)
        } catch (e: Exception) {
            Log.e(TAG, "Failed to start playback: ${e.message}", e)
            hideSurface(clearMedia = true)
            result.error("PLAY_FAILED", e.message, null)
        }
    }

    private fun hideSurface(clearMedia: Boolean) {
        hasRenderedFirstFrame = false
        isCompleted = false
        if (clearMedia) {
            currentPath = null
            exoPlayer?.stop()
            exoPlayer?.clearMediaItems()
        }
        container.background = null
        textureView.isOpaque = false
        textureView.alpha = 0.01f
        clockView.visibility = View.INVISIBLE
        container.visibility = View.INVISIBLE
    }

    private fun applyTransform() {
        val viewW = textureView.width.toFloat()
        val viewH = textureView.height.toFloat()
        if (viewW <= 0f || viewH <= 0f || videoWidth <= 0 || videoHeight <= 0) return

        val vw = videoWidth.toFloat() * pixelWidthHeightRatio
        val vh = videoHeight.toFloat()
        val totalDegrees = ((rotationTurns * 90) + unappliedRotationDegrees).mod(360)

        val cx = viewW / 2f
        val cy = viewH / 2f

        val rotatedW = if (totalDegrees == 90 || totalDegrees == 270) vh else vw
        val rotatedH = if (totalDegrees == 90 || totalDegrees == 270) vw else vh
        val fitScale = minOf(viewW / rotatedW, viewH / rotatedH)

        val matrix = Matrix()
        matrix.postScale(vw / viewW, vh / viewH, cx, cy)
        if (totalDegrees != 0) {
            matrix.postRotate(totalDegrees.toFloat(), cx, cy)
        }
        matrix.postScale(fitScale, fitScale, cx, cy)

        textureView.setTransform(matrix)
    }

    private fun emitToDart(method: String, args: Map<String, Any?>) {
        mainHandler.post {
            try {
                channel.invokeMethod(method, args)
            } catch (e: Exception) {
                Log.w(TAG, "Unable to notify Dart ($method): ${e.message}")
            }
        }
    }
}
