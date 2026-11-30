export interface Event {
  version: 1
  event_id: string
  type: 'message'
  created_at: string
}

export interface Env {
  AI: { run(model: string, body: unknown): Promise<unknown> }
  MESSAGES: { send(event: Event): Promise<void> }
  SANTIDAD_API_URL: string
  SANTIDAD_SHARED_SECRET: string
  AI_ENABLED: string
  AI_PRIMARY_MODEL: string
  AI_FALLBACK_MODEL: string
  AI_MAX_INPUT_BYTES: string
  AI_MAX_OUTPUT_TOKENS: string
  AI_TOTAL_TIMEOUT_MS: string
}

export interface Settings {
  enabled: boolean
  contingency: boolean
  model: string
  fallback_model: string
  limit: number
}

export interface ConversationTurn {
  role: 'user' | 'assistant'
  content: string
}

export interface Context {
  skip: boolean
  local: boolean
  local_reason?: string | null
  message?: string
  signals: string[]
  query?: string
  intents: string[]
  branches?: string[]
  fecha_actual?: string
  history?: ConversationTurn[]
  memory?: Record<string, unknown>
  context: { topics: string[]; has_product: boolean; has_branch: boolean; pending?: string | null }
  settings: Settings
  initial_call?: string | null
  budget_denied?: boolean
}

export interface ToolCall {
  name: string
  arguments: Record<string, unknown>
}

export interface Grounding {
  prices?: number[]
  price_allowed?: boolean
  percentages?: number[]
  hours?: number[]
  exact_times?: string[]
  checked_open?: boolean
  queried_specific_moment?: boolean
  any_open?: boolean
  has_unverified_hours?: boolean
  checked_stock?: boolean
  any_stock?: boolean
  queried_promotions?: boolean
  branch_tokens?: string[]
  forbidden_branch_tokens?: string[]
  forbid_branch_names?: boolean
  requires_branch_mention?: boolean
  product_tokens?: string[]
  requires_product_mention?: boolean
  requires_price_bs?: boolean
  stock_branch_tokens?: string[]
  all_branches_24h?: boolean
  must_mention_hours?: boolean
  urls?: string[]
  phones?: string[]
}

export type Usage = Partial<Record<'prompt_tokens' | 'completion_tokens' | 'neurons' | 'latency_ms' | 'errors' | 'invalid', number>>

export interface DeferredUsage {
  call_id: string
  usage: Usage
}
