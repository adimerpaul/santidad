const SOUND_STORAGE_KEY = 'support_sound_muted'

let audioCtx = null
let lastChimeAt = 0
let unlockBound = false

function getAudioContext () {
  if (typeof window === 'undefined') return null
  const Ctx = window.AudioContext || window.webkitAudioContext
  if (!Ctx) return null
  if (!audioCtx) {
    try {
      audioCtx = new Ctx()
    } catch {
      return null
    }
  }
  if (audioCtx.state === 'suspended') {
    audioCtx.resume().catch(() => {})
  }
  return audioCtx
}

export function bindAudioUnlock () {
  if (unlockBound || typeof window === 'undefined') return
  unlockBound = true
  const unlock = () => {
    const ctx = getAudioContext()
    if (ctx && ctx.state === 'running') {
      window.removeEventListener('pointerdown', unlock)
      window.removeEventListener('keydown', unlock)
    }
  }
  window.addEventListener('pointerdown', unlock, { passive: true })
  window.addEventListener('keydown', unlock, { passive: true })
}

export function isSupportSoundMuted () {
  if (typeof localStorage === 'undefined') return false
  return localStorage.getItem(SOUND_STORAGE_KEY) === '1'
}

export function setSupportSoundMuted (muted) {
  if (typeof localStorage !== 'undefined') {
    if (muted) localStorage.setItem(SOUND_STORAGE_KEY, '1')
    else localStorage.removeItem(SOUND_STORAGE_KEY)
  }
  if (typeof window !== 'undefined') {
    window.dispatchEvent(new CustomEvent('support-sound-changed', { detail: { muted: Boolean(muted) } }))
  }
}

export function playSupportChime (force = false) {
  if (!force && isSupportSoundMuted()) return
  const nowMs = Date.now()
  if (!force && nowMs - lastChimeAt < 2500) return
  lastChimeAt = nowMs

  const ctx = getAudioContext()
  if (!ctx) return

  try {
    const t0 = ctx.currentTime + 0.01
    const notes = [
      { freq: 659.25, start: 0, dur: 0.22, peak: 0.16 }, // E5
      { freq: 987.77, start: 0.12, dur: 0.34, peak: 0.20 } // B5
    ]

    notes.forEach(({ freq, start, dur, peak }) => {
      const oscMain = ctx.createOscillator()
      const oscHarm = ctx.createOscillator()
      const gain = ctx.createGain()

      oscMain.type = 'sine'
      oscMain.frequency.setValueAtTime(freq, t0 + start)

      oscHarm.type = 'triangle'
      oscHarm.frequency.setValueAtTime(freq * 2, t0 + start)

      const harmGain = ctx.createGain()
      harmGain.gain.setValueAtTime(0.18, t0 + start)

      gain.gain.setValueAtTime(0.0001, t0 + start)
      gain.gain.exponentialRampToValueAtTime(peak, t0 + start + 0.018)
      gain.gain.exponentialRampToValueAtTime(0.0001, t0 + start + dur)

      oscMain.connect(gain)
      oscHarm.connect(harmGain)
      harmGain.connect(gain)
      gain.connect(ctx.destination)

      oscMain.start(t0 + start)
      oscHarm.start(t0 + start)
      oscMain.stop(t0 + start + dur + 0.02)
      oscHarm.stop(t0 + start + dur + 0.02)
    })
  } catch {
    // Ignore audio errors on restricted environments
  }
}
