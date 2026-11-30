import { integer, MODELS, UUID } from './config'
import { laravel } from './laravel'
import type { DeferredUsage, Env, Usage } from './types'

export class InferenceBudgetError extends Error {}

export interface InferOptions {
  preReservedCallId?: string | null
  deferUsage?: (entry: DeferredUsage) => void
}

export async function infer(
  env: Env, eventId: string | null, lease: string, model: string,
  body: Record<string, unknown>, deadline: number, validate?: (output: unknown) => boolean,
  report?: (usage: Usage) => void,
  options?: InferOptions
): Promise<unknown> {
  if (!MODELS.includes(model as typeof MODELS[number])) throw new Error('Model is not authorized')
  const maxBytes = integer(env.AI_MAX_INPUT_BYTES, 12288, 1024, 16384)
  body.max_tokens = integer(env.AI_MAX_OUTPUT_TOKENS, 2000, 64, 2048)
  if (new TextEncoder().encode(JSON.stringify(body)).length > maxBytes) throw new Error('Input limit')

  const hasPreReserved = typeof options?.preReservedCallId === 'string' && UUID.test(options.preReservedCallId)
  const callId = hasPreReserved ? options!.preReservedCallId! : crypto.randomUUID()
  const auth = { event_id: eventId, lease, call_id: callId }

  if (!hasPreReserved) {
    const grant = await laravel<{ allowed: boolean }>(env, { action: 'reserve', ...auth }, deadline)
    if (!grant.allowed) throw new InferenceBudgetError('Daily budget or call limit')
  }

  const started = Date.now()
  const usage: Usage = {}
  let failed = false
  try {
    const remaining = deadline - Date.now()
    if (remaining <= 0) throw new Error('Deadline exceeded')
    let timeout: ReturnType<typeof setTimeout> | undefined
    const output = await Promise.race([
      env.AI.run(model, body),
      new Promise<never>((_, reject) => { timeout = setTimeout(() => reject(new Error('AI deadline')), remaining) })
    ]).finally(() => clearTimeout(timeout))
    const reported = (output as { usage?: Usage })?.usage
    for (const metric of ['prompt_tokens', 'completion_tokens', 'neurons'] as const) {
      const value = reported?.[metric]
      if (typeof value === 'number' && Number.isFinite(value) && value >= 0 && value <= 100000) usage[metric] = value
    }
    if (validate && !validate(output)) usage.invalid = 1
    return output
  } catch (error) {
    failed = true
    usage.errors = 1
    throw error
  } finally {
    usage.latency_ms = Math.min(120000, Date.now() - started)
    report?.(usage)
    if (!failed && options?.deferUsage) {
      options.deferUsage({ call_id: callId, usage })
    } else {
      // If this callback fails, the reservation stays charged and Queue retries the event.
      await laravel(env, { action: 'usage', ...auth, usage }, Math.max(deadline, Date.now() + 3000))
    }
  }
}
