<template>
  <q-dialog :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
    <q-card class="ai-panel">
      <q-card-section class="row items-center justify-between">
        <div class="text-h6">{{ admin ? 'Inteligencia artificial de WhatsApp' : 'Sugerir ejemplo' }}</div>
        <q-btn flat round dense icon="close" aria-label="Cerrar" v-close-popup />
      </q-card-section>
      <q-card-section v-if="error" class="text-negative" role="alert">{{ error }}</q-card-section>
      <q-card-section v-if="status" class="text-teal-9" role="status">{{ status }}</q-card-section>
      <q-card-section v-if="admin && metrics">
        <div class="text-subtitle1 text-weight-medium">{{ availability }}</div>
        <div class="text-caption">Consumo de hoy · el presupuesto se reinicia a las 00:00 UTC</div>
        <dl class="ai-metrics">
          <div v-for="item in counters" :key="item.label"><dt>{{ item.label }}</dt><dd>{{ item.value }}</dd></div>
        </dl>
        <q-toggle v-model="settings.enabled" label="Usar IA en las respuestas automáticas" :disable="busy" />
        <q-select v-model="settings.model" :options="metrics.models" label="Modelo" outlined dense :disable="busy" />
        <q-input v-model.number="settings.limit" type="number" min="0" max="1000000" label="Presupuesto diario de neuronas"
                 outlined dense class="q-mt-sm" :disable="busy" />
        <div class="row q-gutter-sm q-mt-sm">
          <q-btn unelevated color="teal-8" no-caps label="Guardar ajustes" :disable="busy" @click="save" />
          <q-btn outline color="teal-8" no-caps label="Probar conexión" :disable="busy" @click="probe" />
        </div>
        <q-input v-model="question" label="Pregunta ficticia de prueba" maxlength="500" outlined dense class="q-mt-md" />
        <q-btn flat no-caps color="teal-8" label="Probar respuesta" :disable="busy || !question.trim()" @click="preview" />
        <p v-if="previewText" class="ai-preview" role="status">{{ previewText }}</p>
      </q-card-section>
      <q-separator v-if="admin" />
      <q-card-section>
        <div class="text-subtitle1 text-weight-medium">Ejemplos supervisados</div>
        <q-input v-model="example" label="Pregunta de ejemplo sin datos del cliente" maxlength="160" outlined dense class="q-mt-sm" />
        <q-select v-model="topic" :options="topics" emit-value map-options label="Tema que corresponde" outlined dense class="q-mt-sm" />
        <q-btn flat no-caps color="teal-8" label="Enviar para revisión" :disable="busy || !topic || !example.trim()" @click="suggest" />
        <q-list v-if="admin && examples.length" separator class="q-mt-sm">
          <q-item v-for="item in examples" :key="item.id">
            <q-item-section><q-item-label>{{ item.example }}</q-item-label><q-item-label caption>{{ topicLabel(item.topic) }}</q-item-label></q-item-section>
            <q-item-section side><q-toggle :model-value="!!item.approved" label="Aprobado" :disable="busy" @update:model-value="approve(item.id, $event)" /></q-item-section>
          </q-item>
        </q-list>
      </q-card-section>
    </q-card>
  </q-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'

const props = defineProps({ modelValue: Boolean, admin: Boolean, api: { type: Function, required: true } })
const emit = defineEmits(['update:modelValue'])
const metrics = ref(null)
const settings = ref({})
const examples = ref([])
const busy = ref(false)
const error = ref('')
const status = ref('')
const question = ref('')
const previewText = ref('')
const example = ref('')
const topic = ref(null)
const topics = [
  { value: 'horario', label: 'Horario' }, { value: 'abierta', label: 'Sucursal abierta' },
  { value: 'direccion', label: 'Dirección' }, { value: 'sucursales', label: 'Sucursales' },
  { value: 'cercana', label: 'Sucursal cercana' }, { value: 'producto', label: 'Producto' },
  { value: 'disponibilidad', label: 'Disponibilidad' }, { value: 'precio', label: 'Precio' },
  { value: 'delivery', label: 'Entrega a domicilio' }, { value: 'pagos', label: 'Métodos de pago' }
]
const topicLabel = value => topics.find(item => item.value === value)?.label || value
const availability = computed(() => !metrics.value.configured ? 'Cloudflare pendiente de configuración'
  : (metrics.value.circuit_open ? 'Respaldo local activo' : (metrics.value.enabled ? 'Cloudflare habilitado' : 'IA en pausa')))
const counters = computed(() => {
  const m = metrics.value
  return [
    { label: 'Llamadas', value: m.requests }, { label: 'Tokens de entrada', value: m.prompt_tokens },
    { label: 'Tokens de salida', value: m.completion_tokens }, { label: 'Neuronas reportadas', value: m.neurons },
    { label: 'Presupuesto restante estimado', value: Math.max(0, m.settings.limit - m.budget) },
    { label: 'Latencia media', value: `${m.requests ? Math.round(m.latency_ms / m.requests) : 0} ms` },
    { label: 'Respuestas con IA', value: m.success }, { label: 'Errores e inválidas', value: m.errors + m.invalid },
    { label: 'Respaldo local', value: m.fallback }, { label: 'Derivaciones de IA', value: m.human },
    { label: 'Herramientas', value: m.tools }, { label: 'Aclaraciones de IA', value: m.unresolved }
  ]
})

async function request (action) {
  if (busy.value) return
  busy.value = true
  error.value = ''
  status.value = ''
  try {
    await action()
  } catch {
    error.value = 'No se pudo completar la acción. Revisa los datos o las migraciones del módulo.'
  } finally {
    busy.value = false
  }
}

async function loadMetrics () {
  const { data } = await props.api.get('support/ai')
  metrics.value = data
  settings.value = { ...data.settings }
}

async function loadExamples () {
  const { data } = await props.api.get('support/ai/examples')
  examples.value = data
}

watch(() => props.modelValue, open => {
  if (open && props.admin) request(() => Promise.all([loadMetrics(), loadExamples()]))
})

function save () {
  request(async () => {
    await props.api.put('support/ai', settings.value)
    await loadMetrics()
    status.value = 'Ajustes guardados.'
  })
}

function probe () {
  request(async () => {
    const { data } = await props.api.post('support/ai/connection')
    await loadMetrics()
    status.value = data.available ? 'Cloudflare respondió.' : 'Cloudflare no está disponible o alcanzó el límite.'
  })
}

function preview () {
  request(async () => {
    previewText.value = ''
    const { data } = await props.api.post('support/ai/preview', { question: question.value })
    previewText.value = data.text
    await loadMetrics()
  })
}

function suggest () {
  request(async () => {
    await props.api.post('support/ai/examples', { example: example.value, topic: topic.value })
    example.value = ''
    topic.value = null
    if (props.admin) await loadExamples()
    status.value = 'Ejemplo enviado para revisión.'
  })
}

function approve (id, approved) {
  request(async () => {
    await props.api.patch(`support/ai/examples/${id}`, { approved })
    await loadExamples()
  })
}
</script>

<style scoped>
.ai-panel { width: 660px; max-width: 94vw; }
.ai-metrics { display: grid; grid-template-columns: repeat(auto-fit, minmax(145px, 1fr)); gap: 8px; }
.ai-metrics div { padding: 8px 12px; background: #f1f7f6; border-radius: 8px; }
.ai-metrics dt { font-size: 12px; color: #47665f; }
.ai-metrics dd { margin: 2px 0 0; font-weight: 600; }
.ai-preview { background: #f1f7f6; margin: 8px 0 0; padding: 12px; white-space: pre-wrap; border-radius: 8px; }
</style>
