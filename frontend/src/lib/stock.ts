import { db, type LocalItem } from './db'

/**
 * Stok yang ditampilkan di perangkat = stok menurut server pada sinkron terakhir + pengaruh operasi lokal yang BELUM
 * dikonfirmasi server (antrean `queued`/`sent`). Yang sudah `acknowledged` sudah ada di angka server; yang `rejected` tidak
 * pernah mengubah stok. Penjualan mengurangi, void mengembalikan, retur menambah (barang rusak tidak menambah).
 * Server tetap sumber kebenaran: angka di sini hanya agar kasir offline tidak melihat stok yang sudah tidak benar.
 */
export async function pendingStockDelta(): Promise<Map<number, number>> {
  const delta = new Map<number, number>()
  const add = (itemId: number, n: number) => delta.set(itemId, (delta.get(itemId) ?? 0) + n)

  const pending = await db.outbox.where('status').anyOf('queued', 'sent').toArray()
  for (const row of pending) {
    if (row.type === 'sale') {
      for (const l of row.payload.lines) add(l.itemId, -l.baseQty)
    } else if (row.type === 'return') {
      for (const l of row.payload.lines) if (l.condition === 'resellable') add(l.itemId, l.baseQty)
    } else if (row.type === 'sale_void') {
      const sale = await db.sales.get(row.payload.saleId)
      for (const l of sale?.lines ?? []) add(l.itemId, l.baseQty)
    }
  }
  return delta
}

export function displayStock(item: Pick<LocalItem, 'id' | 'stockQty'>, delta: Map<number, number>): number {
  return item.stockQty + (delta.get(item.id) ?? 0)
}

/** Ambang "menipis" bila barang tidak punya stok minimum sendiri. */
export const DEFAULT_LOW_STOCK = 5

/**
 * Label pendek untuk kartu barang. Stok minus/habis tidak menghalangi penjualan (barangnya mungkin ada di rak).
 * "Menipis" bila stok <= stok minimum barang (atau ambang bawaan bila minimum belum diatur).
 */
export function stockLabel(qty: number, minStock = 0): { text: string; level: 'ok' | 'low' | 'out' | 'minus' } {
  if (qty < 0) return { text: `Minus ${Math.abs(qty)}`, level: 'minus' }
  if (qty === 0) return { text: 'Habis', level: 'out' }
  if (qty <= (minStock > 0 ? minStock : DEFAULT_LOW_STOCK)) return { text: `Stok ${qty}`, level: 'low' }
  return { text: `Stok ${qty}`, level: 'ok' }
}
