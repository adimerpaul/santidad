import { infer, InferenceBudgetError } from './ai'
import { COURTESY, integer, MODELS, TOPICS, validEvent } from './config'
import { ApiError, laravel } from './laravel'
import { buildWritePrompt, DIRECT_COURTESY, INTERPRET } from './prompts'
import {
  agentTools,
  INTERPRETATION_TOPICS,
  parseAgentPlan,
  parseJsonAgentPlan,
  planFromLocalIntents,
  type AgentPlan
} from './tools'
import type { Context, DeferredUsage, Env, Event, Grounding, ToolCall, Usage } from './types'
import { validateDraftOutput } from './validation'

export interface AgentDecision {
  plan: AgentPlan
  activeModel: string
  deferredUsage?: DeferredUsage
}

function resolveCandidateModels(env: Env, context: Context): string[] {
  const primary = MODELS.includes(context.settings.model as typeof MODELS[number])
    ? context.settings.model
    : env.AI_PRIMARY_MODEL
  const secondary = context.settings.fallback_model || env.AI_FALLBACK_MODEL
  return [...new Set([primary, secondary].filter(model => model && MODELS.includes(model as typeof MODELS[number])))]
}

function isPureCourtesyFastPath(context: Context): boolean {
  const hasHistoryOrPending = Boolean(context.context?.pending || context.memory?.pending || context.memory?.ambiguous_time)
  if (hasHistoryOrPending) return false
  const msg = (context.message || context.query || '').trim()
  return msg.length <= 45
    && context.intents.length === 1
    && COURTESY.includes(context.intents[0])
    && !context.intents.some(i => TOPICS.includes(i))
}

export async function decideTools(
  env: Env,
  context: Context,
  eventId: string | null,
  lease: string,
  deadline: number,
  report?: (usage: Usage) => void,
  batched = false
): Promise<AgentDecision> {
  if (context.budget_denied) {
    throw new InferenceBudgetError('Daily budget or call limit')
  }
  const models = resolveCandidateModels(env, context)
  if (!models.length) throw new Error('No authorized AI model')

  // Fast-path: pure short greetings/thanks/farewells skip tool-decision LLM call completely!
  if (batched && isPureCourtesyFastPath(context)) {
    return {
      plan: { toolCalls: [], topics: [], toolNames: ['responder_directo'], directReply: true },
      activeModel: models[0]
    }
  }

  const userPayload = JSON.stringify({
    mensaje: context.message || context.query || context.signals.join(' '),
    ...(context.fecha_actual ? { fecha_actual: context.fecha_actual } : {}),
    pistas_locales: context.intents,
    sucursales_disponibles: context.branches,
    memoria: context.memory || context.context,
    historial_reciente: context.history
  })

  const known = context.intents.filter(intent => intent !== 'desconocida' && INTERPRETATION_TOPICS.includes(intent))
  const example = JSON.stringify({ temas: known.length ? known.slice(0, 4) : ['desconocida'] })
  const attempts = [
    ...models.map(model => ({ model, structured: false })),
    { model: models[0], structured: true }
  ]

  let anyModelRan = false
  let firstCallId = batched ? (context.initial_call ?? null) : null
  for (const { model, structured } of attempts) {
    if (Date.now() >= deadline) break
    const parse = structured ? parseJsonAgentPlan : parseAgentPlan
    const prompt = structured
      ? 'Clasifica la consulta de atención al cliente. Devuelve solo JSON con la clave "temas" y de uno a cuatro valores de esta lista: '
        + INTERPRETATION_TOPICS.join(', ') + '. Conserva las intenciones detectadas cuando sean claras. Ejemplo: ' + example
      : INTERPRET

    let capturedDeferred: DeferredUsage | undefined
    const usePreReserved = firstCallId
    firstCallId = null // Only the very first attempt uses the pre-reserved call ID

    try {
      const output = await infer(
        env,
        eventId,
        lease,
        model,
        {
          messages: [{ role: 'system', content: prompt }, { role: 'user', content: userPayload }],
          temperature: 0.1,
          ...(structured ? {} : { tools: agentTools })
        },
        deadline,
        out => parse(out, context.intents) !== null,
        report,
        usePreReserved ? { preReservedCallId: usePreReserved, deferUsage: d => { capturedDeferred = d } } : undefined
      )
      anyModelRan = true
      const plan = parse(output, context.intents)
      if (plan) {
        return { plan, activeModel: model, deferredUsage: capturedDeferred }
      }
      // Output was invalid; if usage was deferred, flush it now before next attempt
      if (capturedDeferred) {
        await laravel(env, {
          action: 'usage', event_id: eventId, lease,
          call_id: capturedDeferred.call_id, usage: capturedDeferred.usage
        }, Math.max(deadline, Date.now() + 3000))
      }
    } catch (error) {
      if (error instanceof ApiError || error instanceof InferenceBudgetError) throw error
    }
  }
  if (batched && anyModelRan) {
    const rescued = planFromLocalIntents(context.intents)
    if (rescued) {
      return { plan: rescued, activeModel: models[0] }
    }
  }
  throw new Error('Invalid AI interpretation')
}

export async function interpret(
  env: Env, context: Context, eventId: string | null, lease: string, deadline: number, report?: (usage: Usage) => void
): Promise<string[]> {
  const decision = await decideTools(env, context, eventId, lease, deadline, report, false)
  return decision.plan.topics
}

export interface VerifiedLookup {
  facts?: string
  verified_facts?: Record<string, string> | []
  phrases?: string[]
  tool_results?: Record<string, unknown> | []
  grounding?: Grounding
  handoff?: boolean
  can_write?: boolean
  indicator?: string
  resolved_topics?: string[]
  draft_call?: string | null
  budget_denied?: boolean
}

export interface ComposeResult {
  topics: string[]
  tool_calls: ToolCall[]
  tools: string[]
  direct_reply: boolean
  draft: string | null
  draft_reason: string | null
  unreported_usage: DeferredUsage[]
}

export async function compose(
  env: Env,
  context: Context,
  eventId: string | null,
  lease: string,
  deadline: number,
  lookup: (plan: AgentPlan, deferredUsage?: DeferredUsage) => Promise<VerifiedLookup>,
  report?: (usage: Usage) => void,
  batched = false
): Promise<ComposeResult> {
  const decision = await decideTools(env, context, eventId, lease, deadline, report, batched)
  const { plan, activeModel } = decision
  const unreported: DeferredUsage[] = []

  // Direct courtesy fast-path (greetings, thanks, farewells, bot identity): zero DB lookup needed!
  if (plan.directReply) {
    if (decision.deferredUsage) unreported.push(decision.deferredUsage)
    const preReservedForCourtesy = batched && isPureCourtesyFastPath(context) ? (context.initial_call ?? null) : null
    if (Date.now() + 2500 >= deadline) {
      return {
        topics: [], tool_calls: [], tools: plan.toolNames, direct_reply: true,
        draft: null, draft_reason: 'draft_timeout', unreported_usage: unreported
      }
    }
    try {
      let courtesyDeferred: DeferredUsage | undefined
      const output = await infer(
        env,
        eventId,
        lease,
        activeModel,
        {
          messages: [
            { role: 'system', content: DIRECT_COURTESY },
            ...(context.history || []).slice(-4),
            { role: 'user', content: context.message || context.query || 'Hola' }
          ],
          temperature: 0.35
        },
        deadline,
        out => validateDraftOutput(out, { prices: [], price_allowed: false, percentages: [], hours: [] }).text !== null,
        report,
        preReservedForCourtesy
          ? { preReservedCallId: preReservedForCourtesy, deferUsage: d => { courtesyDeferred = d } }
          : undefined
      )
      if (courtesyDeferred) unreported.push(courtesyDeferred)
      const validated = validateDraftOutput(output, { prices: [], price_allowed: false, percentages: [], hours: [] })
      return {
        topics: [],
        tool_calls: [],
        tools: plan.toolNames,
        direct_reply: true,
        draft: validated.text,
        draft_reason: validated.text ? null : (validated.reason || 'invalid_draft'),
        unreported_usage: unreported
      }
    } catch (error) {
      return {
        topics: [],
        tool_calls: [],
        tools: plan.toolNames,
        direct_reply: true,
        draft: null,
        draft_reason: error instanceof InferenceBudgetError ? 'budget_exhausted' : 'model_error',
        unreported_usage: unreported
      }
    }
  }

  // Execute controlled Laravel tools
  const data = await lookup(plan, decision.deferredUsage)
  const resolvedTopics = data.resolved_topics?.length ? data.resolved_topics : plan.topics
  if (data.handoff) {
    return {
      topics: resolvedTopics, tool_calls: plan.toolCalls, tools: plan.toolNames, direct_reply: false,
      draft: null, draft_reason: 'handoff_policy', unreported_usage: unreported
    }
  }
  if (data.can_write === false) {
    return {
      topics: resolvedTopics, tool_calls: plan.toolCalls, tools: plan.toolNames, direct_reply: false,
      draft: null, draft_reason: 'interactive_template', unreported_usage: unreported
    }
  }
  if (data.budget_denied) {
    return {
      topics: resolvedTopics, tool_calls: plan.toolCalls, tools: plan.toolNames, direct_reply: false,
      draft: null, draft_reason: 'budget_exhausted', unreported_usage: unreported
    }
  }

  const hasToolResults = data.tool_results && !Array.isArray(data.tool_results) && Object.keys(data.tool_results).length > 0
  const legacyFacts = data.verified_facts && !Array.isArray(data.verified_facts) && Object.keys(data.verified_facts).length > 0
    ? data.verified_facts
    : undefined
  if (!hasToolResults && !legacyFacts) {
    return {
      topics: resolvedTopics, tool_calls: plan.toolCalls, tools: plan.toolNames, direct_reply: false,
      draft: null, draft_reason: 'verified_draft_unavailable', unreported_usage: unreported
    }
  }

  if (Date.now() + 2500 >= deadline) {
    return {
      topics: resolvedTopics, tool_calls: plan.toolCalls, tools: plan.toolNames, direct_reply: false,
      draft: null, draft_reason: 'draft_timeout', unreported_usage: unreported
    }
  }

  const recentUserHistory = (context.history || []).filter(h => h.role === 'user').slice(-2)
  const writerInput = {
    mensaje_cliente: context.message || context.query || context.signals.join(' '),
    ...(recentUserHistory.length ? { preguntas_previas_cliente: recentUserHistory.map(h => h.content) } : {}),
    memoria: context.memory,
    datos_verificados: hasToolResults ? data.tool_results : legacyFacts
  }

  try {
    let draftDeferred: DeferredUsage | undefined
    const output = await infer(
      env,
      eventId,
      lease,
      activeModel,
      {
        messages: [
          { role: 'system', content: buildWritePrompt(hasToolResults ? (data.tool_results as Record<string, unknown>) : undefined, Boolean(context.history?.length)) },
          { role: 'user', content: JSON.stringify(writerInput) }
        ],
        temperature: 0.3
      },
      deadline,
      out => validateDraftOutput(out, data.grounding, legacyFacts, data.phrases).text !== null,
      report,
      data.draft_call
        ? { preReservedCallId: data.draft_call, deferUsage: d => { draftDeferred = d } }
        : undefined
    )
    if (draftDeferred) unreported.push(draftDeferred)
    const validated = validateDraftOutput(output, data.grounding, legacyFacts, data.phrases)
    return {
      topics: resolvedTopics,
      tool_calls: plan.toolCalls,
      tools: plan.toolNames,
      direct_reply: false,
      draft: validated.text,
      draft_reason: validated.text ? null : (validated.reason || 'invalid_draft'),
      unreported_usage: unreported
    }
  } catch (error) {
    return {
      topics: resolvedTopics,
      tool_calls: plan.toolCalls,
      tools: plan.toolNames,
      direct_reply: false,
      draft: null,
      draft_reason: error instanceof InferenceBudgetError ? 'budget_exhausted' : 'model_error',
      unreported_usage: unreported
    }
  }
}

export async function processEvent(env: Env, event: Event, failedQueue: boolean): Promise<void> {
  const deadline = Date.now() + integer(env.AI_TOTAL_TIMEOUT_MS, 25000, 5000, 45000)
  const lease = crypto.randomUUID()
  const auth = { event_id: event.event_id, lease }
  const context = await laravel<Context>(env, { action: 'claim', ...auth, reserve_call: env.AI_ENABLED === 'true' && !failedQueue }, deadline)
  if (context.skip) return
  const fallback = () => laravel(env, { action: 'fallback', ...auth }, Date.now() + 35000)
  if (failedQueue || context.local || env.AI_ENABLED !== 'true') {
    await fallback()
    return
  }
  const hasBatchedClaim = Boolean(context.initial_call || context.budget_denied)
  let proposal: ComposeResult
  try {
    proposal = await compose(
      env,
      context,
      event.event_id,
      lease,
      deadline,
      (plan, deferredUsage) => laravel(env, {
        action: 'tools',
        ...auth,
        topics: plan.topics,
        ...(plan.toolCalls.length ? { tool_calls: plan.toolCalls } : {}),
        ...(deferredUsage ? { report_usage: deferredUsage } : {}),
        ...(hasBatchedClaim ? { reserve_draft: true } : {})
      }, deadline),
      undefined,
      hasBatchedClaim
    )
  } catch (error) {
    if (error instanceof ApiError && [401, 403, 409, 422].includes(error.status)) throw error
    await fallback()
    return
  }
  const lastUsage = proposal.unreported_usage.at(-1)
  // A lost finish response is retried through the queue claim, never by switching engines.
  await laravel(env, {
    action: 'finish',
    ...auth,
    draft: proposal.draft,
    ...(proposal.direct_reply ? { direct_reply: true } : {}),
    ...(lastUsage ? { report_usage: lastUsage } : {})
  }, Date.now() + 35000)
}

export async function consume(batch: MessageBatch<Event>, env: Env): Promise<void> {
  for (const message of batch.messages) {
    if (!validEvent(message.body)) { message.ack(); continue }
    const started = Date.now()
    try {
      await processEvent(env, message.body, batch.queue === 'santidad-whatsapp-failed')
      message.ack()
    } catch (error) {
      // 404 means deleted conversation. Conflict is retried because a lease may still be in progress.
      if (error instanceof ApiError && error.status === 404) message.ack()
      else {
        console.warn('SANTIDAD_DIAGNOSTIC', {
          stage: 'queue_retry', status: error instanceof ApiError ? error.status : null, latency_ms: Date.now() - started
        })
        message.retry({ delaySeconds: 95 })
      }
    }
  }
}
