<template>
  <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
    <q-card class="ai-panel">
      <q-card-section class="row items-center justify-between">
        <div class="text-h6">Santidad AI · WhatsApp y Messenger</div>
        <q-btn flat round dense icon="close" aria-label="Cerrar" v-close-popup />
      </q-card-section>
      <q-card-section v-if="error" class="text-negative" role="alert">{{ error }}</q-card-section>
      <q-card-section v-if="status" class="text-teal-9" role="status">{{ status }}</q-card-section>
      <q-card-section v-if="metrics">
        <div class="text-subtitle1 text-weight-medium">{{ availability }}</div>
        <div class="text-caption">Consumo de hoy · el presupuesto se reinicia a las 00:00 UTC</div>
        <dl class="ai-metrics">
          <div v-for="item in counters" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></div>
        </dl>
        <div class="text-subtitle2 q-mt-md">Respuestas automáticas</div>
        <q-toggle v-model="settings.enabled" label="IA de WhatsApp" :disable="busy" />
        <q-toggle v-model="settings.messenger_enabled" label="Bot con IA de Messenger" color="blue" :disable="busy" />
        <div class="text-caption">Messenger atenderá chats nuevos y casos resueltos que reciban otro mensaje. Los chats manuales seguirán con el equipo.</div>
        <q-toggle v-model="settings.messenger_profiles" label="Consultar nombre y foto de Messenger" color="blue" :disable="busy" />
        <div class="text-caption">Si Meta no permite consultar el perfil, se mostrarán las iniciales. El modelo y el presupuesto se comparten entre canales.</div>
        <q-toggle v-model="settings.contingency" label="Usar bot tradicional por contingencia" :disable="busy" />
        <q-select v-model="settings.model" :options="metrics.models" label="Modelo" outlined dense :disable="busy" />
        <q-select v-model="settings.fallback_model" :options="metrics.models" label="Modelo de respaldo opcional"
                  clearable outlined dense class="q-mt-sm" :disable="busy" />
        <q-input v-model.number="settings.limit" type="number" min="0" max="1000000" label="Presupuesto diario de neuronas"
                 outlined dense class="q-mt-sm" :disable="busy" />
        <div class="row q-gutter-sm q-mt-sm">
          <q-btn unelevated color="teal-8" no-caps label="Guardar ajustes" :disable="busy" @click="save" />
          <q-btn outline color="teal-8" no-caps label="Probar conexión" :disable="busy" @click="probe" />
          <q-btn flat color="teal-9" icon="medication" no-caps label="Catálogo del Bot" :disable="busy" @click="emit('open-catalog')" />
        </div>
        <SupportAiSimulator :api="api" />
        <div v-if="pendingEvents" class="text-caption q-mt-sm">
          Hay {{ pendingEvents }} eventos pendientes conocidos. Usa Actualizar métricas para revisar su estado.
        </div>
        <q-btn flat no-caps color="teal-8" label="Actualizar métricas" :disable="busy" @click="request(loadMetrics)" />
        <q-list v-if="metrics.recent_events?.length" separator class="q-mt-sm">
          <q-item v-for="event in metrics.recent_events" :key="event.id">
            <q-item-section>
              <q-item-label>{{ event.state }} · {{ event.error || 'Pendiente de revisión' }}</q-item-label>
              <q-item-label caption>{{ event.updated_at }}</q-item-label>
            </q-item-section>
            <q-item-section side v-if="['unknown', 'pending', 'accepted', 'processing'].includes(event.state)">
              <q-btn flat no-caps label="Usar respaldo local" :disable="busy" @click="recover(event.id)" />
            </q-item-section>
          </q-item>
        </q-list>
      </q-card-section>
    </q-card>
  </q-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import SupportAiSimulator from './SupportAiSimulator.vue'

const props = defineProps({ modelValue: Boolean, api: { type: Function, required: true } })
const emit = defineEmits(['update:modelValue', 'open-catalog', 'saved'])
const metrics = ref(null)
const settings = ref({})
const busy = ref(false)
const error = ref('')
const status = ref('')
const pendingEvents = computed(() => Object.entries(metrics.value?.events || {})
  .filter(([state]) => ['pending', 'accepted', 'unknown', 'processing', 'sending'].includes(state))
  .reduce((total, [, count]) => total + Number(count), 0))
const availability = computed(() => !metrics.value.configured ? 'Cloudflare pendiente de configuración'
  : (metrics.value.circuit_open || metrics.value.settings.contingency ? 'Respaldo local activo' : (metrics.value.enabled || metrics.value.settings.messenger_enabled ? 'Cloudflare habilitado' : 'IA en pausa')))
const counters = computed(() => {
  const m = metrics.value
  return [
    { label: 'Llamadas', value: m.requests }, { label: 'Tokens de entrada', value: m.prompt_tokens },
    { label: 'Tokens de salida', value: m.completion_tokens }, { label: 'Neuronas reportadas', value: m.neurons },
    { label: 'Presupuesto restante estimado', value: Math.max(0, m.settings.limit - m.budget) },
    { label: 'Latencia media', value: `${m.requests ? Math.round(m.latency_ms / m.requests) : 0} ms` },
    { label: 'Respuestas con IA', value: m.success }, { label: 'Errores e inválidas', value: m.errors + m.invalid },
    { label: 'Respaldo local', value: m.fallback }, { label: 'Derivaciones de IA', value: m.human },
    { label: 'Herramientas', value: m.tools }, { label: 'Aclaraciones de IA', value: m.unresolved },
    { label: 'Eventos completados', value: m.events?.completed || 0 },
    { label: 'Eventos fallidos', value: m.events?.failed || 0 },
    { label: 'Consultas de productos', value: m.products || 0 },
    { label: 'Consultas de horarios', value: m.hours || 0 }
  ]
})

async function request (action) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  status.value = ''
  try {
    await action()
  } catch (failure) {
    const response = failure?.response
    const validation = response?.status === 422 ? response.data?.errors : null
    error.value = validation?.model?.[0] || validation?.limit?.[0] || validation?.enabled?.[0] ||
      'No se pudo completar la acción. Revisa los datos o las migraciones del módulo.'
  } finally {
    busy.value = false
  }
}

async function loadMetrics () {
  const { data } = await props.api.get('support/ai')
  metrics.value = data
  settings.value = { ...data.settings }
}

watch(() => props.modelValue, open => {
  if (open) request(loadMetrics)
})

function save () {
  request(async () => {
    await props.api.put('support/ai', settings.value)
    await loadMetrics()
    status.value = 'Ajustes guardados.'
    emit('saved')
  })
}

function probe () {
  request(async () => {
    const { data } = await props.api.post('support/ai/connection')
    await loadMetrics()
    status.value = data.available ? 'Cloudflare respondió.' : 'Cloudflare no está disponible o alcanzó el límite.'
  })
}

function recover (id) {
  request(async () => {
    await props.api.post(`support/ai/events/${id}/recover`)
    await loadMetrics()
    status.value = 'Evento revisado por el bot local.'
  })
}

</script>

<style scoped>
.ai-panel { width: 660px; max-width: 94vw; }
.ai-metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(145px, 1fr)); gap: 8px; }
.ai-metrics div { padding: 8px 12px; background: #f1f7f6; border-radius: 8px; }
.ai-metrics dt { font-size: 12px; color: #47665f; }
.ai-metrics dd { margin: 2px 0 0; font-weight: 600; }
</style>
