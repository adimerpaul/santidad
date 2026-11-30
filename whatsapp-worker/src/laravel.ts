import type { Env } from './types'
import { signedHeaders } from './security'

export class ApiError extends Error {
  constructor(public status: number) { super('Santidad request failed') }
}

export async function laravel<T>(env: Env, data: Record<string, unknown>, deadline = Date.now() + 8000): Promise<T> {
  const url = new URL(env.SANTIDAD_API_URL)
  if (url.protocol !== 'https:' || url.username || url.password || url.search || url.hash) throw new Error('Invalid API URL')
  const body = JSON.stringify(data)
  const remaining = deadline - Date.now()
  if (remaining <= 0) throw new Error('Deadline exceeded')
  const response = await fetch(url, {
    method: 'POST',
    headers: await signedHeaders(env.SANTIDAD_SHARED_SECRET, 'POST', url.pathname, body),
    body,
    redirect: 'manual',
    signal: AbortSignal.timeout(Math.min(['finish', 'fallback'].includes(String(data.action)) ? 35000 : 8000, remaining))
  })
  if (!response.ok) throw new ApiError(response.status)
  return await response.json() as T
}
