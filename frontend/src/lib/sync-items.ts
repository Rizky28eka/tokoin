import { apiGet } from './api'
import { db, type LocalItem } from './db'

interface ApiItem {
  id: number
  code: string | null
  name: string
  category_id: number | null
  base_unit_id: number
  price: number
  is_favorite: boolean
  is_active: boolean
  stock_qty?: number
  tracks_expiry?: boolean
  min_stock?: number
  batches?: { expiry_date: string; qty: number }[]
  barcodes: { barcode: string; unit_id: number | null }[]
  conversions: { unit_id: number; factor: number; price: number | null }[]
  price_tiers: { unit_id: number | null; customer_group_id: number | null; min_qty: number; price: number }[]
}

interface ItemsResponse {
  server_time: string
  items: ApiItem[]
}

/** Tumpang tindih agar barang yang diubah pada detik yang sama dengan server_time tidak terlewat; upsert idempoten. */
export const CURSOR_OVERLAP_MS = 5000
const CURSOR_KEY = 'items_cursor'

export function toLocal(i: ApiItem): LocalItem {
  return {
    id: i.id,
    code: i.code,
    name: i.name,
    nameLower: i.name.toLowerCase(),
    categoryId: i.category_id,
    baseUnitId: i.base_unit_id,
    price: i.price,
    isFavorite: i.is_favorite,
    isActive: i.is_active,
    stockQty: i.stock_qty ?? 0,
    tracksExpiry: i.tracks_expiry ?? false,
    minStock: i.min_stock ?? 0,
    batches: (i.batches ?? []).map((b) => ({ expiryDate: b.expiry_date, qty: b.qty })),
    barcodes: i.barcodes.map((b) => ({ barcode: b.barcode, unitId: b.unit_id })),
    barcodeIndex: i.barcodes.map((b) => b.barcode),
    conversions: i.conversions.map((c) => ({ unitId: c.unit_id, factor: c.factor, price: c.price })),
    priceTiers: i.price_tiers.map((t) => ({
      unitId: t.unit_id,
      customerGroupId: t.customer_group_id,
      minQty: t.min_qty,
      price: t.price,
    })),
  }
}

/** Unduh barang yang berubah sejak sinkron terakhir. Jaringan gagal = data lokal tetap utuh. */
export async function pullItems(fetchImpl?: typeof fetch): Promise<{ received: number }> {
  const cursor = (await db.meta.get(CURSOR_KEY))?.value
  const query = cursor ? `?updated_since=${encodeURIComponent(cursor)}` : ''
  const res = await apiGet<ItemsResponse>(`/items${query}`, fetchImpl)

  await db.transaction('rw', db.items, db.meta, async () => {
    await db.items.bulkPut(res.items.map(toLocal))
    const next = new Date(new Date(res.server_time).getTime() - CURSOR_OVERLAP_MS).toISOString()
    await db.meta.put({ key: CURSOR_KEY, value: next })
  })

  return { received: res.items.length }
}
