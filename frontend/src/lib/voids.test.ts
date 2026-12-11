import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import fixture from '../../../docs/contract/void-sync.json'
import { ApiError, setSession } from './api'
import { requestApproval } from './approvals'
import { calculateCart } from './cart'
import { db, type OutboxRow, type ReturnRecord, type SaleRecord } from './db'
import { renderReceipt } from './receipt'
import { planReturn, type SaleView } from './returns'
import { finalizeSale } from './sales'
import { closeShift, currentShift, openShift } from './shifts'
import { serverPayloadFor } from './sync-push'
import { voidSale } from './voids'

const T = (h: number, m = 0) => new Date(Date.UTC(2026, 11, 9, h, m))
const approval = { token: 'tok-1234567890', approverName: 'Bu Tini' }

beforeEach(async () => {
  localStorage.clear() // catatan nomor urut tingkat perangkat
  for (const t of [db.shifts, db.movements, db.outbox, db.sales, db.carts, db.meta, db.items, db.returns, db.voids]) await t.clear()
  setSession({ token: 't', deviceKey: 'k' })
})

async function sell(userId: number, now: Date, id: string): Promise<SaleRecord> {
  const item = { id: 1, name: 'Mie', baseUnitId: 1, price: 3500, conversions: [], priceTiers: [] }
  await db.carts.put({ id, status: 'active', label: '', customerGroupId: null, lines: [{ itemId: 1, unitId: 1, qty: 2 }], updatedAt: 0 })
  const result = calculateCart({ lines: [{ item, unitId: 1, qty: 2 }] })
  return finalizeSale({
    cartId: id, result, payments: [{ method: 'cash', amount: 7000, tendered: 7000, change: 0 }], lineNames: { 1: 'Mie' },
    customerGroupId: null, deviceCode: 'K1', cashierId: userId, cashierName: 'Sari', now,
  })
}

const input = (saleId: string, over = {}) => ({ saleId, reason: 'salah input', approval, cashierId: 5, deviceCode: 'K1', now: T(5), ...over })

describe('voidSale', () => {
  it('menandai struk void (tetap ada), mencatat void, dan mengantre operasi dalam satu transaksi', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const sale = await sell(5, T(3), 'c1')

    const v = await voidSale(input(sale.id, { reason: '  pelanggan batal  ' }))

    expect((await db.sales.get(sale.id))?.status).toBe('void')
    expect(await db.sales.count()).toBe(1)
    expect(v).toMatchObject({ saleId: sale.id, reason: 'pelanggan batal', approverName: 'Bu Tini', approvalToken: approval.token })
    const row = await db.outbox.get(v.id)
    expect(row).toMatchObject({ type: 'sale_void', status: 'queued', createdAt: T(5).toISOString() })
  })

  it('nomor struk tidak dipakai ulang setelah void', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const a = await sell(5, T(3), 'c1')
    await voidSale(input(a.id))
    const b = await sell(5, T(6), 'c2')
    expect(a.receiptNo).toBe('TKN-K1-20261209-0001')
    expect(b.receiptNo).toBe('TKN-K1-20261209-0002')
  })

  it('alasan wajib dan persetujuan wajib: ditolak sebelum menyentuh basis data', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const sale = await sell(5, T(3), 'c1')
    await expect(voidSale(input(sale.id, { reason: '' }))).rejects.toThrow('Alasan')
    await expect(voidSale(input(sale.id, { reason: '   ' }))).rejects.toThrow('Alasan')
    await expect(voidSale(input(sale.id, { reason: 'x'.repeat(201) }))).rejects.toThrow('terlalu panjang')
    await expect(voidSale(input(sale.id, { approval: { token: '', approverName: '' } }))).rejects.toThrow('Persetujuan')
    expect((await db.sales.get(sale.id))?.status).toBe('completed')
    expect(await db.voids.count()).toBe(0)
  })

  it('hanya selama shift penjualan itu terbuka: setelah ditutup atau di shift lain, ditolak', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const sale = await sell(5, T(3), 'c1')
    await closeShift({ userId: 5, countedCash: 7000, now: T(10) })
    await expect(voidSale(input(sale.id))).rejects.toThrow('gunakan retur')

    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(12) })
    await expect(voidSale(input(sale.id))).rejects.toThrow('gunakan retur') // shift baru, bukan shift struk
    expect((await db.sales.get(sale.id))?.status).toBe('completed')
  })

  it('tidak bisa di-void dua kali', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const sale = await sell(5, T(3), 'c1')
    await voidSale(input(sale.id))
    await expect(voidSale(input(sale.id))).rejects.toThrow('sudah di-void')
    expect(await db.voids.count()).toBe(1)
  })

  it('struk yang sudah punya retur tidak bisa di-void; retur yang ditolak server tidak menghalangi', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const sale = await sell(5, T(3), 'c1')
    const rec: ReturnRecord = { id: 'r1', returnNo: 'RTN-K1-20261209-0001', saleId: sale.id, shiftId: (await currentShift(5))!.id, cashierId: 5, cashierName: 'S', deviceCode: 'K1',
      createdAt: T(4).toISOString(), lines: [{ lineIndex: 0, itemId: 1, name: 'Mie', unitId: 1, qty: 1, baseQty: 1, amount: 3500, condition: 'resellable' }], refunds: [{ method: 'cash', amount: 3500 }], total: 3500 }
    await db.returns.put(rec)
    await db.outbox.put({ id: 'r1', type: 'return', status: 'queued', attempts: 0, lastError: null, createdAt: rec.createdAt, payload: rec })

    await expect(voidSale(input(sale.id))).rejects.toThrow('sudah punya retur')

    await db.outbox.update('r1', { status: 'rejected' })
    await expect(voidSale(input(sale.id))).resolves.toBeTruthy()
  })

  it('struk yang tidak ada di perangkat ini ditolak', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    await expect(voidSale(input('tidak-ada'))).rejects.toThrow('tidak ditemukan')
  })

  it('kasir lain tidak bisa mem-void struk di shift kasir ini', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    await openShift({ userId: 6, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const sale = await sell(5, T(3), 'c1')
    await expect(voidSale(input(sale.id, { cashierId: 6 }))).rejects.toThrow('gunakan retur')
  })

  it('penutupan shift mengklaim jumlah void untuk rekonsiliasi', async () => {
    const s = await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const a = await sell(5, T(3), 'c1')
    await sell(5, T(4), 'c2')
    await voidSale(input(a.id))
    const r = await closeShift({ userId: 5, countedCash: 7000, now: T(10) })
    expect(r).toMatchObject({ salesCount: 2, voidsCount: 1 })
    const close = await db.outbox.get(`close-${s.id}`)
    expect(close?.type === 'shift_close' && close.payload.voidsCount).toBe(1)
  })
})

describe('struk dan retur untuk penjualan void', () => {
  it('struk void bertanda BATAL (VOID)', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const sale = await sell(5, T(3), 'c1')
    const shop = { name: 'Toko', header: '', footer: '', width: 32 as const }
    const text = (s: SaleRecord) => renderReceipt({ sale: s, cashierName: 'Sari', units: { 1: 'pcs' }, shop, issueNo: 1 })
    expect(text(sale)).not.toContain('BATAL')
    await voidSale(input(sale.id))
    expect(text((await db.sales.get(sale.id))!)).toContain('*** BATAL (VOID) ***')
  })

  it('struk void tidak bisa diretur (perencanaan menolak)', () => {
    const v: SaleView = { id: 's', receiptNo: 'X', soldAt: T(3).toISOString(), total: 7000, windowDays: 7, status: 'void', source: 'local', localReturnIds: [],
      lines: [{ index: 0, itemId: 1, name: 'Mie', unitId: 1, qty: 2, baseQty: 2, unitPrice: 3500, total: 7000, returnedQty: 0 }], paid: { cash: 7000, qris: 0, kasbon: 0 }, refunded: { cash: 0, qris: 0, kasbon: 0 } }
    expect(planReturn(v, [{ index: 0, qty: 1, condition: 'resellable' }], T(4)).errors[0]).toContain('sudah di-void')
  })
})

describe('requestApproval', () => {
  const respond = (status: number, body: unknown = {}) => vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch
  const args = { username: ' manajer ', pin: '654321', saleId: 'sale-1' }

  it('berhasil: mengembalikan token dan nama penyetuju; mengirim tujuan dan struk, bukan menyimpan PIN', async () => {
    const f = respond(200, { token: 'abc', approver: { name: 'Bu Tini' } })
    expect(await requestApproval(args, f)).toEqual({ token: 'abc', approverName: 'Bu Tini' })
    const body = JSON.parse(((f as unknown as ReturnType<typeof vi.fn>).mock.calls[0][1] as RequestInit).body as string)
    expect(body).toEqual({ username: 'manajer', pin: '654321', purpose: 'void', sale_id: 'sale-1' })
  })

  it('PIN tidak pernah tersimpan di basis data lokal', async () => {
    await requestApproval(args, respond(200, { token: 'abc', approver: { name: 'Bu Tini' } }))
    const dump = JSON.stringify({ meta: await db.meta.toArray(), outbox: await db.outbox.toArray(), voids: await db.voids.toArray() })
    expect(dump).not.toContain('654321')
  })

  it('pesan jelas untuk tiap kegagalan', async () => {
    await expect(requestApproval(args, respond(422))).rejects.toThrow('Persetujuan gagal')
    await expect(requestApproval(args, respond(409))).rejects.toThrow('belum tersinkron')
    await expect(requestApproval(args, respond(429))).rejects.toThrow('Terlalu banyak')
    await expect(requestApproval(args, respond(500))).rejects.toThrow('online')
    await expect(requestApproval(args, vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch)).rejects.toThrow('Tidak ada sinyal')
  })

  it('401 (perangkat dicabut) dilempar apa adanya', async () => {
    await expect(requestApproval(args, respond(401))).rejects.toBeInstanceOf(ApiError)
  })
})

describe('kontrak operasi void dengan server', () => {
  it('serverPayloadFor menghasilkan persis payload fixture bersama (docs/contract/void-sync.json)', () => {
    const row = { ...fixture.row, status: 'queued', attempts: 0, lastError: null } as OutboxRow
    expect(serverPayloadFor(row)).toEqual(fixture.payload)
  })
})
