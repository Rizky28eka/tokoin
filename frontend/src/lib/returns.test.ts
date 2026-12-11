import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from './api'
import { db, type SaleRecord } from './db'
import { defaultRefunds, findSale, formatReturnNo, planReturn, refundErrors, saveReturn, splitRefunds, windowOk, type SaleView } from './returns'
import { openShift } from './shifts'

const SOLD = new Date(Date.UTC(2026, 11, 9, 3, 0))
const DAY = 24 * 3600 * 1000
const at = (ms: number) => new Date(SOLD.getTime() + ms)

/** Mie 3 x 2.000 = 6.000 dan Teh 1 x 4.000 = 4.000; total 10.000 dibayar tunai 5.000 + QRIS 5.000. */
const view = (over: Partial<SaleView> = {}): SaleView => ({
  id: 'sale-1', receiptNo: 'TKN-K1-20261209-0001', soldAt: SOLD.toISOString(), total: 10000, windowDays: 7,
  lines: [
    { index: 0, itemId: 1, name: 'Mie', unitId: 1, qty: 3, baseQty: 3, unitPrice: 2000, total: 6000, returnedQty: 0 },
    { index: 1, itemId: 2, name: 'Teh', unitId: 1, qty: 1, baseQty: 1, unitPrice: 4000, total: 4000, returnedQty: 0 },
  ],
  paid: { cash: 5000, qris: 5000, kasbon: 0 }, refunded: { cash: 0, qris: 0, kasbon: 0 }, source: 'server', status: 'completed', localReturnIds: [], ...over,
})

describe('windowOk', () => {
  it('di dalam batas: boleh; tepat di batas boleh; lewat sedikit ditolak', () => {
    expect(windowOk(view(), at(1000))).toBeNull()
    expect(windowOk(view(), at(7 * DAY))).toBeNull()
    expect(windowOk(view(), at(7 * DAY + 1))).toContain('batas retur 7 hari')
  })
  it('jam perangkat lebih awal dari penjualan ditolak', () => {
    expect(windowOk(view(), at(-1))).toContain('jam perangkat')
  })
  it('batas mengikuti windowDays', () => {
    expect(windowOk(view({ windowDays: 30 }), at(30 * DAY))).toBeNull()
    expect(windowOk(view({ windowDays: 0 }), at(1))).toContain('0 hari')
  })
})

describe('planReturn', () => {
  it('menghitung nilai per baris dan total; retur penuh = total struk', () => {
    const p = planReturn(view(), [{ index: 0, qty: 3, condition: 'resellable' }, { index: 1, qty: 1, condition: 'damaged' }], at(1000))
    expect(p.errors).toEqual([])
    expect(p.lines.map((l) => [l.lineIndex, l.qty, l.amount, l.condition])).toEqual([[0, 3, 6000, 'resellable'], [1, 1, 4000, 'damaged']])
    expect(p.total).toBe(10000)
  })
  it('sebagian: 1 dari 3 Mie = 2.000', () => {
    expect(planReturn(view(), [{ index: 0, qty: 1, condition: 'resellable' }], at(1000)).total).toBe(2000)
  })
  it('baris dengan jumlah 0 diabaikan; tidak ada pilihan = galat', () => {
    expect(planReturn(view(), [{ index: 0, qty: 0, condition: 'resellable' }], at(1000)).errors).toEqual(['Pilih barang yang diretur'])
    const p = planReturn(view(), [{ index: 0, qty: 0, condition: 'resellable' }, { index: 1, qty: 1, condition: 'resellable' }], at(1000))
    expect(p.lines).toHaveLength(1)
  })
  it('jumlah tidak boleh melebihi sisa, termasuk yang sudah diretur', () => {
    const v = view()
    v.lines[0].returnedQty = 2
    const p = planReturn(v, [{ index: 0, qty: 2, condition: 'resellable' }], at(1000))
    expect(p.errors[0]).toContain('hanya bisa diretur 1 lagi')
    expect(planReturn(v, [{ index: 0, qty: 1, condition: 'resellable' }], at(1000)).errors).toEqual([])
  })
  it('nilai bertahap memakai pembulatan kumulatif (10.000 / 3 = 3.333 + 3.333 + 3.334)', () => {
    const v = view({ total: 10000, lines: [{ index: 0, itemId: 1, name: 'X', unitId: 1, qty: 3, baseQty: 3, unitPrice: 3333, total: 10000, returnedQty: 0 }] })
    const amounts: number[] = []
    for (let i = 0; i < 3; i++) {
      const p = planReturn(v, [{ index: 0, qty: 1, condition: 'resellable' }], at(1000))
      amounts.push(p.total)
      v.lines[0].returnedQty++
    }
    expect(amounts).toEqual([3333, 3333, 3334])
  })
  it('di luar batas hari: galat', () => {
    expect(planReturn(view(), [{ index: 0, qty: 1, condition: 'resellable' }], at(8 * DAY)).errors[0]).toContain('batas retur')
  })
  it('baris tidak ada, ganda, pecahan: galat', () => {
    expect(planReturn(view(), [{ index: 9, qty: 1, condition: 'resellable' }], at(1000)).errors[0]).toContain('tidak ada')
    expect(planReturn(view(), [{ index: 0, qty: 1, condition: 'resellable' }, { index: 0, qty: 1, condition: 'damaged' }], at(1000)).errors[0]).toContain('dua kali')
    expect(planReturn(view(), [{ index: 0, qty: 1.5, condition: 'resellable' }], at(1000)).errors[0]).toContain('bilangan bulat')
  })
  it('batas pengembalian per metode = dibayar - sudah dikembalikan', () => {
    const v = view({ refunded: { cash: 3000, qris: 0, kasbon: 0 } })
    expect(planReturn(v, [{ index: 0, qty: 1, condition: 'resellable' }], at(1000)).caps).toEqual({ cash: 2000, qris: 5000, kasbon: 0 })
  })
})

describe('pengembalian dana', () => {
  it('bawaan: tunai dulu sampai batasnya, sisanya QRIS', () => {
    expect(defaultRefunds(2000, { cash: 5000, qris: 5000, kasbon: 0 })).toEqual([{ method: 'cash', amount: 2000 }])
    expect(defaultRefunds(7000, { cash: 5000, qris: 5000, kasbon: 0 })).toEqual([{ method: 'cash', amount: 5000 }, { method: 'qris', amount: 2000 }])
    expect(defaultRefunds(2000, { cash: 0, qris: 5000, kasbon: 0 })).toEqual([{ method: 'qris', amount: 2000 }])
  })
  it('validasi: harus lunas persis dan tidak melebihi batas per metode', () => {
    const caps = { cash: 5000, qris: 5000, kasbon: 0 }
    expect(refundErrors(2000, [{ method: 'cash', amount: 2000 }], caps)).toEqual([])
    expect(refundErrors(2000, [{ method: 'cash', amount: 1000 }], caps)[0]).toContain('harus sama')
    expect(refundErrors(6000, [{ method: 'cash', amount: 6000 }], caps)[0]).toContain('melebihi')
    expect(refundErrors(2000, [{ method: 'qris', amount: 0 }, { method: 'cash', amount: 2000 }], caps).length).toBeGreaterThan(0)
  })
})

describe('formatReturnNo', () => {
  it('RTN-{perangkat}-{tanggal}-{urut}', () => {
    expect(formatReturnNo('K1', new Date(2026, 11, 10), 7)).toBe('RTN-K1-20261210-0007')
    expect(() => formatReturnNo('k-1', new Date(), 1)).toThrow(RangeError)
  })
})

describe('saveReturn', () => {
  const base = { cashierId: 5, cashierName: 'Sari', deviceCode: 'K1' }

  beforeEach(() => localStorage.clear())
beforeEach(async () => {
    for (const t of [db.returns, db.outbox, db.meta, db.shifts, db.sales, db.movements]) await t.clear()
    setSession({ token: 't', deviceKey: 'k' })
  })

  const withShift = () => openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: at(-1000) })
  const one = (v = view()) => ({ ...base, view: v, picks: [{ index: 0, qty: 1, condition: 'resellable' as const }], refunds: [{ method: 'cash' as const, amount: 2000 }], now: at(DAY) })

  it('menyimpan retur dengan nomor, shift pemroses, dan antrean dalam satu transaksi', async () => {
    const shift = await withShift()
    const r = await saveReturn(one())

    expect(r).toMatchObject({ returnNo: 'RTN-K1-20261210-0001', saleId: 'sale-1', shiftId: shift.id, total: 2000, cashierId: 5 })
    expect(r.lines).toEqual([{ lineIndex: 0, itemId: 1, name: 'Mie', unitId: 1, qty: 1, baseQty: 1, amount: 2000, condition: 'resellable' }])
    const row = await db.outbox.get(r.id)
    expect(row).toMatchObject({ type: 'return', status: 'queued', createdAt: r.createdAt })
    expect(await db.returns.count()).toBe(1)
  })

  it('nomor retur berurutan per perangkat per hari', async () => {
    await withShift()
    const a = await saveReturn(one())
    const v2 = view({ localReturnIds: [a.id] })
    v2.lines[0].returnedQty = 1
    const b = await saveReturn({ ...one(v2) })
    expect([a.returnNo, b.returnNo]).toEqual(['RTN-K1-20261210-0001', 'RTN-K1-20261210-0002'])
  })

  it('tanpa shift terbuka: ditolak, tidak ada yang tersimpan, nomor tidak terpakai', async () => {
    await expect(saveReturn(one())).rejects.toThrow('Shift belum dibuka')
    expect(await db.returns.count()).toBe(0)
    expect(await db.meta.get('rseq:K1:20261210')).toBeUndefined()
  })

  it('di luar batas hari, melebihi sisa, atau pengembalian dana salah: ditolak sebelum menyentuh basis data', async () => {
    await withShift()
    await expect(saveReturn({ ...one(), now: at(8 * DAY) })).rejects.toThrow('batas retur')
    await expect(saveReturn({ ...one(), picks: [{ index: 0, qty: 4, condition: 'resellable' }] })).rejects.toThrow('hanya bisa diretur')
    await expect(saveReturn({ ...one(), refunds: [{ method: 'cash', amount: 1000 }] })).rejects.toThrow('harus sama')
    await expect(saveReturn({ ...one(), refunds: [{ method: 'cash', amount: 2000 }, { method: 'qris', amount: 0 }] })).rejects.toThrow()
    expect(await db.returns.count()).toBe(0)
    expect(await db.outbox.count()).toBe(1) // hanya buka shift
  })

  it('retur lain pada struk yang sama sejak dimuat: ditolak (tidak meretur dua kali)', async () => {
    await withShift()
    const first = await saveReturn(one()) // dari tampilan yang belum tahu retur ini
    await expect(saveReturn(one())).rejects.toThrow('Ada retur lain')
    expect(await db.returns.count()).toBe(1)
    expect(first.total).toBe(2000)
  })

  it('dua ketukan serentak pada tampilan yang sama: hanya satu retur tersimpan', async () => {
    await withShift()
    const results = await Promise.allSettled([saveReturn(one()), saveReturn(one())])
    expect(results.filter((r) => r.status === 'fulfilled')).toHaveLength(1)
    expect(await db.returns.count()).toBe(1)
  })
})

describe('findSale', () => {
  const sale = (over: Partial<SaleRecord> = {}): SaleRecord => ({
    id: 'sale-1', receiptNo: 'TKN-K1-20261209-0001', shiftId: 'sh', createdAt: SOLD.toISOString(), cashierId: 5, cashierName: 'Sari',
    deviceCode: 'K1', customerGroupId: null,
    lines: [
      { itemId: 1, name: 'Mie', unitId: 1, qty: 3, baseQty: 3, unitPrice: 2000, listPrice: 2000, subtotal: 6000, discount: 0, total: 6000 },
      { itemId: 2, name: 'Teh', unitId: 1, qty: 1, baseQty: 1, unitPrice: 4000, listPrice: 4000, subtotal: 4000, discount: 0, total: 4000 },
    ],
    subtotal: 10000, lineDiscounts: 0, cartDiscount: 0, rounding: 0, total: 10000,
    payments: [{ method: 'cash', amount: 5000, tendered: 5000, change: 0 }, { method: 'qris', amount: 5000 }], status: 'completed', ...over,
  })
  const serverBody = {
    id: 'sale-1', receipt_no: 'TKN-K1-20261209-0001', sold_at: SOLD.toISOString(), total: 10000, window_days: 14,
    lines: [
      { index: 0, item_id: 1, name: 'Mie', unit_id: 1, qty: 3, base_qty: 3, unit_price: 2000, total: 6000, returned_qty: 1 },
      { index: 1, item_id: 2, name: 'Teh', unit_id: 1, qty: 1, base_qty: 1, unit_price: 4000, total: 4000, returned_qty: 0 },
    ],
    paid: { cash: 5000, qris: 5000, kasbon: 0 }, refunded: { cash: 2000, qris: 0, kasbon: 0 },
  }
  const respond = (status: number, body: unknown = {}) => vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch
  const offline = vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch

  beforeEach(async () => {
    for (const t of [db.returns, db.outbox, db.sales]) await t.clear()
    setSession({ token: 't', deviceKey: 'k' })
  })

  it('memakai server bila bisa: jumlah sudah diretur dan batas hari dari server', async () => {
    const v = (await findSale('TKN-K1-20261209-0001', 7, respond(200, serverBody)))!
    expect(v.source).toBe('server')
    expect(v.windowDays).toBe(14)
    expect(v.lines[0].returnedQty).toBe(1)
    expect(v.refunded).toEqual({ cash: 2000, qris: 0, kasbon: 0 })
  })

  it('menambahkan retur lokal yang belum terkirim di atas data server', async () => {
    await db.returns.put({ id: 'r-local', returnNo: 'RTN-K1-20261210-0001', saleId: 'sale-1', shiftId: 'sh', cashierId: 5, cashierName: 'S', deviceCode: 'K1', createdAt: at(DAY).toISOString(),
      lines: [{ lineIndex: 0, itemId: 1, name: 'Mie', unitId: 1, qty: 1, baseQty: 1, amount: 2000, condition: 'resellable' }], refunds: [{ method: 'qris', amount: 2000 }], total: 2000 })
    await db.outbox.put({ id: 'r-local', type: 'return', status: 'queued', attempts: 0, lastError: null, createdAt: at(DAY).toISOString(), payload: (await db.returns.get('r-local'))! })

    const v = (await findSale('TKN-K1-20261209-0001', 7, respond(200, serverBody)))!
    expect(v.lines[0].returnedQty).toBe(2) // 1 dari server + 1 lokal
    expect(v.refunded).toEqual({ cash: 2000, qris: 2000, kasbon: 0 })
    expect(v.localReturnIds).toEqual(['r-local'])
  })

  it('retur lokal yang sudah acknowledged tidak dihitung dua kali (sudah ada di server)', async () => {
    const rec = { id: 'r-ack', returnNo: 'RTN-K1-20261210-0001', saleId: 'sale-1', shiftId: 'sh', cashierId: 5, cashierName: 'S', deviceCode: 'K1', createdAt: at(DAY).toISOString(),
      lines: [{ lineIndex: 0, itemId: 1, name: 'Mie', unitId: 1, qty: 1, baseQty: 1, amount: 2000, condition: 'resellable' as const }], refunds: [{ method: 'cash' as const, amount: 2000 }], total: 2000 }
    await db.returns.put(rec)
    await db.outbox.put({ id: 'r-ack', type: 'return', status: 'acknowledged', attempts: 1, lastError: null, createdAt: rec.createdAt, payload: rec })
    expect((await findSale('TKN-K1-20261209-0001', 7, respond(200, serverBody)))!.lines[0].returnedQty).toBe(1)
  })

  it('retur lokal yang ditolak server tidak dihitung', async () => {
    const rec = { id: 'r-rej', returnNo: 'RTN-K1-20261210-0001', saleId: 'sale-1', shiftId: 'sh', cashierId: 5, cashierName: 'S', deviceCode: 'K1', createdAt: at(DAY).toISOString(),
      lines: [{ lineIndex: 0, itemId: 1, name: 'Mie', unitId: 1, qty: 2, baseQty: 2, amount: 4000, condition: 'resellable' as const }], refunds: [{ method: 'cash' as const, amount: 4000 }], total: 4000 }
    await db.returns.put(rec)
    await db.outbox.put({ id: 'r-rej', type: 'return', status: 'rejected', attempts: 1, lastError: 'x', createdAt: rec.createdAt, payload: rec })
    expect((await findSale('TKN-K1-20261209-0001', 7, respond(200, serverBody)))!.lines[0].returnedQty).toBe(1)
  })

  it('offline: memakai struk di perangkat ini dengan batas hari dari pengaturan lokal', async () => {
    await db.sales.put(sale())
    const v = (await findSale('TKN-K1-20261209-0001', 10, offline))!
    expect(v.source).toBe('local')
    expect(v.windowDays).toBe(10)
    expect(v.paid).toEqual({ cash: 5000, qris: 5000, kasbon: 0 })
    expect(v.lines.map((l) => l.returnedQty)).toEqual([0, 0])
  })

  it('server 404 (belum tersinkron) tetapi ada di perangkat: pakai yang lokal', async () => {
    await db.sales.put(sale())
    expect((await findSale('TKN-K1-20261209-0001', 7, respond(404, { message: 'x' })))!.source).toBe('local')
  })

  it('tidak ada di server maupun perangkat: null', async () => {
    expect(await findSale('TKN-ZZ-20260101-0001', 7, respond(404, {}))).toBeNull()
    expect(await findSale('   ', 7, offline)).toBeNull()
  })

  it('401 (perangkat dicabut) dilempar, bukan diam-diam memakai data lokal', async () => {
    await db.sales.put(sale())
    await expect(findSale('TKN-K1-20261209-0001', 7, respond(401))).rejects.toMatchObject({ status: 401 })
  })
})

describe('pengembalian lewat kasbon', () => {
  const caps = { cash: 2000, qris: 3000, kasbon: 20000 }

  it('urutan bawaan: tunai, lalu QRIS, lalu potong utang kasbon, masing-masing sampai batasnya', () => {
    expect(defaultRefunds(1500, caps)).toEqual([{ method: 'cash', amount: 1500 }])
    expect(defaultRefunds(4000, caps)).toEqual([{ method: 'cash', amount: 2000 }, { method: 'qris', amount: 2000 }])
    expect(defaultRefunds(10000, caps)).toEqual([{ method: 'cash', amount: 2000 }, { method: 'qris', amount: 3000 }, { method: 'kasbon', amount: 5000 }])
    expect(defaultRefunds(8000, { cash: 0, qris: 0, kasbon: 8000 })).toEqual([{ method: 'kasbon', amount: 8000 }])
  })

  it('bagian tunai yang dipilih kasir diikuti QRIS lalu kasbon; sisa yang melebihi batas muncul sebagai galat, bukan hilang', () => {
    expect(splitRefunds(10000, 0, caps)).toEqual([{ method: 'qris', amount: 3000 }, { method: 'kasbon', amount: 7000 }])
    const over = splitRefunds(30000, 2000, caps) // 2000 tunai + 3000 QRIS + 20000 kasbon = 25000 < 30000
    expect(over.reduce((s, r) => s + r.amount, 0)).toBe(30000)
    expect(refundErrors(30000, over, caps)[0]).toContain('melebihi')
  })

  it('refundErrors memeriksa batas kasbon sendiri', () => {
    expect(refundErrors(5000, [{ method: 'kasbon', amount: 5000 }], { cash: 0, qris: 0, kasbon: 4000 })[0]).toContain('kasbon')
    expect(refundErrors(5000, [{ method: 'kasbon', amount: 5000 }], { cash: 0, qris: 0, kasbon: 5000 })).toEqual([])
  })

  it('batas kasbon pada rencana retur = dibayar kasbon - sudah dikembalikan lewat kasbon', () => {
    const v = view({ paid: { cash: 0, qris: 0, kasbon: 10000 }, refunded: { cash: 0, qris: 0, kasbon: 4000 } })
    expect(planReturn(v, [{ index: 0, qty: 1, condition: 'resellable' }], at(1000)).caps).toEqual({ cash: 0, qris: 0, kasbon: 6000 })
  })
})
