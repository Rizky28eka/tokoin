import type { LocalItem } from './db'

/** Tanggal hari ini menurut jam perangkat (zona toko), `YYYY-MM-DD`. */
export function localDate(d: Date = new Date()): string {
  const p = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`
}

export interface ExpiryState {
  /** none: tidak dilacak atau belum punya batch; ok: ada batch layak jual; blocked: semua batch yang tercatat sudah lewat */
  state: 'none' | 'ok' | 'blocked'
  /** tanggal kedaluwarsa terdekat yang masih layak jual */
  nextExpiry: string | null
}

/**
 * Penjualan barang berkedaluwarsa diblokir di perangkat hanya bila SEMUA batch yang tercatat (menurut sinkron terakhir) sudah
 * lewat tanggalnya. Hari kedaluwarsa sendiri masih boleh dijual. Barang tanpa batch tercatat (stok awal, belum diterima lewat
 * faktur) tidak diblokir. Ini perkiraan dari data sinkron terakhir; server tetap menandai penjualan dari stok kedaluwarsa.
 */
export function expiryState(item: Pick<LocalItem, 'tracksExpiry' | 'batches'>, today: string = localDate()): ExpiryState {
  const batches = item.batches ?? []
  if (!item.tracksExpiry || batches.length === 0) return { state: 'none', nextExpiry: null }
  const valid = batches.filter((b) => b.expiryDate >= today).map((b) => b.expiryDate).sort()
  return valid.length ? { state: 'ok', nextExpiry: valid[0] } : { state: 'blocked', nextExpiry: null }
}
