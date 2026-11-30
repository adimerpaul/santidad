import { UUID } from './config'

const encoder = new TextEncoder()
const hex = (buffer: ArrayBuffer) => Array.from(new Uint8Array(buffer), b => b.toString(16).padStart(2, '0')).join('')

async function canonical(method: string, path: string, body: string, time: string, nonce: string): Promise<string> {
  return [method.toUpperCase(), path, time, nonce, hex(await crypto.subtle.digest('SHA-256', encoder.encode(body)))].join('\n')
}

async function key(secret: string): Promise<CryptoKey> {
  return crypto.subtle.importKey('raw', encoder.encode(secret), { name: 'HMAC', hash: 'SHA-256' }, false, ['sign', 'verify'])
}

export async function signedHeaders(secret: string, method: string, path: string, body: string): Promise<Record<string, string>> {
  const time = Math.floor(Date.now() / 1000).toString()
  const nonce = crypto.randomUUID()
  const signature = await crypto.subtle.sign('HMAC', await key(secret), encoder.encode(await canonical(method, path, body, time, nonce)))
  return { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Santidad-Time': time, 'X-Santidad-Nonce': nonce, 'X-Santidad-Signature': hex(signature) }
}

export async function verify(request: Request, body: string, secret: string): Promise<boolean> {
  if (typeof secret !== 'string' || secret.length < 64 || encoder.encode(body).length > 16384 || new URL(request.url).protocol !== 'https:') return false
  const time = request.headers.get('X-Santidad-Time') || ''
  const nonce = request.headers.get('X-Santidad-Nonce') || ''
  const signature = request.headers.get('X-Santidad-Signature') || ''
  if (!/^\d+$/.test(time) || Math.abs(Date.now() / 1000 - Number(time)) > 120 || !UUID.test(nonce) || !/^[a-f0-9]{64}$/.test(signature)) return false
  const bytes = Uint8Array.from(signature.match(/../g)!, pair => parseInt(pair, 16))
  return crypto.subtle.verify('HMAC', await key(secret), bytes, encoder.encode(await canonical(request.method, new URL(request.url).pathname, body, time, nonce)))
}
