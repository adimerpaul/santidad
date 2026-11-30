export const MODELS = ['@cf/openai/gpt-oss-120b', '@cf/openai/gpt-oss-20b', '@cf/ibm-granite/granite-4.0-h-micro'] as const
export const TOPICS = ['horario', 'abierta', 'direccion', 'sucursales', 'cercana', 'producto', 'disponibilidad', 'precio', 'promociones', 'delivery', 'pagos']
export const COURTESY = ['saludo', 'despedida', 'agradecimiento', 'identidad']
export const ALLOWED_TOOLS = [
  'consultar_sucursales',
  'consultar_promociones',
  'consultar_productos',
  'consultar_servicios',
  'responder_directo',
  'derivar_humano',
  'consultar_santidad'
] as const
export const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i

export function integer(value: string, initial: number, min: number, max: number): number {
  const parsed = Number(value)
  return Number.isFinite(parsed) ? Math.max(min, Math.min(max, Math.floor(parsed))) : initial
}

export function validEvent(value: unknown): value is import('./types').Event {
  if (!value || typeof value !== 'object') return false
  const event = value as Record<string, unknown>
  return Object.keys(event).length === 4 && event.version === 1 && event.type === 'message'
    && typeof event.event_id === 'string' && UUID.test(event.event_id)
    && typeof event.created_at === 'string' && event.created_at.length <= 40
}
