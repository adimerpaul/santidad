import type { Grounding } from './types'

export function extractMessageText(output: unknown): string | null {
  const result = output as { response?: unknown; choices?: { message?: { content?: unknown } }[] }
  const content = result?.choices?.[0]?.message?.content ?? result?.response
  if (typeof content !== 'string') return null
  let trimmed = content.trim()
  if (trimmed.length >= 4 && trimmed.startsWith('"') && trimmed.endsWith('"')) {
    trimmed = trimmed.slice(1, -1).trim()
  }
  // Convert Markdown [Label](https://...) links to bare URLs for clean WhatsApp previews
  trimmed = trimmed.replace(/\[([^\]\n]{1,80})\]\((https?:\/\/[^\s)]+)\)/gi, '$2')
  // Convert Markdown **bold** / ***bold*** to WhatsApp single-asterisk *bold*
  trimmed = trimmed.replace(/\*{2,3}([^*\n]+?)\*{2,3}/g, '*$1*')
  // Convert Markdown headings (### Title) to WhatsApp *Title*
  trimmed = trimmed.replace(/^[ \t]*#{1,4}[ \t]+(.+?)[ \t]*$/gm, '*$1*').trim()
  return trimmed || null
}

function normalizeAscii(value: string): string {
  return value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
}

function addHourEquivalents(h: number, hours: Set<number>): void {
  hours.add(h)
  if (h === 0 || h === 24) {
    hours.add(0); hours.add(12); hours.add(24)
  } else if (h > 12 && h < 24) {
    hours.add(h - 12)
  } else if (h >= 1 && h < 12) {
    hours.add(h + 12)
  }
}

export function deriveGroundingFromFacts(facts?: Record<string, string>): Grounding {
  const prices: number[] = []
  const percentages: number[] = []
  const hours = new Set<number>()
  const exactTimes = new Set<string>()
  const urls: string[] = []
  const text = facts ? Object.values(facts).join('\n') : ''

  for (const match of text.matchAll(/https?:\/\/[^\s)]+/gi)) {
    urls.push(match[0].replace(/[.,;]+$/, ''))
  }
  for (const match of text.matchAll(/(?:\bbs\.?\s*(\d{1,5}(?:[.,]\d{1,2})?)|(\d{1,5}(?:[.,]\d{1,2})?)\s*(?:bs\.?\b|bolivianos?\b))/gi)) {
    const raw = match[1] || match[2]
    prices.push(Math.round(Number(raw.replace(',', '.')) * 100) / 100)
  }
  for (const match of text.matchAll(/(\d{1,3}(?:[.,]\d{1,2})?)\s*%/g)) {
    percentages.push(Math.round(Number(match[1].replace(',', '.')) * 100) / 100)
  }
  for (const match of text.matchAll(/\b([01]?\d|2[0-4]):([0-5]\d)\b/g)) {
    const h = Number(match[1])
    const m = match[2]
    addHourEquivalents(h, hours)
    exactTimes.add(`${String(h).padStart(2, '0')}:${m}`)
    exactTimes.add(`${String(h % 12 === 0 ? 12 : h % 12).padStart(2, '0')}:${m}`)
  }

  return {
    prices,
    price_allowed: prices.length > 0,
    percentages,
    hours: [...hours],
    exact_times: [...exactTimes],
    urls
  }
}

function validateLegacyBrackets(text: string, facts: Record<string, string>, phrases: string[]): string | null {
  if (text.length > 1000) return null
  const lines = text.trim().split(/\r?\n/).map(line => line.trim()).filter(Boolean)
  const references = Object.keys(facts).map(key => '[' + key + ']')
  const used = lines.filter(line => references.includes(line))
  const prose = lines.filter(line => !references.includes(line))
  if (used.length !== references.length || new Set(used).size !== references.length
    || prose.length > 3 || new Set(prose).size !== prose.length
    || !prose.every(line => phrases.includes(line))) return null
  return lines.join('\n')
}

export function validateDraftOutput(
  output: unknown,
  grounding?: Grounding,
  legacyFacts?: Record<string, string>,
  legacyPhrases?: string[]
): { text: string | null; reason: string | null } {
  const draft = extractMessageText(output)
  if (!draft) return { text: null, reason: 'draft_unavailable' }
  if (draft.length > 1800) return { text: null, reason: 'malformed_draft' }

  // Support legacy [reference] drafts if present
  if (/^\[[a-z_]{1,24}\]$/m.test(draft)) {
    if (legacyFacts && legacyPhrases?.length) {
      const legacy = validateLegacyBrackets(draft, legacyFacts, legacyPhrases)
      if (legacy) return { text: legacy, reason: null }
    }
    // Check if it failed because of an invented price/number vs bracket format
    const effective = grounding ?? deriveGroundingFromFacts(legacyFacts)
    const stripped = draft.replace(/^\[[a-z_]{1,24}\]$/gm, '').trim()
    if (stripped) {
      const check = validateProseRules(stripped, effective)
      if (!check.ok && check.reason && check.reason !== 'malformed_draft') {
        return { text: null, reason: check.reason }
      }
    }
    return { text: null, reason: 'invalid_draft' }
  }

  const effective = grounding ?? deriveGroundingFromFacts(legacyFacts)
  const check = validateProseRules(draft, effective)
  return check.ok ? { text: draft, reason: null } : { text: null, reason: check.reason }
}

function validateProseRules(draft: string, grounding: Grounding): { ok: boolean; reason: string | null } {
  if (/^\s*[\[{]|```|<\/?[a-z_]+>|\[(?:clave|detalle|dato_privado|correo|enlace|[a-z_]{2,24})\]/i.test(draft)) {
    return { ok: false, reason: 'malformed_draft' }
  }

  const ascii = normalizeAscii(draft)

  // 0. Off-topic hallucinations (claiming no promotions or open status when those tools were not queried)
  if (/\b(asistente virtual|soy un bot|soy una ia)\b/.test(ascii)) {
    return { ok: false, reason: 'banned_bot_phrase' }
  }
  if ((grounding.requires_product_mention ?? false) && grounding.product_tokens && grounding.product_tokens.length > 0) {
    if (!grounding.product_tokens.some(t => ascii.includes(t))) {
      return { ok: false, reason: 'missing_product_detail' }
    }
  }
  if (grounding.requires_price_bs ?? false) {
    const hasBsPrice = [...draft.matchAll(/(?:\bbs\.?\s*(\d{1,5}(?:[.,]\d{1,2})?)|(\d{1,5}(?:[.,]\d{1,2})?)\s*(?:bs\.?\b|bolivianos?\b))/gi)].length > 0
    if (((!grounding.prices || grounding.prices.length === 0) && !/\b(bs\.?|bolivianos?)\b/i.test(ascii))
      || (grounding.prices && grounding.prices.length > 0 && !hasBsPrice)
      || /\b(confirm(?:a|ar|aras|arias|es)\s+si\s+est[ao]s\s+interesad|te\s+proporcionaremos\s+el\s+precio)\b/.test(ascii)) {
      return { ok: false, reason: 'missing_price_or_currency' }
    }
  }
  if (grounding.stock_branch_tokens && grounding.stock_branch_tokens.length >= 2) {
    const matchedBranches = grounding.stock_branch_tokens.filter(t => ascii.includes(t)).length
    if (matchedBranches < Math.min(2, grounding.stock_branch_tokens.length)) {
      return { ok: false, reason: 'missing_branch_detail' }
    }
  }
  if (grounding.queried_promotions === false && /\b(no\s+(?:tenemos|hay|contamos\s+con)\s+promociones|sin\s+promociones\s+(?:generales|registradas|vigentes))\b/.test(ascii)) {
    return { ok: false, reason: 'off_topic_reply' }
  }
  if (grounding.checked_open === false && /\b(estamos\s+abiert[ao]s?(?:\s+ahora)?|si\s+atendemos\s+ahora)\b/.test(ascii)) {
    return { ok: false, reason: 'off_topic_reply' }
  }
  if ((grounding.requires_branch_mention ?? false) && grounding.branch_tokens && grounding.branch_tokens.length > 0) {
    const mentionsBranch = grounding.branch_tokens.some(t => ascii.includes(t))
    if (!mentionsBranch) {
      return { ok: false, reason: 'missing_branch_detail' }
    }
  }
  for (const ft of grounding.forbidden_branch_tokens ?? []) {
    if (ft && new RegExp(`\\b${ft.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}\\b`).test(ascii)) {
      return { ok: false, reason: 'off_topic_reply' }
    }
  }
  if ((grounding.forbid_branch_names ?? false)
    && /\b(?:farmacias?\s+(?!santidad\s+divina\b)[a-z]+|santidad\s+divina\s*(?:-|i|ii|iii|iv\b))/i.test(ascii)) {
    return { ok: false, reason: 'off_topic_reply' }
  }
  if ((grounding.must_mention_hours ?? false) && !/\b(\d{1,2}:\d{2}|24\s*(?:horas?|hrs?|h))\b/i.test(ascii)) {
    return { ok: false, reason: 'missing_schedule_hours' }
  }
  if ((grounding.queried_specific_moment ?? false)
    && /\ben\s+este\s+momento\s*(?:\(|[^.\n]{0,45}\b(?:estamos|estan|nuestras?\s+sucursales?|atiend))/i.test(ascii)) {
    return { ok: false, reason: 'contradicts_open_status' }
  }
  if (grounding.checked_open && grounding.all_branches_24h === false
    && (/\b(todas?\s+(?:las?\s+|nuestras?\s+)?(?:farmacias?|sucursales?|establecimientos?)\s+(?:estan\s+|atienden\s+)?(?:abiert[ao]s?\s+)?(?:las?\s+|hasta\s+las?\s+)24\s*(?:horas?|hrs?|h)|todas\s+son\s+24\s*horas)\b/.test(ascii)
      || /\btodas?\b[^.\n]{0,60}\b(?:abiert[ao]s?|atienden|funcionan|son)\b[^.\n]{0,30}\b(?:las?\s+|hasta\s+las?\s+)24\s*(?:horas?|hrs?|h)\b/.test(ascii))) {
    return { ok: false, reason: 'contradicts_schedule_scope' }
  }

  // 1. Clinical / dosage prohibition
  if (/\b(toma(?:r)?\s+cada\s+\d+|dosis\s+recomendad|te\s+recomiendo\s+tomar|sirve\s+para|alivi(?:a|an|ar)\b|indicad[oa]\s+para|para\s+(?:la\s+|el\s+|los\s+)?(?:gripe|resfri\w*|fiebre|tos|dolor\w*|congestion|sintomas?)|antibiotic[oa]s?|psicotropic[oa]s?|estupefacientes?|automedic\w*)\b/.test(ascii)) {
    return { ok: false, reason: 'unauthorized_medical_claim' }
  }

  // 2. Unauthorized reservation or order confirmation
  if (/\b(queda\s+reservad[oa]|te\s+lo\s+reserv(?:o|amos)|tu\s+pedido\s+(?:ya\s+)?(?:esta|quedo)\s+confirmad[oa]|compra\s+confirmada|ya\s+va\s+en\s+camino)\b/.test(ascii)) {
    return { ok: false, reason: 'unauthorized_commitment' }
  }

  // 3. URLs and phones
  const allowedUrls = grounding.urls ?? []
  for (const match of draft.matchAll(/https?:\/\/[^\s)\]>]+/gi)) {
    const clean = match[0].replace(/[.,;]+$/, '')
    if (!allowedUrls.includes(clean)) {
      return { ok: false, reason: 'unauthorized_contact_or_url' }
    }
  }
  const allowedPhones = (grounding.phones ?? []).map(p => String(p).replace(/\D/g, ''))
  const withoutUrls = draft.replace(/https?:\/\/\S+/gi, '')
  for (const match of withoutUrls.matchAll(/(?<!\d)(?!\d{4}-\d{1,2}-\d{1,2}\b)(?:\+?\d[\d\s-]{5,14}\d)(?!\d)/g)) {
    const digits = match[0].replace(/\D/g, '')
    if (digits.length >= 7 && !allowedPhones.includes(digits)) {
      return { ok: false, reason: 'unauthorized_contact_or_url' }
    }
  }

  // 4. Prices (Bs / bolivianos)
  const allowedPrices = grounding.prices ?? []
  const priceAllowed = grounding.price_allowed ?? allowedPrices.length > 0
  const priceMatches = [...draft.matchAll(/(?:\bbs\.?\s*(\d{1,5}(?:[.,]\d{1,2})?)|(\d{1,5}(?:[.,]\d{1,2})?)\s*(?:bs\.?\b|bolivianos?\b))/gi)]
  if (priceMatches.length > 0) {
    if (!priceAllowed || allowedPrices.length === 0) {
      return { ok: false, reason: 'invented_price_or_number' }
    }
    for (const m of priceMatches) {
      const val = Math.round(Number((m[1] || m[2]).replace(',', '.')) * 100) / 100
      if (!allowedPrices.some(p => Math.abs(p - val) < 0.02)) {
        return { ok: false, reason: 'invented_price_or_number' }
      }
    }
  }

  // 5. Discounts (%)
  const allowedPcts = grounding.percentages ?? []
  for (const m of draft.matchAll(/(\d{1,3}(?:[.,]\d{1,2})?)\s*(?:%|por\s+ciento\b)/gi)) {
    const pct = Math.round(Number(m[1].replace(',', '.')) * 100) / 100
    if (!allowedPcts.some(p => Math.abs(p - pct) < 0.02)) {
      return { ok: false, reason: 'invented_discount' }
    }
  }

  // 6. Schedule / clock hours
  const allowedHours = grounding.hours ?? []
  const exactTimes = grounding.exact_times ?? []
  const foundHours: number[] = []
  for (const m of draft.matchAll(/\b([01]?\d|2[0-4]):([0-5]\d)\b/g)) {
    const h = Number(m[1])
    const min = m[2]
    foundHours.push(h)
    if (min !== '00' && exactTimes.length > 0) {
      const hm24 = `${String(h).padStart(2, '0')}:${min}`
      const hm12 = `${String(h % 12 === 0 ? 12 : h % 12).padStart(2, '0')}:${min}`
      const hmPm = `${String((h % 12) + 12).padStart(2, '0')}:${min}`
      if (!exactTimes.includes(hm24) && !exactTimes.includes(hm12) && !exactTimes.includes(hmPm)) {
        return { ok: false, reason: 'invented_schedule_time' }
      }
    }
  }
  for (const m of draft.matchAll(/(?:(?<!:)\b(\d{1,2})|\b(\d{1,2}):[0-5]\d)\s*(?:a\.?\s*m\.?|p\.?\s*m\.?)\b/gi)) {
    foundHours.push(Number(m[1] || m[2]))
  }
  for (const m of draft.matchAll(/\b(?:a\s+las|desde\s+las|hasta\s+las)\s+(\d{1,2})(?!\s*(?:[:\d]|sucursales\b|farmacias\b|agencias\b|opciones\b|presentaciones\b|unidades\b|cajas\b))/gi)) {
    foundHours.push(Number(m[1]))
  }
  if (foundHours.length > 0) {
    if (allowedHours.length === 0 || !foundHours.every(h => allowedHours.includes(h))) {
      return { ok: false, reason: 'invented_schedule_time' }
    }
  }

  // 7. Open / Closed contradiction check
  if (grounding.checked_open && !grounding.any_open) {
    for (const m of ascii.matchAll(/\b(esta(?:mos|n)?\s+(?:abiert[ao]s?|atendiendo)|se\s+encuentran?\s+abiert[ao]s?|si\s+atiend(?:e|en)\s+(?:ahora|ahorita|a\s+esa\s+hora))\b/g)) {
      const idx = m.index ?? 0
      const prefix = ascii.slice(Math.max(0, idx - 80), idx)
      if (!/\b(no|ni|tampoco|sin|(?:saber|confirmar\w*|asegurar\w*|decir\w*|indicar\w*|verificar\w*|garantizar\w*|pregunt\w*|certeza\s+de)\s+si)\b/.test(prefix)) {
        return { ok: false, reason: 'contradicts_open_status' }
      }
    }
  }

  // 8. Stock contradiction check
  if (grounding.checked_stock && !grounding.any_stock) {
    for (const m of ascii.matchAll(/\b(si\s+tenemos|tenemos\s+(?:en\s+)?stock|tenemos\s+disponible|contamos\s+con\s+(?:stock|disponibilidad|unidades)|hay\s+(?:en\s+)?stock)\b/g)) {
      const idx = m.index ?? 0
      const prefix = ascii.slice(Math.max(0, idx - 80), idx)
      if (!/\b(no|ni|tampoco|sin|(?:saber|confirmar\w*|asegurar\w*|decir\w*|indicar\w*|verificar\w*)\s+si)\b/.test(prefix)) {
        return { ok: false, reason: 'contradicts_stock_status' }
      }
    }
  }

  return { ok: true, reason: null }
}
