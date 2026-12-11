import { apiGet } from './api'
import { db } from './db'
import type { Promo } from './promo'

export interface Settings {
  shop_name: string
  primary_color: string
  rounding: 0 | 100 | 500
  receipt_width: 58 | 80
  discount_limit_percent: { cashier: number; manager: number }
  return_window_days: number
  receipt_header: string
  receipt_footer: string
  printer_enabled: boolean
  qris_enabled: boolean
  qris_image_url: string | null
  [k: string]: unknown
}

export const DEFAULT_SETTINGS: Settings = {
  shop_name: 'Toko',
  primary_color: '#08060d',
  rounding: 0,
  receipt_width: 58,
  discount_limit_percent: { cashier: 5, manager: 20 },
  return_window_days: 7,
  receipt_header: '',
  receipt_footer: 'Terima kasih',
  printer_enabled: false,
  qris_enabled: false,
  qris_image_url: null,
}

async function cache<T>(key: string, fetcher: () => Promise<T>): Promise<T | null> {
  try {
    const value = await fetcher()
    await db.meta.put({ key, value: JSON.stringify(value) })
    return value
  } catch (e) {
    if ((e as { status?: number }).status === 401) throw e
    const stored = await db.meta.get(key)
    return stored ? (JSON.parse(stored.value) as T) : null
  }
}

/** Promo yang masih berlaku: dari server bila bisa, kalau tidak dari salinan terakhir di perangkat (kosong bila belum pernah ada). */
export async function loadPromos(fetchImpl?: typeof fetch): Promise<Promo[]> {
  const res = await cache('promos', () => apiGet<{ promos: Promo[] }>('/promos', fetchImpl))
  return res?.promos ?? []
}

/** Satuan dan pengaturan toko: diambil dari server bila bisa, kalau tidak dari salinan terakhir di perangkat. */
export async function loadLookups(fetchImpl?: typeof fetch): Promise<{ units: Record<number, string>; settings: Settings }> {
  const units = await cache('units', () => apiGet<{ id: number; name: string }[]>('/units', fetchImpl))
  const settings = await cache('settings', () => apiGet<Settings>('/settings', fetchImpl))
  return {
    units: Object.fromEntries((units ?? []).map((u) => [u.id, u.name])),
    settings: { ...DEFAULT_SETTINGS, ...(settings ?? {}) },
  }
}
