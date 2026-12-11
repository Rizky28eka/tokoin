/**
 * Katalog publik untuk pelanggan. TANPA login: tidak pernah mengirim token atau kunci perangkat (walau perangkat ini sedang masuk
 * sebagai kasir), dan tidak menyimpan apa pun di perangkat. Server hanya memberi kolom yang sengaja dibuka (lihat PublicCatalogueController).
 */

export interface CataloguePack {
  unit: string | null
  factor: number
  price: number
}

export interface CatalogueItem {
  public_id: string
  name: string
  category: string | null
  price: number
  unit: string
  packs: CataloguePack[]
  /** hanya ya/tidak; jumlah stok tidak pernah dikirim */
  available: boolean
  description: string | null
  photo_url: string | null
}

export interface Catalogue {
  shop: {
    name: string
    logo_url: string | null
    primary_color: string | null
    whatsapp_number: string | null
    orders_open?: boolean
    /** jendela ambil harian "HH:MM-HH:MM"; kosong = toko tidak memakai jam ambil */
    pickup_slots?: string[]
    /** zona antar aktif beserta ongkosnya; kosong = tidak ada pengantaran */
    zones?: { id: number; name: string; fee: number }[]
  }
  categories: { id: number; name: string }[]
  items: CatalogueItem[]
  page: number
  per_page: number
  total: number
  last_page: number
}

export interface CatalogueQuery {
  q?: string
  category?: number | null
  page?: number
}

/** Galat yang aman ditampilkan ke pelanggan. */
export class CatalogueError extends Error {
  kind: 'unavailable' | 'rate_limited' | 'network' | 'server'

  constructor(kind: CatalogueError['kind'], message: string) {
    super(message)
    this.kind = kind
  }
}

export function buildQuery(q: CatalogueQuery): string {
  const p = new URLSearchParams()
  const text = (q.q ?? '').trim().slice(0, 50)
  if (text) p.set('q', text)
  if (q.category) p.set('category', String(q.category))
  if (q.page && q.page > 1) p.set('page', String(q.page))
  const s = p.toString()
  return s ? `?${s}` : ''
}

export async function fetchCatalogue(q: CatalogueQuery = {}, fetchImpl: typeof fetch = fetch): Promise<Catalogue> {
  let res: Response
  try {
    // sengaja tanpa header otorisasi atau kunci perangkat
    res = await fetchImpl(`/api/public/catalogue${buildQuery(q)}`, { headers: { Accept: 'application/json' }, credentials: 'omit' })
  } catch {
    throw new CatalogueError('network', 'Tidak ada koneksi internet. Coba lagi nanti.')
  }
  if (res.status === 404) throw new CatalogueError('unavailable', 'Katalog sedang tidak tersedia.')
  if (res.status === 429) throw new CatalogueError('rate_limited', 'Terlalu sering memuat. Tunggu sebentar lalu coba lagi.')
  if (!res.ok) throw new CatalogueError('server', 'Katalog tidak bisa dimuat sekarang. Coba lagi nanti.')
  return (await res.json()) as Catalogue
}

/** Foto hanya dari https; apa pun yang lain tidak pernah dijadikan src. */
export function safeImageUrl(url: string | null): string | null {
  if (!url) return null
  try {
    return new URL(url).protocol === 'https:' ? url : null
  } catch {
    return null
  }
}

/** Warna utama toko hanya dipakai bila berbentuk #rrggbb, supaya data dari server tidak bisa menyisipkan CSS. */
export function safeColor(color: string | null): string | null {
  return color && /^#[0-9a-fA-F]{6}$/.test(color) ? color : null
}
