import { setSession } from './api'
import type { LoginResult } from './api'
import { learnNumbers } from './device-counter'

const KEY = 'tokoin.session'
const DEVICE_KEY = 'tokoin.deviceKey'

export interface StoredSession {
  token: string
  user: LoginResult['user']
  device: LoginResult['device']
}

/** Kunci perangkat diingat di perangkat; token sesi dihapus saat keluar. (Enkripsi lokal: tugas 6.4.) */
export function savedDeviceKey(storage: Storage = localStorage): string {
  return storage.getItem(DEVICE_KEY) ?? ''
}

export function saveLogin(deviceKey: string, r: LoginResult, storage: Storage = localStorage): StoredSession {
  const s: StoredSession = { token: r.token, user: r.user, device: r.device }
  storage.setItem(DEVICE_KEY, deviceKey)
  storage.setItem(KEY, JSON.stringify(s))
  setSession({ token: s.token, deviceKey })
  learnNumbers(r.last_numbers ?? [], storage)
  return s
}

export function restoreSession(storage: Storage = localStorage): StoredSession | null {
  const raw = storage.getItem(KEY)
  const deviceKey = storage.getItem(DEVICE_KEY)
  if (!raw || !deviceKey) return null
  try {
    const s = JSON.parse(raw) as StoredSession
    setSession({ token: s.token, deviceKey })
    return s
  } catch {
    return null
  }
}

export function clearSession(storage: Storage = localStorage): void {
  storage.removeItem(KEY)
  setSession(null)
}
