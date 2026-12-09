import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import fixture from '../../../docs/contract/sale-sync.json'
import kasbonFixture from '../../../docs/contract/kasbon-sync.json'
import { setSession } from './api'
import { db, type OutboxRow, type SaleRecord } from './db'
import { pendingCount, rejectedCount } from './sales'
import { BATCH_SIZE, pushOutbox, toServerPayload } from './sync-push'

const sale = (n: number): SaleRecord => ({
  id: `sale-${n}`,
  receiptNo: `TKN-A1-20261209-${String(n).padStart(4, '0')}`,
  shiftId: 'shift-1',
  createdAt: '2026-12-09T03:00:00.000Z',
  cashierId: 5, cashierName: 'Sari',
  deviceCode: 'A1',
  customerGroupId: null,
  lines: [{ itemId: 1, name: 'Mie', unitId: 1, qty: 2, baseQty: 2, unitPrice: 3500, listPrice: 3500, subtotal: 7000, discount: 0, total: 7000 }],
  subtotal: 7000, lineDiscounts: 0, cartDiscount: 0, rounding: 0, total: 7000, payments: [{ method: 'cash', amount: 7000, tendered: 10000, change: 3000 }], status: 'completed',
})

async function queue(n: number, status: OutboxRow['status'] = 'queued') {
  const s = sale(n)
  await db.outbox.put({ id: s.id, type: 'sale', status, attempts: 0, lastError: null, createdAt: s.createdAt, payload: s })
}

type Op = { id: string; payload: unknown }
const server = (decide: (op: Op) => Record<string, unknown>) =>
  vi.fn(async (_url: string, init: RequestInit) => {
    const ops = JSON.parse(init.body as string).operations as Op[]
    return new Response(JSON.stringify({ results: ops.map((o) => ({ id: o.id, ...decide(o) })) }), { status: 200 })
  })
const asFetch = (f: unknown) => f as typeof fetch
const status = async (id: string) => (await db.outbox.get(id))?.status

beforeEach(async () => {
  await db.outbox.clear()
  setSession({ token: 't', deviceKey: 'k' })
})

describe('pushOutbox', () => {
  it('mengirim penjualan antre dengan id sebagai kunci idempotensi dan menandai acknowledged', async () => {
    await queue(1)
    const f = server(() => ({ status: 'acknowledged' }))

    const r = await pushOutbox(asFetch(f))

    expect(r).toEqual({ acknowledged: 1, rejected: 0, failed: false })
    const [url, init] = f.mock.calls[0]
    expect(url).toBe('/api/sync')
    const body = JSON.parse(init.body as string)
    expect(body.operations[0]).toMatchObject({ id: 'sale-1', type: 'sale' })
    expect(body.operations[0].payload).toEqual(toServerPayload(sale(1)))
    expect(await status('sale-1')).toBe('acknowledged')
    expect(await pendingCount()).toBe(0)
  })

  it('duplicate dari server diperlakukan sebagai berhasil (sudah tercatat)', async () => {
    await queue(1)
    await pushOutbox(asFetch(server(() => ({ status: 'duplicate' }))))
    expect(await status('sale-1')).toBe('acknowledged')
  })

  it('ditolak server: ditandai rejected dengan alasan dan tidak dikirim ulang', async () => {
    await queue(1)
    await pushOutbox(asFetch(server(() => ({ status: 'rejected', errors: ['Total tidak sama', 'Kasir salah'] }))))

    const row = await db.outbox.get('sale-1')
    expect(row?.status).toBe('rejected')
    expect(row?.lastError).toBe('Total tidak sama; Kasir salah')
    expect(await rejectedCount()).toBe(1)
    expect(await pendingCount()).toBe(0)

    const f = server(() => ({ status: 'acknowledged' }))
    await pushOutbox(asFetch(f))
    expect(f).not.toHaveBeenCalled()
  })

  it('satu ditolak, yang lain tetap diterima', async () => {
    await queue(1)
    await queue(2)
    await queue(3)
    const r = await pushOutbox(asFetch(server((o) => (o.id === 'sale-2' ? { status: 'rejected', errors: ['x'] } : { status: 'acknowledged' }))))
    expect(r).toMatchObject({ acknowledged: 2, rejected: 1 })
    expect([await status('sale-1'), await status('sale-2'), await status('sale-3')]).toEqual(['acknowledged', 'rejected', 'acknowledged'])
  })

  it('jaringan putus: baris tetap antre, percobaan tercatat 1, tidak melempar', async () => {
    await queue(1)
    const offline = vi.fn(async () => { throw new TypeError('offline') })

    const r = await pushOutbox(asFetch(offline))

    expect(r.failed).toBe(true)
    const row = await db.outbox.get('sale-1')
    expect(row).toMatchObject({ status: 'queued', attempts: 1 })
    expect(row?.lastError).toBeTruthy()
    expect(await pendingCount()).toBe(1)
  })

  it('server 500: baris tetap antre dan bisa berhasil pada percobaan berikutnya', async () => {
    await queue(1)
    await pushOutbox(asFetch(vi.fn(async () => new Response('{}', { status: 500 }))))
    expect(await status('sale-1')).toBe('queued')

    await pushOutbox(asFetch(server(() => ({ status: 'acknowledged' }))))
    expect(await status('sale-1')).toBe('acknowledged')
  })

  it('401 (perangkat dicabut): dilempar, tetapi penjualan tidak hilang dan tetap antre', async () => {
    await queue(1)
    await expect(pushOutbox(asFetch(vi.fn(async () => new Response('{}', { status: 401 }))))).rejects.toMatchObject({ status: 401 })
    expect(await status('sale-1')).toBe('queued')
    expect(await db.outbox.count()).toBe(1)
  })

  it('baris berstatus sent (aplikasi mati saat mengirim) dikirim ulang', async () => {
    await queue(1, 'sent')
    await pushOutbox(asFetch(server(() => ({ status: 'duplicate' }))))
    expect(await status('sale-1')).toBe('acknowledged')
  })

  it('jawaban server rusak (tanpa results): tidak crash, baris tetap antre', async () => {
    await queue(1)
    const r = await pushOutbox(asFetch(vi.fn(async () => new Response(JSON.stringify({ oops: true }), { status: 200 }))))
    expect(r.failed).toBe(true)
    expect(await status('sale-1')).toBe('queued')
  })

  it('operasi yang tidak dijawab server tetap antre', async () => {
    await queue(1)
    await queue(2)
    const f = vi.fn(async () => new Response(JSON.stringify({ results: [{ id: 'sale-1', status: 'acknowledged' }] }), { status: 200 }))

    const r = await pushOutbox(asFetch(f))

    expect(r.failed).toBe(true)
    expect([await status('sale-1'), await status('sale-2')]).toEqual(['acknowledged', 'queued'])
  })

  it('banyak baris dikirim bergelombang sesuai ukuran batch', async () => {
    for (let i = 1; i <= BATCH_SIZE * 2 + 20; i++) await queue(i)
    const f = server(() => ({ status: 'acknowledged' }))

    const r = await pushOutbox(asFetch(f))

    expect(f).toHaveBeenCalledTimes(3)
    expect(r.acknowledged).toBe(BATCH_SIZE * 2 + 20)
    expect(await pendingCount()).toBe(0)
  })

  it('dua pemanggilan serentak tidak mengirim baris yang sama dua kali', async () => {
    await queue(1)
    const f = server(() => ({ status: 'acknowledged' }))
    await Promise.all([pushOutbox(asFetch(f)), pushOutbox(asFetch(f))])
    expect(f).toHaveBeenCalledTimes(1)
  })

  it('tanpa antrean tidak menghubungi jaringan', async () => {
    const f = server(() => ({ status: 'acknowledged' }))
    expect(await pushOutbox(asFetch(f))).toEqual({ acknowledged: 0, rejected: 0, failed: false })
    expect(f).not.toHaveBeenCalled()
  })
})

describe('kontrak dengan server', () => {
  it('toServerPayload menghasilkan persis payload fixture bersama (docs/contract/sale-sync.json)', () => {
    expect(toServerPayload(fixture.sale as SaleRecord)).toEqual(fixture.payload)
  })

  it('penjualan kasbon: toServerPayload menghasilkan persis payload fixture bersama (docs/contract/kasbon-sync.json)', () => {
    expect(toServerPayload(kasbonFixture.sale as SaleRecord)).toEqual(kasbonFixture.payload)
  })

  it('penjualan tanpa pelanggan tidak mengirim customer_id maupun token', () => {
    const p = toServerPayload(fixture.sale as SaleRecord)
    expect(p).not.toHaveProperty('customer_id')
    expect(p).not.toHaveProperty('credit_approval_token')
  })
})

describe('operasi shift dalam antrean', () => {
  const baseRow = { status: 'queued' as const, attempts: 0, lastError: null }
  const shiftOpen = (id: string, at: string) => db.outbox.put({ ...baseRow, id, type: 'shift_open', createdAt: at,
    payload: { id, userId: 5, deviceCode: 'A1', openedAt: at, openingFloat: 1000, closedAt: null, countedCash: null, status: 'open' } })
  const movement = (id: string, shiftId: string, at: string) => db.outbox.put({ ...baseRow, id, type: 'cash_movement', createdAt: at,
    payload: { id, shiftId, userId: 5, type: 'out', amount: 100, reason: 'kurir', createdAt: at } })
  const shiftClose = (shiftId: string, at: string) => db.outbox.put({ ...baseRow, id: `close-${shiftId}`, type: 'shift_close', createdAt: at,
    payload: { shiftId, closedAt: at, countedCash: 900, salesCount: 0, movementsCount: 1, returnsCount: 0, voidsCount: 0, cashierId: 5 } })
  const sentOrder = (f: ReturnType<typeof server>) => (JSON.parse((f.mock.calls[0][1] as RequestInit).body as string).operations as { id: string; type: string }[]).map((o) => o.id)

  it('dikirim menurut waktu kejadian walau disimpan acak, buka shift lebih dulu dan tutup shift paling akhir', async () => {
    await shiftClose('sh', '2026-12-09T10:00:00.000Z')
    await queue(1)                                            // penjualan 03:00
    await movement('mv', 'sh', '2026-12-09T03:00:00.000Z')    // sama dengan penjualan: urutan stabil
    await shiftOpen('sh', '2026-12-09T02:00:00.000Z')

    const f = server(() => ({ status: 'acknowledged' }))
    await pushOutbox(asFetch(f))

    const ids = sentOrder(f)
    expect(ids[0]).toBe('sh')
    expect(ids.at(-1)).toBe('close-sh')
    expect(new Set(ids)).toEqual(new Set(['sh', 'sale-1', 'mv', 'close-sh']))
  })

  it('payload tiap jenis operasi berbentuk snake_case sesuai server', async () => {
    await shiftOpen('sh', '2026-12-09T02:00:00.000Z')
    await movement('mv', 'sh', '2026-12-09T03:00:00.000Z')
    await shiftClose('sh', '2026-12-09T10:00:00.000Z')
    const f = server(() => ({ status: 'acknowledged' }))
    await pushOutbox(asFetch(f))
    const ops = JSON.parse((f.mock.calls[0][1] as RequestInit).body as string).operations as { id: string; payload: Record<string, unknown> }[]
    const by = Object.fromEntries(ops.map((o) => [o.id, o.payload]))
    expect(by['sh']).toEqual({ opened_at: '2026-12-09T02:00:00.000Z', opening_float: 1000, cashier_id: 5, device_code: 'A1' })
    expect(by['mv']).toEqual({ shift_id: 'sh', type: 'out', amount: 100, reason: 'kurir', created_at: '2026-12-09T03:00:00.000Z', cashier_id: 5 })
    expect(by['close-sh']).toEqual({ shift_id: 'sh', closed_at: '2026-12-09T10:00:00.000Z', counted_cash: 900, sales_count: 0, movements_count: 1, returns_count: 0, voids_count: 0, cashier_id: 5 })
  })

  it('jawaban retry (shift belum tiba): tetap antre, bukan ditolak, dan berhasil di percobaan berikutnya', async () => {
    await queue(1)
    const r = await pushOutbox(asFetch(server(() => ({ status: 'retry', errors: ['Shift belum diterima server'] }))))
    expect(r.failed).toBe(true)
    expect(r.rejected).toBe(0)
    expect(await status('sale-1')).toBe('queued')
    expect((await db.outbox.get('sale-1'))?.lastError).toContain('Shift belum diterima')

    await pushOutbox(asFetch(server(() => ({ status: 'acknowledged' }))))
    expect(await status('sale-1')).toBe('acknowledged')
  })

  it('buka shift ditolak: penjualan, kas, dan tutup shift yang bergantung padanya ikut ditandai ditolak', async () => {
    await shiftOpen('sh', '2026-12-09T02:00:00.000Z')
    await db.outbox.put({ ...baseRow, id: 'sale-1', type: 'sale', createdAt: '2026-12-09T03:00:00.000Z', payload: { ...sale(1), shiftId: 'sh' } })
    await movement('mv', 'sh', '2026-12-09T03:00:00.000Z')
    await shiftClose('sh', '2026-12-09T10:00:00.000Z')

    const f = server((o) => (o.id === 'sh' ? { status: 'rejected', errors: ['Kasir ini sudah punya shift yang terbuka.'] } : { status: 'retry' }))
    const r = await pushOutbox(asFetch(f))

    expect(r.rejected).toBe(4)
    for (const id of ['sh', 'sale-1', 'mv', 'close-sh']) expect(await status(id)).toBe('rejected')
    expect((await db.outbox.get('sale-1'))?.lastError).toContain('Shift ditolak')
    const again = server(() => ({ status: 'acknowledged' }))
    await pushOutbox(asFetch(again))
    expect(again).not.toHaveBeenCalled()
  })

  it('penjualan di shift lain tidak ikut ditolak', async () => {
    await shiftOpen('bad', '2026-12-09T02:00:00.000Z')
    await db.outbox.put({ ...baseRow, id: 'ok-sale', type: 'sale', createdAt: '2026-12-09T03:00:00.000Z', payload: { ...sale(9), id: 'ok-sale', shiftId: 'good' } })
    await pushOutbox(asFetch(server((o) => (o.id === 'bad' ? { status: 'rejected', errors: ['x'] } : { status: 'retry' }))))
    expect(await status('ok-sale')).toBe('queued')
  })
})

describe('kontrak operasi shift dengan server', () => {
  it('serverPayloadFor menghasilkan persis payload fixture bersama (docs/contract/shift-sync.json)', async () => {
    const fx = (await import('../../../docs/contract/shift-sync.json')).default as unknown as {
      rows: (Omit<OutboxRow, 'status' | 'attempts' | 'lastError'>)[]
      payloads: Record<string, unknown>
    }
    const { serverPayloadFor } = await import('./sync-push')
    for (const r of fx.rows) {
      const row = { ...r, status: 'queued', attempts: 0, lastError: null } as OutboxRow
      expect(serverPayloadFor(row), r.id).toEqual(fx.payloads[r.id])
    }
  })
})
