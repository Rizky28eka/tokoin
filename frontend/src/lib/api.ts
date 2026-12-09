export class ApiError extends Error {
  status: number

  constructor(status: number, message: string) {
    super(message)
    this.status = status
  }
}

export interface Session {
  token: string
  deviceKey: string
}

let session: Session | null = null

export function setSession(s: Session | null): void {
  session = s
}

export async function apiGet<T>(path: string, fetchImpl: typeof fetch = fetch): Promise<T> {
  if (!session) throw new ApiError(401, 'Belum masuk')
  const res = await fetchImpl(`/api${path}`, {
    headers: { Accept: 'application/json', Authorization: `Bearer ${session.token}`, 'X-Device-Key': session.deviceKey },
  })
  if (!res.ok) throw new ApiError(res.status, `Permintaan gagal (${res.status})`)
  return (await res.json()) as T
}
