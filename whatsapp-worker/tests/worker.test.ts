import assert from 'node:assert/strict'
import { test, afterEach } from 'node:test'
import { createHmac, createHash } from 'node:crypto'
import worker from '../src/index'
import { ApiError, laravel } from '../src/laravel'
import { signedHeaders, verify } from '../src/security'
import { topicsFrom } from '../src/tools'
import { consume, interpret, processEvent } from '../src/queue'
import { validEvent } from '../src/config'
import type { Context, Env, Event } from '../src/types'
import { readFileSync } from 'node:fs'

const secret = 's'.repeat(64)
const originalFetch = globalThis.fetch
afterEach(() => { globalThis.fetch = originalFetch })

const tool = (topics: string[]) => ({ tool_calls: [{ name: 'consultar_santidad', arguments: { temas: topics } }] })
const event = (): Event => ({ event_id: crypto.randomUUID(), version: 1, type: 'message', created_at: '2026-11-24 17:00:00' })
const context = (): Context => ({
  skip: false, local: false, signals: ['horario'], intents: ['horario'],
  context: { topics: [], has_product: false, has_branch: false },
  settings: { enabled: true, contingency: false, model: '@cf/ibm-granite/granite-4.0-h-micro', fallback_model: '', limit: 10000 }
})
function env(): Env {
  return {
    SANTIDAD_SHARED_SECRET: secret, SANTIDAD_API_URL: 'https://api.example/api/internal/whatsapp-ai/execute',
    AI: { run: async () => tool(['horario']) }, MESSAGES: { send: async () => {} }, AI_ENABLED: 'true',
    AI_PRIMARY_MODEL: '@cf/ibm-granite/granite-4.0-h-micro', AI_FALLBACK_MODEL: '',
    AI_MAX_INPUT_BYTES: '8192', AI_MAX_OUTPUT_TOKENS: '256', AI_TOTAL_TIMEOUT_MS: '25000'
  }
}
function api(handler: (body: Record<string, any>) => unknown | Response | Promise<unknown>) {
  globalThis.fetch = async (_url, options) => {
    const value = await handler(JSON.parse(String(options?.body)))
    return value instanceof Response ? value : Response.json(value)
  }
}

test('HMAC matches PHP canonical body, rejects tampering, old timestamp and HTTP', async () => {
  const body = JSON.stringify({ text: 'Dirección Ñuflo' })
  const headers = await signedHeaders(secret, 'POST', '/events', body)
  const canonical = ['POST', '/events', headers['X-Santidad-Time'], headers['X-Santidad-Nonce'],
    createHash('sha256').update(body).digest('hex')].join('\n')
  assert.equal(headers['X-Santidad-Signature'], createHmac('sha256', secret).update(canonical).digest('hex'))
  assert.equal(await verify(new Request('https://worker.example/events', { method: 'POST', headers }), body, secret), true)
  assert.equal(await verify(new Request('https://worker.example/events', { method: 'POST', headers }), body + ' ', secret), false)
  assert.equal(await verify(new Request('http://worker.example/events', { method: 'POST', headers }), body, secret), false)
  headers['X-Santidad-Time'] = '1'
  assert.equal(await verify(new Request('https://worker.example/events', { method: 'POST', headers }), body, secret), false)
})

test('strict event and function schemas prevent SQL, arbitrary topics and changed local intent', () => {
  assert.equal(validEvent(event()), true)
  assert.equal(validEvent({ ...event(), phone: '59178887777' }), false)
  assert.deepEqual(topicsFrom(tool(['horario', 'precio']), ['horario']), ['horario'])
  assert.equal(topicsFrom(tool(['precio']), ['horario']), null)
  assert.equal(topicsFrom(tool(['ejecutar_sql']), ['desconocida']), null)
  assert.equal(topicsFrom({ tool_calls: [{ name: 'consultar_santidad', arguments: '{"temas":["horario"],"sql":"DELETE"}' }] }, ['horario']), null)
  assert.equal(topicsFrom({ response: '999 Bs' }, ['precio']), null)
})

test('producer checks replay in Laravel and publishes compact event once per authenticated request', async () => {
  const value = env()
  const seen = new Set<string>()
  let published = 0
  value.MESSAGES.send = async () => { published++ }
  api(body => {
    assert.equal(body.action, 'authorize')
    if (seen.has(body.publication_nonce)) return new Response('', { status: 409 })
    seen.add(body.publication_nonce)
    return { ok: true }
  })
  const body = JSON.stringify(event())
  const headers = await signedHeaders(secret, 'POST', '/events', body)
  const make = () => new Request('https://worker.example/events', { method: 'POST', headers, body })
  assert.equal((await worker.fetch(make(), value)).status, 202)
  assert.equal((await worker.fetch(make(), value)).status, 503)
  assert.equal(published, 1)
})

test('producer sends no external request with invalid signature', async () => {
  api(() => assert.fail('Unexpected request'))
  const response = await worker.fetch(new Request('https://worker.example/events', { method: 'POST', body: '{}' }), env())
  assert.equal(response.status, 401)
})

test('consumer accepts verified references with optional courtesy prose', async () => {
  for (const draft of ['Con gusto.\n[horario]', '[horario]']) {
  const value = env()
  const requests: Record<string, any>[] = []
  const outputs = [tool(['horario']), { response: draft }]
  value.AI.run = async () => outputs.shift()
  api(body => {
    requests.push(body)
    if (body.action === 'claim') return context()
    if (body.action === 'reserve') return { allowed: true }
    if (body.action === 'tools') return { verified_facts: { horario: 'Central abre de 08:00 a 20:00.' }, phrases: ['Con gusto.'] }
    return { ok: true }
  })
  await processEvent(value, event(), false)
  const finish = requests.find(body => body.action === 'finish')!
  assert.equal(finish.draft, draft)
  assert.equal(finish.text, undefined)
  assert.deepEqual(requests.find(body => body.action === 'tools')?.topics, ['horario'])
  assert.equal(requests.filter(body => body.action === 'reserve').length, 2)
  }
})

test('optional fallback model handles primary timeout and invalid function output', async () => {
  for (const invalid of [false, true]) {
    const value = env()
    const ctx = context()
    ctx.settings.fallback_model = '@cf/openai/gpt-oss-20b'
    let calls = 0
    value.AI.run = async () => {
      if (++calls === 1) {
        if (invalid) return { response: 'Invented price 999' }
        throw new Error('Provider unavailable')
      }
      return tool(['horario'])
    }
    api(body => body.action === 'reserve' ? { allowed: true } : { ok: true })
    assert.deepEqual(await interpret(value, ctx, null, crypto.randomUUID(), Date.now() + 5000), ['horario'])
    assert.equal(calls, 2)
  }
})

test('quota and both model failures request local fallback through owned event', async () => {
  for (const quota of [true, false]) {
    const value = env()
    const requests: string[] = []
    value.AI.run = async () => { throw new Error('Unavailable') }
    api(body => {
      requests.push(body.action)
      if (body.action === 'claim') return context()
      if (body.action === 'reserve') return { allowed: !quota }
      return { ok: true }
    })
    await processEvent(value, event(), false)
    assert.equal(requests.at(-1), 'fallback')
    assert.equal(requests.includes('finish'), false)
  }
})

test('disabled, sensitive or interactive context and DLQ execute local fallback without inference', async () => {
  for (const kind of ['disabled', 'sensitive', 'dlq']) {
    const value = env()
    const ctx = context()
    if (kind === 'disabled') value.AI_ENABLED = 'false'
    if (kind === 'sensitive') ctx.local = true
    value.AI.run = async () => assert.fail('Unexpected inference')
    const actions: string[] = []
    api(body => {
      actions.push(body.action)
      return body.action === 'claim' ? ctx : { state: 'completed' }
    })
    await processEvent(value, event(), kind === 'dlq')
    assert.deepEqual(actions, ['claim', 'fallback'])
  }
})

test('completed or old event is skipped and lease conflict is retried with bounded delay', async () => {
  const value = env()
  value.AI.run = async () => assert.fail('Unexpected inference')
  api(() => ({ skip: true }))
  await processEvent(value, event(), false)
  let retries = 0
  api(() => new Response('', { status: 409 }))
  const batch = {
    queue: 'santidad-whatsapp-messages', messages: [{
      body: event(), ack: () => assert.fail('Must retry'), retry: (options: { delaySeconds: number }) => {
        assert.equal(options.delaySeconds, 95); retries++
      }
    }]
  } as unknown as MessageBatch<Event>
  await consume(batch, value)
  assert.equal(retries, 1)
})

test('four clients keep isolated event IDs while callbacks interleave', async () => {
  const value = env()
  value.AI_ENABLED = 'false'
  const ids = Array.from({ length: 4 }, event)
  const claims = new Map<string, string>()
  api(body => {
    if (body.action === 'claim') {
      claims.set(body.event_id, body.lease)
      return context()
    }
    assert.equal(claims.get(body.event_id), body.lease)
    return { state: 'completed' }
  })
  await Promise.all(ids.map(item => processEvent(value, item, false)))
  assert.equal(claims.size, 4)
  assert.equal(new Set(claims.values()).size, 4)
})

test('configuration is push-based, disabled by default and has bounded concurrency and DLQ', () => {
  const config = JSON.parse(readFileSync(new URL('../wrangler.jsonc', import.meta.url), 'utf8'))
  assert.equal(config.vars.AI_ENABLED, 'false')
  assert.equal(config.queues.consumers[0].max_concurrency, 2)
  assert.equal(config.queues.consumers[0].max_batch_timeout, 0)
  assert.equal(config.queues.consumers[0].dead_letter_queue, 'santidad-whatsapp-failed')
  assert.equal(config.triggers, undefined)
  assert.equal(config.queues.consumers.some((consumer: object) => 'type' in consumer), false)
})

test('Granite tool arguments accept one or two JSON layers and reject three', () => {
  const args = { temas: ['horario', 'direccion'] }
  const wrapped = (encoded: string) => ({
    choices: [{ message: { tool_calls: [{ function: { name: 'consultar_santidad', arguments: encoded } }] } }]
  })
  const single = JSON.stringify(args)
  const double = JSON.stringify(single)
  assert.deepEqual(topicsFrom(wrapped(single), ['desconocida']), args.temas)
  assert.deepEqual(topicsFrom(wrapped(double), ['desconocida']), args.temas)
  assert.equal(topicsFrom(wrapped(JSON.stringify(double)), ['desconocida']), null)
})

test('signed callbacks use manual redirects and refuse to forward credentials', async () => {
  let calls = 0
  globalThis.fetch = async (_url, options) => {
    calls++
    assert.equal(options?.redirect, 'manual')
    return new Response(null, { status: 302, headers: { Location: 'https://other.example/' } })
  }
  await assert.rejects(laravel(env(), { action: 'claim' }), error => error instanceof ApiError && error.status === 302)
  assert.equal(calls, 1)
})

test('simulator request uses shared inference and its dedicated read-only callback with automatic AI disabled', async () => {
  const value = env()
  value.AI_ENABLED = 'false'
  value.MESSAGES.send = async () => assert.fail('Simulator must not publish')
  value.AI.run = async () => ({ ...tool(['horario']), usage: { prompt_tokens: 12, completion_tokens: 6, neurons: 2 } })
  const actions: string[] = []
  api(data => {
    actions.push(data.action)
    if (data.action === 'reserve') return { allowed: true }
    if (data.action === 'simulation_tools') return { facts: 'Horario público', indicator: 'waiting' }
    return { ok: true }
  })
  const body = JSON.stringify({ ...context(), simulation_id: crypto.randomUUID() })
  const headers = await signedHeaders(secret, 'POST', '/preview', body)
  const response = await worker.fetch(new Request('https://worker.example/preview', { method: 'POST', body, headers }), value)
  const actual: any = await response.json()
  assert.equal(actual.result.used_ai, true)
  assert.deepEqual(actual.result.topics, ['horario'])
  assert.deepEqual(actual.result.tools, ['consultar_santidad'])
  assert.equal(actual.result.usage[0].neurons, 2)
  assert.deepEqual(actions, ['authorize', 'reserve', 'usage', 'simulation_tools'])
})

test('queue integration acknowledges redelivery after simulated send and lost finalization response', async () => {
  const value = env()
  const inbound = event()
  let sends = 0
  let retries = 0
  let acks = 0
  api(data => {
    assert.equal(data.event_id, inbound.event_id)
    if (data.action === 'claim') return sends ? { skip: true } : context()
    if (data.action === 'reserve') return { allowed: true }
    if (data.action === 'tools') return { facts: 'Horario verificado', indicator: 'waiting' }
    if (data.action === 'finish') {
      sends++
      return new Response(null, { status: 504 })
    }
    assert.notEqual(data.action, 'fallback')
    return { ok: true }
  })
  const batch = {
    queue: 'santidad-whatsapp-messages',
    messages: [{ body: inbound, ack: () => acks++, retry: () => retries++ }]
  } as unknown as MessageBatch<Event>
  await consume(batch, value)
  await consume(batch, value)
  assert.deepEqual({ sends, retries, acks }, { sends: 1, retries: 1, acks: 1 })
})

test('Granite can interpret a greeting as JSON after an invalid tool reply', async () => {
  const value = env()
  const ctx = context()
  ctx.intents = ['saludo']
  ctx.signals = ['hola']
  let inference = 0
  let queried = 0
  value.AI.run = async (_model, input) => {
    inference++
    const body = input as Record<string, unknown>
    if (inference === 1) {
      assert.ok(body.tools)
      return { response: '¡Hola!' }
    }
    assert.equal(body.tools, undefined)
    return { response: '{"temas":["saludo"]}' }
  }
  api(data => {
    if (data.action === 'reserve') return { allowed: true }
    if (data.action === 'simulation_tools') {
      queried++
      assert.deepEqual(data.topics, [])
      return { facts: 'Hola, soy el asistente de Santidad.', indicator: 'waiting' }
    }
    return { ok: true }
  })
  const body = JSON.stringify({ ...ctx, simulation_id: crypto.randomUUID() })
  const headers = await signedHeaders(secret, 'POST', '/preview', body)
  const response = await worker.fetch(new Request('https://worker.example/preview', { method: 'POST', body, headers }), value)
  const actual: any = await response.json()
  assert.equal(actual.result.used_ai, true)
  assert.equal(actual.result.usage[0].invalid, 1)
  assert.equal(inference, 2)
  assert.equal(queried, 1)
})

test('budget denial stops model attempts and explains traditional fallback in the simulator', async () => {
  const value = env()
  const ctx = context()
  ctx.settings.fallback_model = '@cf/openai/gpt-oss-20b'
  value.AI.run = async () => assert.fail('Budget denied')
  let reservations = 0
  api(data => {
    if (data.action === 'reserve') {
      reservations++
      return { allowed: false }
    }
    assert.equal(data.action, 'authorize')
    return { ok: true }
  })
  const body = JSON.stringify({ ...ctx, simulation_id: crypto.randomUUID() })
  const headers = await signedHeaders(secret, 'POST', '/preview', body)
  const response = await worker.fetch(new Request('https://worker.example/preview', { method: 'POST', body, headers }), value)
  const actual: any = await response.json()
  assert.equal(actual.result.used_ai, false)
  assert.equal(actual.result.reason, 'budget_exhausted')
  assert.equal(reservations, 1)
})

test('simulator distinguishes a rejected Laravel tool callback from invalid AI output', async () => {
  const value = env()
  api(data => {
    if (data.action === 'reserve') return { allowed: true }
    if (data.action === 'simulation_tools') return new Response(null, { status: 404 })
    return { ok: true }
  })
  const body = JSON.stringify({ ...context(), simulation_id: crypto.randomUUID() })
  const headers = await signedHeaders(secret, 'POST', '/preview', body)
  const response = await worker.fetch(new Request('https://worker.example/preview', { method: 'POST', body, headers }), value)
  const actual: any = await response.json()
  assert.equal(actual.result.protocol, 3)
  assert.equal(actual.result.used_ai, false)
  assert.equal(actual.result.reason, 'simulation_tools_failed')
  assert.equal(actual.result.status, 404)
})

test('AI-first simulator batches reservations, executes structured tools and validates natural prose', async () => {
  const value = env()
  const initialCall = crypto.randomUUID()
  const draftCall = crypto.randomUUID()
  let step = 0
  value.AI.run = async () => {
    step++
    if (step === 1) {
      return {
        tool_calls: [{ name: 'consultar_promociones', arguments: { sucursal: 'Central' } }],
        usage: { prompt_tokens: 40, completion_tokens: 12, neurons: 3 }
      }
    }
    return {
      response: '¡Hola! 😊 Hoy en la sucursal *Central* tenemos la promoción *Cuidado Diario* con *15%* de descuento en cuidado personal. Si buscas algún producto en especial, avísame y te confirmo su precio.',
      usage: { prompt_tokens: 80, completion_tokens: 38, neurons: 5 }
    }
  }
  const actions: string[] = []
  api(data => {
    actions.push(data.action)
    if (data.action === 'simulation_tools') {
      assert.equal(data.reserve_draft, true)
      assert.equal(data.report_usage.call_id, initialCall)
      assert.equal(data.tool_calls[0].name, 'consultar_promociones')
      return {
        can_write: true,
        draft_call: draftCall,
        tool_results: {
          empresa: 'Farmacias Santidad Divina',
          promociones: {
            sucursal_filtrada: 'Central',
            total_vigentes: 1,
            lista: [{ nombre: 'Cuidado Diario', porcentaje: 15, sucursales: 'Central' }]
          }
        },
        grounding: {
          prices: [], price_allowed: false, percentages: [15], hours: [], exact_times: [],
          checked_open: false, any_open: false, has_unverified_hours: false,
          checked_stock: false, any_stock: false, urls: [], phones: []
        }
      }
    }
    return { ok: true }
  })
  const body = JSON.stringify({
    ...context(),
    message: 'hola que promociones tienen en central?',
    intents: ['saludo', 'promociones'],
    simulation_id: crypto.randomUUID(),
    initial_call: initialCall
  })
  const headers = await signedHeaders(secret, 'POST', '/preview', body)
  const response = await worker.fetch(new Request('https://worker.example/preview', { method: 'POST', body, headers }), value)
  const actual: any = await response.json()
  assert.equal(actual.result.protocol, 3)
  assert.equal(actual.result.used_ai, true)
  assert.deepEqual(actual.result.tools, ['consultar_promociones', 'redactar_respuesta'])
  assert.deepEqual(actual.result.topics, ['promociones'])
  assert.ok(actual.result.draft.includes('15%'))
  assert.equal(actual.result.draft_reason, null)
  assert.equal(actual.result.unreported_usage.length, 1)
  assert.equal(actual.result.unreported_usage[0].call_id, draftCall)
  // Batched mode cuts inner callbacks from 5 HTTP roundtrips down to 1!
  assert.deepEqual(actions, ['simulation_tools'])
})

test('compose reuses fallback model when primary model fails during tool selection and grounding blocks hallucinations', async () => {
  const value = env()
  const ctx = context()
  ctx.settings.fallback_model = '@cf/openai/gpt-oss-20b'
  ctx.message = 'que promociones tienen?'
  ctx.intents = ['promociones']
  const modelsUsed: string[] = []
  value.AI.run = async (model) => {
    modelsUsed.push(model)
    if (modelsUsed.length === 1) throw new Error('Primary model timeout')
    if (modelsUsed.length === 2) return { tool_calls: [{ name: 'consultar_promociones', arguments: {} }] }
    // Hallucinated 50% discount when grounding has 0%
    return { response: 'Tenemos 50% de descuento en toda la farmacia.' }
  }
  api(data => {
    if (data.action === 'reserve') return { allowed: true }
    if (data.action === 'simulation_tools') {
      return {
        can_write: true,
        draft_call: crypto.randomUUID(),
        tool_results: { promociones: { total_vigentes: 0, lista: [] } },
        grounding: {
          prices: [], price_allowed: false, percentages: [], hours: [], exact_times: [],
          checked_open: false, any_open: false, has_unverified_hours: false,
          checked_stock: false, any_stock: false, urls: [], phones: []
        }
      }
    }
    return { ok: true }
  })
  const body = JSON.stringify({ ...ctx, simulation_id: crypto.randomUUID() })
  const headers = await signedHeaders(secret, 'POST', '/preview', body)
  const response = await worker.fetch(new Request('https://worker.example/preview', { method: 'POST', body, headers }), value)
  const actual: any = await response.json()
  assert.equal(modelsUsed[1], '@cf/openai/gpt-oss-20b')
  assert.equal(modelsUsed[2], '@cf/openai/gpt-oss-20b')
  assert.equal(actual.result.used_ai, true)
  assert.equal(actual.result.draft, null)
  assert.equal(actual.result.draft_reason, 'invented_discount')
})

test('batched mode rescues operational local intents after formatting failure and rejects generic branch replies without branch names', async () => {
  const value = env()
  let calls = 0
  value.AI.run = async (_model, input) => {
    calls++
    const body = input as { tools?: unknown[] }
    if (calls <= 2) {
      return { response: 'Entendido, reviso eso.' }
    }
    assert.equal(body.tools, undefined)
    return { response: 'En este momento *CASA MATRIZ - VELASCO* está *abierta* las 24 horas en *Velazco Galvarro Nº 2246*.' }
  }
  const initialCall = crypto.randomUUID()
  const draftCall = crypto.randomUUID()
  api(data => {
    if (data.action === 'reserve') return { allowed: true }
    if (data.action === 'simulation_tools') {
      assert.deepEqual(data.topics, ['abierta'])
      return {
        can_write: true,
        draft_call: draftCall,
        tool_results: {
          consulta_sucursales: { sucursales: [{ nombre: 'CASA MATRIZ - VELASCO', abierta_en_consulta: true }] }
        },
        grounding: {
          checked_open: true, any_open: true, branch_tokens: ['casa matriz', 'velasco'],
          hours: [0, 12, 24], exact_times: [], prices: [], price_allowed: false, percentages: [],
          queried_promotions: false
        }
      }
    }
    return { ok: true }
  })
  const body = JSON.stringify({
    ...context(),
    message: 'ahora esta abierto?',
    intents: ['abierta'],
    simulation_id: crypto.randomUUID(),
    initial_call: initialCall
  })
  const headers = await signedHeaders(secret, 'POST', '/preview', body)
  const response = await worker.fetch(new Request('https://worker.example/preview', { method: 'POST', body, headers }), value)
  const actual: any = await response.json()
  assert.equal(actual.result.used_ai, true)
  assert.equal(calls, 3)
  assert.ok(actual.result.draft.includes('CASA MATRIZ - VELASCO'))
  assert.equal(actual.result.draft_reason, null)

  // Verify validation directly rejects generic open reply missing branch names
  const { validateDraftOutput } = await import('../src/validation')
  const rejected = validateDraftOutput(
    { response: '¡Hola! Sí, estamos abierto ahora. ¿En qué puedo ayudarte hoy?' },
    { checked_open: true, any_open: true, requires_branch_mention: true, branch_tokens: ['casa matriz', 'velasco'], hours: [0, 12, 24] }
  )
  assert.equal(rejected.text, null)
  assert.equal(rejected.reason, 'missing_branch_detail')
})

test('related branch intents and multiple tool calls retain the original verified topics', () => {
  assert.deepEqual(topicsFrom(tool(['sucursales', 'abierta']), ['horario']), ['horario'])
  assert.equal(topicsFrom(tool(['precio']), ['horario']), null)
  const output = { tool_calls: [...tool(['sucursales']).tool_calls, ...tool(['precio']).tool_calls] }
  assert.deepEqual(topicsFrom(output, ['horario', 'precio']), ['horario', 'precio'])
  assert.equal(topicsFrom({ tool_calls: [...output.tool_calls, { name: 'ejecutar_sql', arguments: {} }] }, ['horario']), null)
})

test('a draft that adds an invented price never reaches Laravel as publishable prose', async () => {
  const value = env()
  const output = [tool(['horario']), { response: 'Con gusto.\n[horario]\nCuesta Bs 99.' }]
  value.AI.run = async () => output.shift()
  api(body => {
    if (body.action === 'claim') return context()
    if (body.action === 'reserve') return { allowed: true }
    if (body.action === 'tools') return { verified_facts: { horario: 'Central abre de 08:00 a 20:00.' }, phrases: ['Con gusto.'] }
    if (body.action === 'finish') assert.equal(body.draft, null)
    return { ok: true }
  })
  await processEvent(value, event(), false)
})

test('validateDraftOutput rejects evasive price replies lacking a Bs amount when requires_price_bs is true', async () => {
  const { validateDraftOutput } = await import('../src/validation')
  const grounding = {
    requires_product_mention: true,
    product_tokens: ['antigripal', 'noche'],
    requires_price_bs: true,
    prices: [14.3],
    price_allowed: true,
    prices_list: [],
    percentages: [],
    hours: []
  }
  const evasive = validateDraftOutput(
    { response: 'Te agradeceríamos que confirmaras si estás interesado en comprar antigripal LCH para día y noche. Te proporcionaremos el precio exacto.' },
    grounding
  )
  assert.equal(evasive.text, null)
  assert.equal(evasive.reason, 'missing_price_or_currency')

  const valid = validateDraftOutput(
    { response: 'El *ANTIGRIPAL LCH DIA Y NOCHE TRAT. X COMP.* en *SANTIDAD DIVINA II (PARQUE DE LA UNION)* cuesta *Bs 14,30*.' },
    grounding
  )
  assert.equal(valid.reason, null)
  assert.ok(valid.text?.includes('14,30'))

  const badScope = validateDraftOutput(
    { response: 'Todas nuestras sucursales de Farmacias Santidad Divina están abiertas hasta las 24 horas.' },
    { checked_open: true, any_open: true, all_branches_24h: false, hours: [0, 12, 22, 23, 24], prices: [], price_allowed: false, percentages: [] }
  )
  assert.equal(badScope.text, null)
  assert.equal(badScope.reason, 'contradicts_schedule_scope')

  const mixedBranch = validateDraftOutput(
    { response: 'FARMACIA MABEL - VELASCO: Nuestro horario de hoy es 08:00 a 23:00.' },
    { branch_tokens: ['mabel'], requires_branch_mention: true, forbidden_branch_tokens: ['velasco'], hours: [8, 23], prices: [], price_allowed: false, percentages: [] }
  )
  assert.equal(mixedBranch.text, null)
  assert.equal(mixedBranch.reason, 'off_topic_reply')

  const inventedBranches = validateDraftOutput(
    { response: 'ANTIGRIPAL LCH lo tenemos disponible en FARMACIA SANTIDAD DIVINA - CORDERO y MOLINA.' },
    { product_tokens: ['antigripal'], requires_product_mention: true, forbid_branch_names: true, prices: [], price_allowed: false, percentages: [], hours: [] }
  )
  assert.equal(inventedBranches.text, null)
  assert.equal(inventedBranches.reason, 'off_topic_reply')

  // Normalizes **double asterisks**, [Label](https://...) links, and permits "a las 7 sucursales"
  const normalizedDraft = validateDraftOutput(
    { response: 'En **CASA MATRIZ - VELASCO** atendemos de **00:00 a 24:00** y puedes acudir a las 7 sucursales. Ubicación: [Ver en Google Maps](https://maps.example/central)' },
    {
      branch_tokens: ['casa matriz', 'velasco'],
      requires_branch_mention: true,
      hours: [0, 12, 24],
      urls: ['https://maps.example/central'],
      prices: [],
      price_allowed: false,
      percentages: []
    }
  )
  assert.equal(normalizedDraft.reason, null)
  assert.ok(normalizedDraft.text?.includes('*CASA MATRIZ - VELASCO*'))
  assert.ok(normalizedDraft.text?.includes('*00:00 a 24:00*'))
  assert.ok(!normalizedDraft.text?.includes('**'))
  assert.ok(normalizedDraft.text?.includes('https://maps.example/central'))
  assert.ok(!normalizedDraft.text?.includes('[Ver en Google Maps]'))

  // Rejects claiming "en este momento (jueves 2:00 a. m.)" when customer queried a specific future/hypothetical hour
  const badRightNow = validateDraftOutput(
    { response: 'Sí, en este momento (jueves 2:00 a. m.) nuestras sucursales están atendiendo: *CASA MATRIZ - VELASCO*: 00:00 a 24:00.' },
    {
      checked_open: true,
      queried_specific_moment: true,
      any_open: true,
      branch_tokens: ['casa matriz', 'velasco'],
      requires_branch_mention: true,
      hours: [0, 2, 12, 14, 18, 24],
      prices: [],
      price_allowed: false,
      percentages: []
    }
  )
  assert.equal(badRightNow.text, null)
  assert.equal(badRightNow.reason, 'contradicts_open_status')
})
