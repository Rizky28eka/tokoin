import type { ServerShift } from './shifts'
export class ApiError extends Error {
  status: number
  /** kode dari server, mis. `device_revoked` */
  code?: string
  /** pesan dari server (`message` pada badan jawaban) bila ada; `message` tetap pesan umum */
  detail?: string

  constructor(status: number, message: string, detail?: string, code?: string) {
    super(message)
    this.status = status
    this.detail = detail
    this.code = code
  }
}

let onRevoked: (() => void) | null = null

/** Dipanggil sekali setiap server menjawab bahwa perangkat ini DICABUT (bukan sekadar token habis); aplikasi menghapus data lokal. */
export function setRevokedHandler(fn: (() => void) | null): void {
  onRevoked = fn
}

export async function failure(res: Response): Promise<ApiError> {
  const body = (await res.json().catch(() => null)) as { message?: unknown; code?: unknown } | null
  const code = typeof body?.code === 'string' ? body.code : undefined
  if (res.status === 401 && code === 'device_revoked') onRevoked?.()
  return new ApiError(res.status, `Permintaan gagal (${res.status})`, typeof body?.message === 'string' ? body.message : undefined, code)
}

export interface Session {
  token: string
  deviceKey: string
}

let session: Session | null = null

export function setSession(s: Session | null): void {
  session = s
}

export function getSession(): Session | null {
  return session
}

export async function apiGet<T>(path: string, fetchImpl: typeof fetch = fetch): Promise<T> {
  if (!session) throw new ApiError(401, 'Belum masuk')
  const res = await fetchImpl(`/api${path}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${session.token}`, 'X-Device-Key': session.deviceKey },
  })
  if (!res.ok) throw await failure(res)
  return (await res.json()) as T
}

export async function apiPost<T>(path: string, body: unknown, fetchImpl: typeof fetch = fetch): Promise<T> {
  if (!session) throw new ApiError(401, 'Belum masuk')
  const res = await fetchImpl(`/api${path}`, {
    method: 'POST',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      Authorization: `Bearer ${session.token}`,
      'X-Device-Key': session.deviceKey,
    },
    body: JSON.stringify(body),
  })
  if (!res.ok) throw await failure(res)
  return (await res.json()) as T
}

export interface LoginResult {
  token: string
  user: { id: number; name: string; username: string; role: 'owner' | 'manager' | 'cashier' | 'stock_clerk' }
  device: { id: number; code: string }
  /** nomor struk/retur terakhir perangkat ini menurut server */
  last_numbers?: string[]
  /** shift kasir ini yang masih terbuka di server */
  open_shift?: ServerShift | null
}

/** Masuk dengan kunci perangkat + nama pengguna + PIN. Pesan galat dari server dipakai apa adanya. */
export async function login(
  deviceKey: string,
  username: string,
  pin: string,
  fetchImpl: typeof fetch = fetch,
): Promise<LoginResult> {
  const res = await fetchImpl('/api/login', {
    method: 'POST',
    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Device-Key': deviceKey },
    body: JSON.stringify({ username, pin }),
  })
  const body = await res.json().catch(() => ({}))
  if (!res.ok) {
    const first = body?.errors ? (Object.values(body.errors)[0] as string[])[0] : undefined
    throw new ApiError(res.status, first ?? body?.message ?? `Gagal masuk (${res.status})`)
  }
  return body as LoginResult
}
