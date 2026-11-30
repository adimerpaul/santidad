import { ALLOWED_TOOLS, COURTESY, TOPICS } from './config'
import type { ToolCall } from './types'

export const INTERPRETATION_TOPICS = [...TOPICS, ...COURTESY, 'pedido', 'desconocida']
const RELATED_TOPICS = [
  ['horario', 'abierta', 'sucursales', 'direccion', 'cercana'],
  ['producto', 'disponibilidad', 'precio', 'promociones']
]

export const tools = [{
  name: 'consultar_santidad',
  description: 'Consultar información pública autorizada de productos, stock, precio, promociones, sucursales, horarios, ubicación y servicios.',
  parameters: { type: 'object', properties: {
    temas: { type: 'array', minItems: 1, maxItems: 4, items: { type: 'string', enum: INTERPRETATION_TOPICS } }
  }, required: ['temas'], additionalProperties: false }
}]

export const agentTools = [
  {
    name: 'consultar_sucursales',
    description: 'Sucursales, horarios, direcciones, 24h y apertura en hora de Bolivia.',
    parameters: {
      type: 'object',
      properties: {
        sucursal: { type: 'string' },
        fecha: { type: 'string' },
        hora: { type: 'string' },
        solo_abiertas: { type: 'boolean' },
        solo_24_horas: { type: 'boolean' },
        incluir_horario: { type: 'boolean' },
        incluir_direccion: { type: 'boolean' }
      },
      additionalProperties: false
    }
  },
  {
    name: 'consultar_promociones',
    description: 'Promociones, ofertas y descuentos vigentes.',
    parameters: {
      type: 'object',
      properties: {
        sucursal: { type: 'string' },
        busqueda: { type: 'string' }
      },
      additionalProperties: false
    }
  },
  {
    name: 'consultar_productos',
    description: 'Stock, presentaciones, precios o alternativas de productos autorizados.',
    parameters: {
      type: 'object',
      properties: {
        busqueda: { type: 'string' },
        sucursal: { type: 'string', description: 'Solo si el cliente nombró una sucursal.' },
        cantidad: { type: 'integer' },
        presupuesto_max_bs: { type: 'number' },
        incluir_precio: { type: 'boolean' },
        alternativa: { type: 'string', enum: ['mas_barato', 'mas_pequeno'] },
        seleccion_numero: { type: 'integer' }
      },
      additionalProperties: false
    }
  },
  {
    name: 'consultar_servicios',
    description: 'Envíos (delivery), formas de pago (QR, efectivo, tarjeta) o facturación.',
    parameters: {
      type: 'object',
      properties: {
        tipo: { type: 'string', enum: ['delivery', 'pagos', 'facturacion', 'todos'] }
      },
      additionalProperties: false
    }
  },
  {
    name: 'responder_directo',
    description: 'Solo saludos, agradecimientos, despedidas o identidad.',
    parameters: {
      type: 'object',
      properties: {
        tipo: { type: 'string', enum: ['saludo', 'agradecimiento', 'despedida', 'identidad'] }
      },
      additionalProperties: false
    }
  }
]

export interface AgentPlan {
  toolCalls: ToolCall[]
  topics: string[]
  toolNames: string[]
  directReply: boolean
}

function parseCall(value: unknown): { name: string; arguments: Record<string, unknown> } | null {
  const call = value as { name?: string; arguments?: unknown; function?: { name?: string; arguments?: unknown } }
  const fn = call?.function ?? call
  if (!fn || typeof fn.name !== 'string') return null
  try {
    let args: unknown = fn.arguments ?? {}
    for (let i = 0; i < 2 && typeof args === 'string'; i++) {
      args = args.trim() === '' ? {} : JSON.parse(args)
    }
    return fn.name && args && typeof args === 'object' && !Array.isArray(args)
      ? { name: fn.name, arguments: args as Record<string, unknown> } : null
  } catch { return null }
}

function toolCalls(output: unknown): unknown[] {
  const value = output as {
    tool_calls?: unknown[]
    response?: unknown
    choices?: { message?: { tool_calls?: unknown[]; content?: unknown } }[]
  }
  const calls = value?.tool_calls ?? value?.choices?.[0]?.message?.tool_calls
  if (Array.isArray(calls) && calls.length > 0) return calls

  // Fallback extraction for models emitting inline JSON or <tool_call> tags in text
  const rawContent = value?.choices?.[0]?.message?.content ?? value?.response
  if (typeof rawContent === 'string' && rawContent.length <= 1500) {
    const tagMatch = rawContent.match(/<tool_call>\s*([\s\S]+?)\s*<\/tool_call>/i)
    const candidate = (tagMatch ? tagMatch[1] : rawContent).trim()
    if (candidate.startsWith('{') && candidate.endsWith('}')) {
      try {
        const parsed = JSON.parse(candidate) as Record<string, unknown>
        if (typeof parsed.name === 'string') return [parsed]
        if (Array.isArray(parsed.tool_calls)) return parsed.tool_calls
      } catch { /* ignore */ }
    }
  }
  return []
}

export function functionCall(output: unknown): { name: string; arguments: Record<string, unknown> } | null {
  const calls = toolCalls(output)
  return calls.length === 1 ? parseCall(calls[0]) : null
}

function sanitizeArgs(args: Record<string, unknown>): Record<string, unknown> | null {
  const keys = Object.keys(args)
  if (keys.length > 8) return null
  const out: Record<string, unknown> = {}
  for (const key of keys) {
    if (!/^[a-z0-9_]{1,28}$/.test(key)) return null
    const val = args[key]
    if (typeof val === 'string') {
      if (val.length > 160) return null
      out[key] = val.trim()
    } else if (typeof val === 'boolean') {
      out[key] = val
    } else if (typeof val === 'number' && Number.isFinite(val) && val >= 0 && val <= 100000) {
      out[key] = val
    } else if (val !== null && val !== undefined) {
      return null
    }
  }
  return out
}

function topicsForToolCall(call: ToolCall): string[] {
  switch (call.name) {
    case 'consultar_sucursales': {
      const list: string[] = []
      const asksOpen = Boolean(call.arguments.solo_abiertas || call.arguments.hora)
      const asksHours = Boolean(call.arguments.incluir_horario || call.arguments.solo_24_horas || call.arguments.fecha)
      const asksAddress = Boolean(call.arguments.incluir_direccion)
      if (asksOpen) list.push('abierta')
      if (asksHours || (!asksOpen && !asksAddress)) list.push('horario')
      if (asksAddress || (!asksOpen && !asksHours && !call.arguments.sucursal)) list.push('direccion')
      return list
    }
    case 'consultar_promociones':
      return ['promociones']
    case 'consultar_productos': {
      const list = ['disponibilidad']
      if (call.arguments.incluir_precio || call.arguments.presupuesto_max_bs !== undefined || call.arguments.alternativa === 'mas_barato') {
        list.push('precio')
      }
      return list
    }
    case 'consultar_servicios': {
      const t = String(call.arguments.tipo || 'todos')
      return t === 'delivery' ? ['delivery'] : (t === 'pagos' || t === 'facturacion' ? ['pagos'] : ['delivery', 'pagos'])
    }
    default:
      return []
  }
}

export function parseAgentPlan(output: unknown, local: string[]): AgentPlan | null {
  const calls = toolCalls(output)
  if (calls.length < 1 || calls.length > 4) return null

  // Legacy consultar_santidad compatibility
  const parsedCalls: ToolCall[] = []
  let hasLegacy = false
  let hasModern = false
  for (const raw of calls) {
    const call = parseCall(raw)
    if (!call || !ALLOWED_TOOLS.includes(call.name as typeof ALLOWED_TOOLS[number])) return null
    if (call.name === 'consultar_santidad') {
      hasLegacy = true
    } else {
      hasModern = true
      const clean = sanitizeArgs(call.arguments)
      if (!clean) return null
      parsedCalls.push({ name: call.name, arguments: clean })
    }
  }

  if (hasLegacy && !hasModern) {
    const resolved = topicsFrom(output, local)
    if (resolved === null) return null
    return {
      toolCalls: [],
      topics: resolved,
      toolNames: ['consultar_santidad'],
      directReply: false
    }
  }
  if (hasLegacy && hasModern) return null

  const nonDirect = parsedCalls.filter(c => c.name !== 'responder_directo')
  if (nonDirect.length === 0) {
    // Only allow responder_directo when the local detector ACTUALLY identified courtesy/identity (never on 'desconocida')!
    const isGenuineCourtesy = local.length > 0 && local.every(i => COURTESY.includes(i))
    if (!isGenuineCourtesy) return null
    return {
      toolCalls: [],
      topics: [],
      toolNames: ['responder_directo'],
      directReply: true
    }
  }

  const rawTopics = [...new Set(nonDirect.flatMap(topicsForToolCall))]
  // Trust modern structured tool calls from the AI without letting local regex veto them
  const finalTopics = rawTopics.filter(t => TOPICS.includes(t)).slice(0, 5)

  return {
    toolCalls: nonDirect,
    topics: finalTopics,
    toolNames: [...new Set(nonDirect.map(c => c.name))],
    directReply: false
  }
}

export function parseJsonAgentPlan(output: unknown, local: string[]): AgentPlan | null {
  const topics = jsonTopicsFrom(output, local)
  if (topics === null) return null
  return {
    toolCalls: [],
    topics,
    toolNames: ['consultar_santidad'],
    directReply: false
  }
}

export function topicsFrom(output: unknown, local: string[]): string[] | null {
  const calls = toolCalls(output)
  if (calls.length < 1 || calls.length > 4) return null
  const topics = new Set<string>()
  for (const raw of calls) {
    const call = parseCall(raw)
    if (call?.name !== 'consultar_santidad') return null
    const values = readTopics(call.arguments)
    if (!values) return null
    for (const topic of values) topics.add(topic)
  }
  return topics.size <= 4 ? resolveTopics([...topics], local) : null
}

export function jsonTopicsFrom(output: unknown, local: string[]): string[] | null {
  const result = output as { response?: unknown; choices?: { message?: { content?: unknown } }[] }
  let content = result?.choices?.[0]?.message?.content ?? result?.response ?? output
  if (typeof content === 'string') {
    if (content.length > 1024) return null
    const cleaned = content.trim().replace(/^```(?:json)?\s*([\s\S]+?)\s*```$/i, '$1')
    try {
      content = JSON.parse(cleaned)
    } catch {
      const jsonMatch = cleaned.match(/\{[\s\S]*"temas"\s*:\s*\[[^\]]*\][\s\S]*\}/)
      if (!jsonMatch) return null
      try { content = JSON.parse(jsonMatch[0]) } catch { return null }
    }
  }
  const topics = readTopics(content)
  return topics ? resolveTopics(topics, local) : null
}

export function planFromLocalIntents(intents: string[]): AgentPlan | null {
  const op = [...new Set(intents.filter(t => TOPICS.includes(t)))]
  if (!op.length) return null
  const names: string[] = []
  if (op.some(t => ['horario', 'abierta', 'direccion', 'sucursales', 'cercana'].includes(t))) names.push('consultar_sucursales')
  if (op.includes('promociones')) names.push('consultar_promociones')
  if (op.some(t => ['producto', 'disponibilidad', 'precio'].includes(t))) names.push('consultar_productos')
  if (op.some(t => ['delivery', 'pagos'].includes(t))) names.push('consultar_servicios')
  return {
    toolCalls: [],
    topics: op.slice(0, 4),
    toolNames: names.length ? names : ['consultar_santidad'],
    directReply: false
  }
}

function readTopics(args: unknown): string[] | null {
  if (!args || typeof args !== 'object' || Object.keys(args).join() !== 'temas') return null
  const topics = (args as { temas: unknown }).temas
  if (!Array.isArray(topics) || topics.length < 1 || topics.length > 4
    || topics.some(topic => typeof topic !== 'string' || !INTERPRETATION_TOPICS.includes(topic))) return null
  return topics
}

function resolveTopics(topics: string[], local: string[]): string[] | null {
  const known = local.filter(topic => topic !== 'desconocida')
  if (!known.length) return [...new Set(topics.filter(topic => TOPICS.includes(topic)))]
  // Preserve verified local intent groups while rejecting contradictory unrelated topics
  const matches = known.some(intent => topics.includes(intent)
    || RELATED_TOPICS.some(group => group.includes(intent) && topics.some(topic => group.includes(topic))))
  return matches ? known.filter(topic => TOPICS.includes(topic)) : null
}
