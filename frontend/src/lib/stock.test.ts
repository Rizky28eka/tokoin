import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it } from 'vitest'
import { db, type OutboxRow, type ReturnRecord, type SaleRecord, type VoidRecord } from './db'
import { displayStock, pendingStockDelta, stockLabel } from './stock'

const sale = (id: string, lines: [number, number][]): SaleRecord => ({
  id, receiptNo: `TKN-K1-20261209-${id}`, shiftId: 'sh', createdAt: '2026-12-09T03:00:00.000Z', cashierId: 5, cashierName: 'S', deviceCode: 'K1', customerGroupId: null,
  lines: lines.map(([itemId, baseQty]) => ({ itemId, name: 'x', unitId: 1, qty: baseQty, baseQty, unitPrice: 1000, listPrice: 1000, subtotal: 1000 * baseQty, discount: 0, total: 1000 * baseQty })),
  subtotal: 0, lineDiscounts: 0, cartDiscount: 0, rounding: 0, total: 0, payments: [], status: 'completed',
})
const ob = (id: string, status: OutboxRow['status'], op: Pick<OutboxRow, 'type' | 'payload'>): OutboxRow => ({ id, status, attempts: 0, lastError: null, createdAt: '2026-12-09T03:00:00.000Z', ...op }) as OutboxRow
const ret = (id: string, lines: { itemId: number; baseQty: number; condition: 'resellable' | 'damaged' }[]): ReturnRecord => ({
  id, returnNo: `RTN-${id}`, saleId: 's', shiftId: 'sh', cashierId: 5, cashierName: 'S', deviceCode: 'K1', createdAt: '2026-12-10T03:00:00.000Z',
  lines: lines.map((l, i) => ({ lineIndex: i, itemId: l.itemId, name: 'x', unitId: 1, qty: l.baseQty, baseQty: l.baseQty, amount: 0, condition: l.condition })), refunds: [], total: 0,
})

beforeEach(async () => {
  await db.outbox.clear()
  await db.sales.clear()
})

describe('pendingStockDelta', () => {
  it('penjualan yang belum dikonfirmasi mengurangi stok yang ditampilkan', async () => {
    await db.outbox.put(ob('a', 'queued', { type: 'sale', payload: sale('a', [[1, 3], [2, 1]]) }))
    await db.outbox.put(ob('b', 'sent', { type: 'sale', payload: sale('b', [[1, 2]]) }))
    const d = await pendingStockDelta()
    expect(d.get(1)).toBe(-5)
    expect(d.get(2)).toBe(-1)
  })

  it('yang sudah acknowledged (sudah ada di angka server) dan yang ditolak tidak dihitung lagi', async () => {
    await db.outbox.put(ob('a', 'acknowledged', { type: 'sale', payload: sale('a', [[1, 3]]) }))
    await db.outbox.put(ob('b', 'rejected', { type: 'sale', payload: sale('b', [[1, 9]]) }))
    expect((await pendingStockDelta()).size).toBe(0)
  })

  it('retur layak jual menambah; retur rusak tidak menambah', async () => {
    await db.outbox.put(ob('r1', 'queued', { type: 'return', payload: ret('r1', [{ itemId: 1, baseQty: 40, condition: 'resellable' }, { itemId: 2, baseQty: 2, condition: 'damaged' }]) }))
    const d = await pendingStockDelta()
    expect(d.get(1)).toBe(40)
    expect(d.get(2)).toBeUndefined()
  })

  it('void yang belum terkirim mengembalikan stok penjualan; bersama penjualannya yang juga belum terkirim, hasilnya nol', async () => {
    const s = sale('a', [[1, 3]])
    await db.sales.put({ ...s, status: 'void' })
    const v: VoidRecord = { id: 'v', saleId: 'a', shiftId: 'sh', cashierId: 5, deviceCode: 'K1', createdAt: '2026-12-09T04:00:00.000Z', reason: 'x', approverName: 'B', approvalToken: 't' }
    await db.outbox.put(ob('a', 'queued', { type: 'sale', payload: s }))
    await db.outbox.put(ob('v', 'queued', { type: 'sale_void', payload: v }))
    expect((await pendingStockDelta()).get(1)).toBe(0) // -3 + 3

    await db.outbox.update('a', { status: 'acknowledged' }) // penjualan sudah di server (stok server sudah -3), void belum
    expect((await pendingStockDelta()).get(1)).toBe(3)
  })

  it('operasi non-stok (shift, kas) tidak berpengaruh', async () => {
    await db.outbox.put(ob('x', 'queued', { type: 'cash_movement', payload: { id: 'x', shiftId: 'sh', userId: 5, type: 'out', amount: 1, reason: 'r', createdAt: 'z' } }))
    expect((await pendingStockDelta()).size).toBe(0)
  })
})

describe('displayStock dan stockLabel', () => {
  it('stok server + pengaruh lokal', () => {
    expect(displayStock({ id: 1, stockQty: 10 }, new Map([[1, -4]]))).toBe(6)
    expect(displayStock({ id: 2, stockQty: 10 }, new Map())).toBe(10)
  })
  it('label: normal, menipis, habis, minus (tidak menghalangi penjualan)', () => {
    expect(stockLabel(12)).toEqual({ text: 'Stok 12', level: 'ok' })
    expect(stockLabel(5)).toEqual({ text: 'Stok 5', level: 'low' })
    expect(stockLabel(6)).toEqual({ text: 'Stok 6', level: 'ok' }) // ambang bawaan 5
    expect(stockLabel(0)).toEqual({ text: 'Habis', level: 'out' })
    expect(stockLabel(-3)).toEqual({ text: 'Minus 3', level: 'minus' })
  })

  it('barang dengan stok minimum sendiri menipis di bawah minimum itu, bukan ambang bawaan', () => {
    expect(stockLabel(12, 20)).toEqual({ text: 'Stok 12', level: 'low' })
    expect(stockLabel(20, 20)).toEqual({ text: 'Stok 20', level: 'low' })
    expect(stockLabel(21, 20)).toEqual({ text: 'Stok 21', level: 'ok' })
    expect(stockLabel(3, 2)).toEqual({ text: 'Stok 3', level: 'ok' }) // minimum kecil: tidak memakai 5
    expect(stockLabel(0, 20).level).toBe('out')
    expect(stockLabel(-1, 20).level).toBe('minus')
  })
})
