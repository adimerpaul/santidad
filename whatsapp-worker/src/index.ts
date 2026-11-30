import { infer, InferenceBudgetError } from './ai'
import { integer, UUID, validEvent } from './config'
import { ApiError, laravel } from './laravel'
import { compose, consume, type VerifiedLookup } from './queue'
import { verify } from './security'
import type { Context, Env, Event, Usage } from './types'

export default {
  async fetch(request: Request, env: Env): Promise<Response> {
    const path = new URL(request.url).pathname
    if (request.method !== 'POST' || !['/events', '/probe', '/preview'].includes(path)) return new Response('', { status: 404 })
    if (Number(request.headers.get('Content-Length') || 0) > 16384) return new Response('', { status: 413 })
    const body = await request.text()
    if (!await verify(request, body, env.SANTIDAD_SHARED_SECRET)) return new Response('', { status: 401 })
    let data: Record<string, unknown>
    try { data = JSON.parse(body) } catch { return new Response('', { status: 422 }) }
    if (!data || typeof data !== 'object' || Array.isArray(data)) return new Response('', { status: 422 })
    if (path === '/events' && !validEvent(data)) return new Response('', { status: 422 })
    try {
      const hasBatchedPreview = path === '/preview' && typeof data.initial_call === 'string' && UUID.test(data.initial_call)
      if (!hasBatchedPreview) {
        // Laravel stores nonce uniqueness across Worker isolates; batched preview already reserved a single-use call UUID.
        await laravel(env, {
          action: 'authorize', lease: crypto.randomUUID(),
          publication_nonce: request.headers.get('X-Santidad-Nonce'),
          event_id: path === '/events' ? data.event_id : null
        })
      }
      if (path === '/events') {
        await env.MESSAGES.send(data as unknown as Event)
        return Response.json({ accepted: true }, { status: 202 })
      }
      const lease = crypto.randomUUID()
      const deadline = Date.now() + (path === '/preview' ? integer(env.AI_TOTAL_TIMEOUT_MS, 28000, 5000, 45000) : 10000)
      if (path === '/probe') {
        await infer(env, null, lease, String(data.model || env.AI_PRIMARY_MODEL), {
          messages: [{ role: 'user', content: 'Prueba ficticia de conexión. Responde OK.' }]
        }, deadline)
        return Response.json({ available: true })
      }
      if (!Array.isArray(data.signals) || !Array.isArray(data.intents) || data.signals.length > 24 || data.intents.length > 12
        || typeof data.simulation_id !== 'string' || !UUID.test(data.simulation_id)) {
        return new Response('', { status: 422 })
      }
      const context = data as unknown as Context
      const usage: Usage[] = []
      const executedTools: string[] = []
      let stage = 'interpretation'
      try {
        const proposal = await compose(
          env,
          context,
          null,
          lease,
          deadline,
          async (plan, deferredUsage) => {
            stage = 'simulation_tools'
            const facts = await laravel<VerifiedLookup>(env, {
              action: 'simulation_tools',
              simulation_id: data.simulation_id,
              lease,
              topics: plan.topics,
              ...(plan.toolCalls.length ? { tool_calls: plan.toolCalls } : {}),
              ...(deferredUsage ? { report_usage: deferredUsage } : {}),
              ...(hasBatchedPreview ? { reserve_draft: true } : {})
            }, deadline)
            for (const name of plan.toolNames) {
              if (!executedTools.includes(name)) executedTools.push(name)
            }
            return facts
          },
          call => usage.push(call),
          hasBatchedPreview
        )
        const reportedTools = [...executedTools]
        for (const name of proposal.tools) {
          if (!reportedTools.includes(name)) reportedTools.push(name)
        }
        if (proposal.draft && !reportedTools.includes('redactar_respuesta')) {
          reportedTools.push('redactar_respuesta')
        }
        return Response.json({
          result: {
            ...proposal,
            protocol: 3,
            used_ai: true,
            tools: reportedTools,
            usage
          }
        })
      } catch (error) {
        const status = error instanceof ApiError ? error.status : null
        console.warn('SANTIDAD_DIAGNOSTIC', { stage, status })
        return Response.json({
          result: {
            protocol: 3,
            used_ai: false,
            tools: executedTools,
            usage,
            status,
            reason: error instanceof InferenceBudgetError ? 'budget_exhausted'
              : (stage === 'simulation_tools' ? 'simulation_tools_failed'
                  : (error instanceof ApiError ? 'simulation_callback_failed' : 'inference_fallback'))
          }
        })
      }
    } catch (error) {
      console.error('SANTIDAD_DIAGNOSTIC', { stage: path, status: error instanceof ApiError ? error.status : null })
      return Response.json({ available: false }, { status: 503 })
    }
  },
  queue: consume
} satisfies ExportedHandler<Env, Event>
