import 'fake-indexeddb/auto'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { db, type LocalItem } from '../lib/db'
import { renderReceipt } from '../lib/receipt'
import { toServerPayload } from '../lib/sync-push'
import { useCartsStore } from './carts'

const mie: LocalItem = {
  id: 1, code: 'M', name: 'Mie', nameLower: 'mie', categoryId: null, baseUnitId: 1, price: 4000, conversions: [{ unitId: 3, factor: 40, price: 150000 }],
  priceTiers: [], isFavorite: false, isActive: true, stockQty: 100, barcodes: [], barcodeIndex: [],
}
const order = (over: Record<string, unknown> = {}) => ({
  id: 7, code: 'PSN-1', delivery_fee: 5000, lines: [{ item_id: 1, name: 'Mie', qty: 2, base_qty: 2, unit_price: 3500 }], ...over,
})

async function fresh() {
  localStorage.clear() // catatan nomor urut tingkat perangkat
  for (const t of [db.items, db.carts, db.shifts, db.sales, db.outbox, db.meta]) await t.clear()
  await db.items.put(mie)
  await db.shifts.put({ id: 'sh', userId: 7, deviceCode: 'K1', openedAt: '2026-12-09T00:00:00.000Z', openingFloat: 0, closedAt: null, countedCash: null, status: 'open' })
  setActivePinia(createPinia())
  const s = useCartsStore()
  await s.init()
  return s
}

describe('pesanan menjadi penjualan', () => {
  let cart: Awaited<ReturnType<typeof fresh>>
  beforeEach(async () => (cart = await fresh()))

  it('memakai harga yang dijanjikan (bukan harga sekarang), menambah ongkos, tanpa pembulatan dan promo baru', async () => {
    cart.rounding = 500
    cart.promos = [{ id: 1, name: 'P', type: 'time_price', itemId: 1, unitId: null, stackable: false, startsOn: null, endsOn: null, days: [], timeFrom: null, timeTo: null,
      buyQty: null, freeQty: null, bundleQty: null, bundlePrice: null, price: 100, minAmount: null, discountType: null, discountValue: null, maxDiscount: null }]
    expect(await cart.loadOrder(order())).toBeNull()
    expect(cart.result.lines[0].unitPrice).toBe(3500)
    expect(cart.result.promoDiscount).toBe(0)
    expect(cart.result.total).toBe(12000)
  })

  it('memetakan satuan dari faktor (karton)', async () => {
    await cart.loadOrder(order({ delivery_fee: 0, lines: [{ item_id: 1, name: 'Mie', qty: 1, base_qty: 40, unit_price: 130000 }] }))
    expect(cart.active.lines[0].unitId).toBe(3)
    expect(cart.result.total).toBe(130000)
  })

  it('checkout membawa order_id dan ongkos ke server dan struk', async () => {
    await cart.loadOrder(order())
    const sale = (await cart.checkout({ deviceCode: 'K1', cashierId: 7, cashierName: 'Sari', payments: [{ method: 'cash', amount: 12000, tendered: 12000, change: 0 }] }))!
    expect(toServerPayload(sale)).toMatchObject({ order_id: 7, delivery_fee: 5000, total: 12000 })
    const text = renderReceipt({ sale, cashierName: 'Sari', units: { 1: 'pcs' }, shop: { name: 'Toko', header: '', footer: '', width: 32 }, issueNo: 1 })
    expect(text).toMatch(/Ongkos antar\s+5\.000/)
    // keranjang berikutnya bersih: tidak membawa pesanan atau ongkos
    expect(cart.active.order).toBeUndefined()
    expect(cart.result.deliveryFee).toBe(0)
  })

  it('keranjang yang berisi ditahan dulu, dan pesanan bertahan setelah aplikasi dibuka ulang', async () => {
    await cart.addItem(mie)
    await cart.loadOrder(order())
    expect(cart.held).toHaveLength(1)
    setActivePinia(createPinia())
    const reopened = useCartsStore()
    await reopened.init()
    expect(reopened.active.order).toEqual({ id: 7, code: 'PSN-1', deliveryFee: 5000 })
    expect(reopened.result.total).toBe(12000)
  })

  it('pesanan yang sama tidak dimuat dua kali; barang yang belum tersinkron ditolak tanpa mengubah keranjang', async () => {
    await cart.loadOrder(order())
    expect(await cart.loadOrder(order())).toContain('sudah ada di keranjang')
    await cart.discard()
    expect(await cart.loadOrder(order({ lines: [{ item_id: 99, name: 'Hilang', qty: 1, base_qty: 1, unit_price: 1 }] }))).toContain('Hilang belum ada')
    expect(cart.active.lines).toHaveLength(0)
    expect(cart.active.order).toBeUndefined()
  })
})
