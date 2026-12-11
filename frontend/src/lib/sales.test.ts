import 'fake-indexeddb/auto'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { calculateCart } from './cart'
import { db, type LocalItem } from './db'
import type { PaymentRecord } from './payments'
import { finalizeSale, formatReceiptNo, pendingCount } from './sales'
import type { Promo } from './promo'
import { useCartsStore } from '../stores/carts'

const mie: LocalItem = {
  id: 1, code: 'M', name: 'Mie Goreng', nameLower: 'mie goreng', categoryId: null, baseUnitId: 1, price: 3500,
  conversions: [{ unitId: 3, factor: 40, price: 130000 }], priceTiers: [], isFavorite: false, isActive: true, stockQty: 0,
  barcodes: [], barcodeIndex: [],
}

const exact = (total: number): PaymentRecord[] => [{ method: 'cash', amount: total, tendered: total, change: 0 }]

const DAY = new Date(2026, 11, 9, 10, 0, 0) // 9 Des 2026 (jam lokal)

async function reset(opts: { keepDeviceCounter?: boolean } = {}) {
  if (!opts.keepDeviceCounter) localStorage.clear() // catatan nomor urut tingkat perangkat
  for (const t of [db.items, db.meta, db.carts, db.sales, db.outbox, db.shifts, db.movements]) await t.clear()
  await db.shifts.put({ id: 'shift-5', userId: 5, deviceCode: 'A3', openedAt: '2026-12-09T00:00:00.000Z', openingFloat: 100000, closedAt: null, countedCash: null, status: 'open' })
  await db.items.put(mie)
}

async function seedCart(id: string, qty = 2) {
  await db.carts.put({ id, status: 'active', label: '', customerGroupId: null, lines: [{ itemId: 1, unitId: 1, qty }], updatedAt: 0 })
  const result = calculateCart({ lines: [{ item: mie, unitId: 1, qty }] })
  return { cartId: id, result, payments: exact(result.total), lineNames: { 1: 'Mie Goreng' }, customerGroupId: null, deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', now: DAY }
}

beforeEach(() => reset())

describe('formatReceiptNo', () => {
  it('mengikuti format TKN-{perangkat}-{tanggal}-{urut 4 digit}', () => {
    expect(formatReceiptNo('A3', DAY, 7)).toBe('TKN-A3-20261209-0007')
    expect(formatReceiptNo('K1', new Date(2027, 0, 5), 12345)).toBe('TKN-K1-20270105-12345')
  })
  it('menolak kode perangkat yang tidak valid', () => {
    expect(() => formatReceiptNo('a-3', DAY, 1)).toThrow(RangeError)
    expect(() => formatReceiptNo('', DAY, 1)).toThrow(RangeError)
  })
})

describe('finalizeSale', () => {
  it('menyimpan penjualan, mengantre sinkron, dan menghapus keranjang sekaligus', async () => {
    const sale = await finalizeSale(await seedCart('c1'))

    expect(sale.receiptNo).toBe('TKN-A3-20261209-0001')
    expect(sale.total).toBe(7000)
    expect(sale.lines[0]).toMatchObject({ name: 'Mie Goreng', qty: 2, baseQty: 2, unitPrice: 3500, total: 7000 })
    expect(await db.carts.get('c1')).toBeUndefined()
    const row = await db.outbox.get(sale.id)
    expect(row).toMatchObject({ status: 'queued', attempts: 0, type: 'sale' })
    expect(row?.type === 'sale' && row.payload.receiptNo).toBe(sale.receiptNo)
    expect(await pendingCount()).toBe(1)
  })

  it('nomor berurutan per perangkat per hari, dan mulai dari 0001 di hari baru', async () => {
    const a = await finalizeSale(await seedCart('c1'))
    const b = await finalizeSale(await seedCart('c2'))
    const tomorrow = await finalizeSale({ ...(await seedCart('c3')), now: new Date(2026, 11, 10, 8, 0) })
    const other = await finalizeSale({ ...(await seedCart('c4')), deviceCode: 'B7' })

    expect([a.receiptNo, b.receiptNo]).toEqual(['TKN-A3-20261209-0001', 'TKN-A3-20261209-0002'])
    expect(tomorrow.receiptNo).toBe('TKN-A3-20261210-0001')
    expect(other.receiptNo).toBe('TKN-B7-20261209-0001')
  })

  it('20 penjualan serentak: nomor semuanya berbeda dan tanpa lubang', async () => {
    const inputs = await Promise.all(Array.from({ length: 20 }, (_, i) => seedCart(`c${i}`)))
    const sales = await Promise.all(inputs.map((i) => finalizeSale(i)))

    const nos = sales.map((s) => s.receiptNo).sort()
    expect(new Set(nos).size).toBe(20)
    expect(nos[0]).toBe('TKN-A3-20261209-0001')
    expect(nos[19]).toBe('TKN-A3-20261209-0020')
    expect(await db.sales.count()).toBe(20)
    expect(await db.outbox.count()).toBe(20)
  })

  it('gagal di tengah transaksi: tidak ada penjualan, nomor tidak terpakai, keranjang utuh', async () => {
    await finalizeSale({ ...(await seedCart('c1')), id: 'dup' })
    const counterBefore = (await db.meta.get('seq:A3:20261209'))?.value

    await expect(finalizeSale({ ...(await seedCart('c2')), id: 'dup' })).rejects.toThrow() // id sama → ConstraintError

    expect(await db.sales.count()).toBe(1)
    expect(await db.outbox.count()).toBe(1)
    expect((await db.meta.get('seq:A3:20261209'))?.value).toBe(counterBefore)
    expect(await db.carts.get('c2')).toBeDefined()
    const next = await finalizeSale(await seedCart('c3'))
    expect(next.receiptNo).toBe('TKN-A3-20261209-0002') // tidak ada lubang nomor
  })

  it('keranjang yang sudah diselesaikan tidak bisa dijual dua kali', async () => {
    const input = await seedCart('c1')
    await finalizeSale(input)
    await expect(finalizeSale(input)).rejects.toThrow('sudah diselesaikan')
    expect(await db.sales.count()).toBe(1)
  })

  it('menyimpan pembayaran bersama penjualan (terpisah QRIS + tunai dengan kembalian)', async () => {
    const input = await seedCart('c1') // total 7000
    const payments: PaymentRecord[] = [
      { method: 'qris', amount: 2000 },
      { method: 'cash', amount: 5000, tendered: 10000, change: 5000 },
    ]
    const sale = await finalizeSale({ ...input, payments })
    expect((await db.sales.get(sale.id))?.payments).toEqual(payments)
    const ob = await db.outbox.get(sale.id)
    expect(ob?.type === 'sale' && ob.payload.payments).toEqual(payments)
  })

  it('tidak lunas, kelebihan, atau tidak konsisten: ditolak sebelum menyentuh basis data', async () => {
    const input = await seedCart('c1') // total 7000
    const bad: PaymentRecord[][] = [
      [],
      [{ method: 'qris', amount: 6000 }],
      [{ method: 'qris', amount: 8000 }],
      [{ method: 'cash', amount: 7000, tendered: 7000, change: 1 }],
      [{ method: 'qris', amount: 7000, tendered: 8000, change: 1000 }],
    ]
    for (const payments of bad) await expect(finalizeSale({ ...input, payments })).rejects.toThrow('Pembayaran')
    expect(await db.sales.count()).toBe(0)
    expect(await db.carts.get('c1')).toBeDefined()
    expect(await db.meta.get('seq:A3:20261209')).toBeUndefined() // nomor struk tidak terpakai
  })

  it('kasbon wajib punya pelanggan; bila ada, pelanggan dan token persetujuan tersimpan dan ikut antrean', async () => {
    const input = await seedCart('c1') // total 7000
    const kasbon: PaymentRecord[] = [{ method: 'kasbon', amount: 7000 }]

    await expect(finalizeSale({ ...input, payments: kasbon })).rejects.toThrow('pelanggan')
    expect(await db.sales.count()).toBe(0)
    expect(await db.carts.get('c1')).toBeDefined()

    const sale = await finalizeSale({ ...input, payments: kasbon, customerId: 9, customerName: 'Bu Sari', creditApprovalToken: 'tok' })
    expect(sale.customerId).toBe(9)
    expect(sale.customerName).toBe('Bu Sari')
    expect(sale.creditApprovalToken).toBe('tok')
    const ob = await db.outbox.get(sale.id)
    expect(ob?.type === 'sale' && ob.payload.customerId).toBe(9)
  })

  it('penjualan tanpa kasbon tidak membawa pelanggan', async () => {
    const input = await seedCart('c1')
    const sale = await finalizeSale({ ...input })
    expect(sale.customerId).toBeNull()
    expect(sale.creditApprovalToken).toBeNull()
  })

  it('keranjang kosong ditolak', async () => {
    const input = await seedCart('c1')
    await expect(finalizeSale({ ...input, result: calculateCart({ lines: [] }) })).rejects.toThrow(RangeError)
    expect(await db.sales.count()).toBe(0)
  })

  it('penjualan lama tidak berubah bila harga barang berubah kemudian (salinan harga)', async () => {
    const sale = await finalizeSale(await seedCart('c1'))
    await db.items.update(1, { price: 9999 })
    expect((await db.sales.get(sale.id))?.lines[0].unitPrice).toBe(3500)
  })

  it('baseQty mengikuti konversi satuan untuk pengurangan stok kelak', async () => {
    await db.carts.put({ id: 'k', status: 'active', label: '', customerGroupId: null, lines: [{ itemId: 1, unitId: 3, qty: 2 }], updatedAt: 0 })
    const result = calculateCart({ lines: [{ item: mie, unitId: 3, qty: 2 }] })
    const sale = await finalizeSale({ cartId: 'k', result, payments: exact(result.total), lineNames: { 1: 'Mie Goreng' }, customerGroupId: null, deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', now: DAY })
    expect(sale.lines[0].baseQty).toBe(80)
    expect(sale.total).toBe(260000)
  })
})

describe('checkout lewat store', () => {
  async function store() {
    setActivePinia(createPinia())
    const s = useCartsStore()
    await s.init()
    await s.addItem(mie)
    return s
  }

  it('ketukan ganda serentak menghasilkan tepat satu penjualan', async () => {
    const s = await store()
    const [a, b] = await Promise.all([
      s.checkout({ deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', payments: exact(s.result.total), now: DAY }),
      s.checkout({ deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', payments: exact(s.result.total), now: DAY }),
    ])
    expect([a, b].filter(Boolean)).toHaveLength(1)
    expect(await db.sales.count()).toBe(1)
  })

  it('keranjang kosong: tidak ada penjualan', async () => {
    const s = await store()
    await s.discard()
    expect(await s.checkout({ deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', payments: [] })).toBeNull()
    expect(await db.sales.count()).toBe(0)
  })

  it('setelah checkout keranjang baru kosong dan bisa dipakai lagi; keranjang yang ditahan tidak tersentuh', async () => {
    const s = await store()
    await s.hold()
    await s.addItem(mie)
    const sale = await s.checkout({ deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', payments: exact(s.result.total), now: DAY })
    expect(sale?.receiptNo).toBe('TKN-A3-20261209-0001')
    expect(s.active.lines).toHaveLength(0)
    expect(s.held).toHaveLength(1)
    await s.addItem(mie)
    const second = await s.checkout({ deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', payments: exact(s.result.total), now: DAY })
    expect(second?.receiptNo).toBe('TKN-A3-20261209-0002')
  })

  it('penjualan bertahan setelah aplikasi ditutup dan dibuka lagi (data ada di basis data lokal)', async () => {
    const s = await store()
    const sale = await s.checkout({ deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', payments: exact(s.result.total), now: DAY })
    setActivePinia(createPinia())
    const reopened = useCartsStore()
    await reopened.init()
    expect((await db.sales.get(sale!.id))?.receiptNo).toBe('TKN-A3-20261209-0001')
    expect(await pendingCount()).toBe(1)
  })
})

describe('penjualan dengan promo', () => {
  const b2g1: Promo = {
    id: 9, name: 'Beli 2 gratis 1', type: 'buy_x_get_y', itemId: 1, unitId: null, stackable: false, startsOn: null, endsOn: null, days: [],
    timeFrom: null, timeTo: null, buyQty: 2, freeQty: 1, bundleQty: null, bundlePrice: null, price: null, minAmount: null,
    discountType: null, discountValue: null, maxDiscount: null,
  }

  it('potongan promo dan rinciannya tersimpan di penjualan dan ikut terkirim ke server', async () => {
    await db.carts.put({ id: 'cp', status: 'active', label: '', customerGroupId: null, lines: [{ itemId: 1, unitId: 1, qty: 3 }], updatedAt: 0 })
    const result = calculateCart({ lines: [{ item: mie, unitId: 1, qty: 3 }], promos: [b2g1], at: { date: '2026-12-09', dow: 3, minutes: 600 } })
    const sale = await finalizeSale({ cartId: 'cp', result, payments: exact(result.total), lineNames: { 1: 'Mie Goreng' }, customerGroupId: null, deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', now: DAY })

    expect(sale.total).toBe(7000)
    expect(sale.promoDiscount).toBe(3500)
    expect(sale.lineDiscounts).toBe(0)
    expect(sale.lines[0].promoDiscount).toBe(3500)
    expect(sale.promos).toEqual([{ promoId: 9, name: 'Beli 2 gratis 1', amount: 3500 }])
    const { toServerPayload } = await import('./sync-push')
    const payload = toServerPayload(sale)
    expect(payload.promo_discount).toBe(3500)
    expect(payload.promos).toEqual(sale.promos)
    expect(payload.lines[0].promoDiscount).toBe(3500)
  })

  it('checkout lewat store menilai promo pada jam penjualan, bukan jam layar terakhir', async () => {
    setActivePinia(createPinia())
    const cart = useCartsStore()
    await cart.init()
    const happy: Promo = { ...b2g1, id: 10, name: 'Happy hour', type: 'time_price', buyQty: null, freeQty: null, price: 3000, timeFrom: '14:00', timeTo: '17:00' }
    cart.promos = [happy]
    cart.refreshClock(new Date(2026, 11, 9, 10, 0).getTime()) // layar terakhir diperbarui sebelum jam promo
    await cart.addItem(mie)
    expect(cart.result.total).toBe(3500)

    const sale = await cart.checkout({ deviceCode: 'A3', cashierId: 5, cashierName: 'Sari', now: new Date(2026, 11, 9, 15, 0), payments: [{ method: 'cash', amount: 3000, tendered: 3000, change: 0 }] })
    expect(sale?.total).toBe(3000)
    expect(sale?.promos).toEqual([{ promoId: 10, name: 'Happy hour', amount: 500 }])
  })
})

describe('nomor struk milik perangkat, bukan milik basis data pengguna', () => {
  it('basis data lain di perangkat yang sama (kasir kedua, atau setelah Lupa PIN) melanjutkan urutan', async () => {
    expect((await finalizeSale(await seedCart('c1'))).receiptNo).toBe('TKN-A3-20261209-0001')
    await reset({ keepDeviceCounter: true }) // basis data kosong, perangkat sama
    expect((await finalizeSale(await seedCart('c2'))).receiptNo).toBe('TKN-A3-20261209-0002')
  })

  it('transaksi yang gagal tidak memakai nomor', async () => {
    await expect(finalizeSale({ ...(await seedCart('c1')), cartId: 'tidak-ada' })).rejects.toThrow()
    expect((await finalizeSale(await seedCart('c1'))).receiptNo).toBe('TKN-A3-20261209-0001')
  })
})

describe('nomor dari server saat masuk', () => {
  it('pemasangan baru melanjutkan setelah nomor terakhir yang diketahui server; teks asing diabaikan', async () => {
    const { learnNumbers, counterFloor } = await import('./device-counter')
    learnNumbers(['TKN-A3-20261209-0007', 'TKN-A3-20261209-0003', 'RTN-A3-20261209-0002', 'sampah'])
    expect(counterFloor('rseq:A3:20261209')).toBe(2)
    expect((await finalizeSale(await seedCart('c9'))).receiptNo).toBe('TKN-A3-20261209-0008')
  })
})
