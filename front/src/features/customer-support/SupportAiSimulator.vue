<template>
  <section class="simulator q-mt-lg">
    <div class="simulator-header">
      <div>
        <h3 class="text-subtitle1 q-my-none text-weight-bold">Simulador de WhatsApp</h3>
        <p class="text-caption q-mb-none">Usa preguntas ficticias y evita datos personales.</p>
      </div>
      <q-btn flat dense no-caps icon="restart_alt" label="Reiniciar" :disable="busy" @click="reset" />
    </div>
    <q-toggle v-model="useAi" label="Usar IA en esta prueba" :disable="busy" />
    <div ref="thread" class="simulator-thread" role="log" aria-label="Conversación de prueba">
      <p v-if="!turns.length" class="text-grey-8 q-ma-sm">Escribe una consulta para empezar la conversación.</p>
      <div v-for="(turn, index) in turns" :key="index" class="simulator-turn">
        <div class="bubble question">{{ turn.question }}</div>
        <template v-if="turn.result">
          <div v-for="(reply, replyIndex) in turn.result.replies" :key="replyIndex" class="bubble reply">
            <img
              v-if="resolveImageUrl(reply.image) && !hiddenImages[`${index}:${replyIndex}`]"
              :src="resolveImageUrl(reply.image)"
              alt="Imagen del producto"
              class="reply-image q-mb-xs"
              @error="hiddenImages[`${index}:${replyIndex}`] = true"
            >
            <template
              v-for="(part, partIndex) in reply.text.split(/\*([^*\n]+)\*/g)" :key="partIndex"
            ><strong v-if="partIndex % 2">{{ part }}</strong><template v-else>{{ part }}</template></template>
            <WhatsAppCarousel v-if="reply.interactive?.type === 'carousel'" :cards="reply.interactive.action.cards"
                              simulate :disabled="busy || handoff || index !== turns.length - 1" @choose="chooseOption" />
            <div v-if="interactiveOptions(reply.interactive).length" class="interactive-options q-mt-sm">
              <div class="text-caption text-teal-9 text-weight-medium interactive-label">
                {{ reply.interactive?.action?.button || 'Selecciona una opción:' }}
              </div>
              <div class="interactive-grid">
                <q-btn
                  v-for="opt in interactiveOptions(reply.interactive)"
                  :key="opt.id"
                  outline
                  dense
                  no-caps
                  align="left"
                  color="teal-8"
                  class="interactive-chip"
                  :disable="busy || handoff || index !== turns.length - 1"
                  @click="chooseOption(opt)"
                >
                  <div class="interactive-chip-inner">
                    <q-icon :name="optionIcon(opt.id)" size="18px" class="interactive-chip-icon" />
                    <div class="interactive-chip-body">
                      <div class="text-weight-medium interactive-chip-title">{{ opt.title }}</div>
                      <div v-if="opt.description" class="text-caption text-grey-7 interactive-chip-desc">{{ opt.description }}</div>
                    </div>
                  </div>
                </q-btn>
              </div>
            </div>
          </div>
          <p v-if="turn.result.handoff" class="text-caption q-my-sm">La conversación pasó a atención humana simulada. Reinicia para continuar.</p>
          <details class="turn-details">
            <summary>{{ turn.result.ai_written ? 'Redactado con IA' : (turn.result.engine === 'ai' ? 'Interpretado con IA' : 'Bot tradicional') }} · {{ turn.result.latency_ms }} ms</summary>
            <div v-if="turn.result.reason">{{ reasonLabels[turn.result.reason] || turn.result.reason }}</div>
            <div v-if="turn.result.callback_status">Respuesta de Laravel · HTTP {{ turn.result.callback_status }}</div>
            <div>Intenciones · {{ turn.result.intents.join(', ') }}</div>
            <div v-if="turn.result.resolved_intents.length">Temas resueltos · {{ turn.result.resolved_intents.join(', ') }}</div>
            <div>Herramientas ejecutadas · {{ turn.result.tools.join(', ') || 'Ninguna' }}</div>
            <div v-if="turn.result.draft_reason">{{ draftReasonLabels[turn.result.draft_reason] || turn.result.draft_reason }}</div>
            <ul v-if="Object.keys(turn.result.verified_facts || {}).length" class="q-pl-md">
              <li v-for="(fact, key) in turn.result.verified_facts" :key="key">{{ fact }}</li>
            </ul>
            <div v-for="(call, callIndex) in turn.result.usage" :key="callIndex">
              Llamada {{ callIndex + 1 }} · {{ call.latency_ms }} ms · entrada {{ call.prompt_tokens ?? 'sin reporte' }} ·
              salida {{ call.completion_tokens ?? 'sin reporte' }} · neuronas {{ call.neurons ?? 'sin reporte' }}
            </div>
          </details>
        </template>
        <p v-if="turn.error" class="text-negative q-my-sm" role="alert">{{ turn.error }}</p>
      </div>
    </div>
    <q-form class="simulator-input" @submit.prevent="send()">
      <q-input v-model="question" outlined dense autogrow label="Mensaje de prueba" maxlength="2000" :disable="busy || handoff" @keydown.enter.exact.prevent="send()" />
      <q-btn type="submit" color="teal-8" icon="send" label="Enviar" no-caps :loading="busy" :disable="handoff || !question.trim()" />
    </q-form>
    <p v-if="resetError" class="text-negative q-mx-md" role="alert">{{ resetError }}</p>
  </section>
</template>

<script setup>
import { nextTick, ref } from 'vue'
import WhatsAppCarousel from './WhatsAppCarousel.vue'

const props = defineProps({ api: { type: Function, required: true } })
const session = ref(crypto.randomUUID())
const useAi = ref(true)
const turns = ref([])
const thread = ref(null)
const question = ref('')
const busy = ref(false)
const handoff = ref(false)
const resetError = ref('')
const hiddenImages = ref({})
const reasonLabels = {
  local_policy: 'La consulta se atendió con las reglas locales.',
  order_or_branch_intake: 'Pedido o consulta dirigida a sucursal recepcionada automáticamente.',
  clinical_or_handoff_policy: 'Consulta clínica, urgencia o solicitud de asesor atendida por política obligatoria.',
  restricted_product_policy: 'El producto consultado tiene restricción farmacéutica y requiere atención humana.',
  interactive_menu: 'Navegación de menú interactivo atendida localmente.',
  contingency_active: 'El modo contingencia está activo en Control de IA.',
  circuit_open: 'Respaldo temporal activo tras errores consecutivos del proveedor.',
  selected_local: 'IA desactivada en esta prueba.',
  interactive_choice: 'Opción elegida desde el menú interactivo de sucursales.',
  worker_unavailable: 'Conexión con el Worker no disponible.',
  worker_outdated: 'El Worker respondió con un protocolo anterior. Publica la versión más reciente.',
  budget_exhausted: 'Se alcanzó el presupuesto diario de IA o el límite de llamadas.',
  simulation_tools_failed: 'El Worker interpretó el mensaje, pero Laravel no pudo consultar los datos de la prueba.',
  simulation_callback_failed: 'El Worker no pudo confirmar la reserva o el consumo de IA con Laravel.',
  inference_fallback: 'Se usó el respaldo local tras fallar la interpretación del modelo.'
}
const draftReasonLabels = {
  invalid_draft: 'La redacción no pasó la validación de Santidad.',
  malformed_draft: 'El borrador excedió el límite o contenía formato técnico no válido.',
  off_topic_reply: 'Validación rechazada: el borrador respondió sobre un tema distinto al consultado.',
  missing_branch_detail: 'Validación rechazada: la respuesta omitió sucursales consultadas.',
  missing_product_detail: 'Validación rechazada: la respuesta omitió el nombre del producto.',
  missing_price_or_currency: 'Validación rechazada: la respuesta omitió el precio en Bs.',
  banned_bot_phrase: 'Validación rechazada: frase robótica bloqueada.',
  missing_schedule_hours: 'Validación rechazada: la respuesta omitió los horarios verificados de atención.',
  contradicts_schedule_scope: 'Validación rechazada: se atribuyó horario de 24 horas a sucursales que cierran antes.',
  invented_price_or_number: 'Validación rechazada: el borrador incluyó un precio o monto no verificado.',
  invented_discount: 'Validación rechazada: el borrador mencionó un porcentaje de descuento no registrado.',
  invented_schedule_time: 'Validación rechazada: el borrador mencionó un horario u hora fuera de los datos verificados.',
  contradicts_open_status: 'Validación rechazada: el borrador afirmó apertura sin horario verificado que lo respalde.',
  contradicts_stock_status: 'Validación rechazada: el borrador afirmó disponibilidad que contradice el inventario.',
  unauthorized_medical_claim: 'Validación rechazada: el borrador contenía una indicación médica o farmacéutica.',
  unauthorized_commitment: 'Validación rechazada: el borrador prometió reservar stock o confirmar un pedido.',
  unauthorized_contact_or_url: 'Validación rechazada: el borrador incluyó un enlace o teléfono no autorizado.',
  handoff_policy: 'La derivación a atención humana utiliza un mensaje controlado por política.',
  interactive_template: 'La respuesta incluye botones o listas interactivas de WhatsApp.',
  budget_exhausted: 'El presupuesto o el límite de llamadas impidió redactar con IA.',
  verified_draft_unavailable: 'Se usó la respuesta verificada de Santidad para esta consulta.',
  draft_timeout: 'Se agotó el tiempo disponible antes de redactar la respuesta.',
  model_error: 'El modelo de IA devolvió un error al redactar el mensaje.',
  draft_unavailable: 'No se recibió un borrador de la IA.'
}

function resolveImageUrl (image) {
  if (!image || typeof image !== 'string') return ''
  if (/^https?:\/\//i.test(image) || image.startsWith('/')) return image
  const base = props.api?.defaults?.baseURL || import.meta.env.VITE_API_BACK || window.location.origin
  try {
    return new URL('../images/' + encodeURIComponent(image), base).href
  } catch {
    return ''
  }
}

function optionIcon (id) {
  if (id === 'support:product:pharmacist') return 'medical_services'
  if (id === 'support:product:hours' || id === 'support:greet:hours') return 'schedule'
  if (id === 'support:product:promotions') return 'local_offer'
  if (id === 'support:greet:products' || String(id).startsWith('support:prod:')) return 'medication'
  if (id === 'support:greet:complaints') return 'support_agent'
  if (String(id).startsWith('support:menu:')) return 'menu'
  return 'storefront'
}

function interactiveOptions (interactive) {
  if (!interactive || !interactive.action) return []
  if (interactive.type === 'button' && Array.isArray(interactive.action.buttons)) {
    return interactive.action.buttons.map(btn => ({
      id: btn?.reply?.id || '',
      title: btn?.reply?.title || ''
    })).filter(o => o.id && o.title)
  }
  if (interactive.type === 'list' && Array.isArray(interactive.action.sections)) {
    return interactive.action.sections.flatMap(sec => sec.rows || []).map(row => ({
      id: row?.id || '',
      title: row?.title || '',
      description: row?.description || ''
    })).filter(o => o.id && o.title)
  }
  return []
}

async function send (choiceId = null, labelText = null) {
  const value = (labelText ?? question.value).trim()
  if (!value || busy.value || handoff.value) return
  busy.value = true
  const index = turns.value.push({ question: value }) - 1
  if (!labelText) question.value = ''
  try {
    const payload = { session_id: session.value, question: value, use_ai: useAi.value }
    if (typeof choiceId === 'string' && choiceId) payload.choice = choiceId
    const { data } = await props.api.post('support/ai/preview', payload, { timeout: 40000 })
    turns.value[index].result = data
    handoff.value = data.handoff
  } catch {
    turns.value[index].error = 'No se pudo completar la prueba. Revisa la conexión e inténtalo de nuevo.'
  } finally {
    busy.value = false
    await nextTick()
    if (thread.value) thread.value.scrollTop = thread.value.scrollHeight
  }
}

function chooseOption (opt) {
  return send(opt.id, opt.title)
}

async function reset () {
  if (busy.value) return
  busy.value = true
  resetError.value = ''
  try {
    await props.api.delete(`support/ai/preview/${session.value}`)
    session.value = crypto.randomUUID()
    turns.value = []
    hiddenImages.value = {}
    question.value = ''
    handoff.value = false
  } catch {
    resetError.value = 'No se pudo reiniciar la conversación.'
  } finally {
    busy.value = false
  }
}
</script>

<style scoped>
.simulator { border: 1px solid #d2e0db; border-radius: 16px; overflow: hidden; }
.simulator-header { display: flex; justify-content: space-between; gap: 8px; padding: 12px 14px; background: #e5f3ee; color: #155b4c; }
.simulator-thread { background: #f1eee7; min-height: 150px; max-height: 320px; overflow-y: auto; padding: 12px; }
.simulator-turn { display: flex; flex-direction: column; align-items: flex-start; gap: 5px; margin-bottom: 12px; }
.bubble { border-radius: 14px; padding: 8px 12px; max-width: 90%; white-space: pre-wrap; overflow-wrap: anywhere; }
.question { align-self: flex-end; background: #d6f2df; }
.reply { background: white; }
.reply-image { display: block; max-width: 220px; max-height: 180px; width: auto; height: auto; border-radius: 10px; object-fit: contain; background: #f8faf9; border: 1px solid #e7ece9; }
.interactive-options { display: flex; flex-direction: column; gap: 6px; padding-top: 8px; border-top: 1px solid #e7ece9; width: 100%; }
.interactive-label { font-size: 11px; letter-spacing: 0.2px; }
.interactive-grid { display: flex; flex-direction: column; gap: 6px; width: 100%; }
.interactive-chip { width: 100%; background: #f4fbf8; border-radius: 10px; padding: 6px 10px; min-height: 36px; }
.interactive-chip :deep(.q-btn__content) { width: 100%; justify-content: flex-start; }
.interactive-chip-inner { display: flex; align-items: flex-start; gap: 8px; width: 100%; text-align: left; }
.interactive-chip-icon { flex: 0 0 18px; width: 18px; height: 18px; margin-top: 2px; }
.interactive-chip-body { flex: 1 1 auto; min-width: 0; white-space: normal; overflow-wrap: anywhere; line-height: 1.25; }
.interactive-chip-title { font-size: 12.5px; line-height: 1.25; }
.interactive-chip-desc { font-size: 11px; line-height: 1.25; margin-top: 1px; }
.turn-details { font-size: 12px; padding: 4px 8px; color: #29443b; }
.turn-details summary { cursor: pointer; }
.simulator-input { display: grid; grid-template-columns: minmax(0, 1fr) auto; gap: 8px; padding: 12px; }
</style>
