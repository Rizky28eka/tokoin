import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import fixture from '../../../docs/contract/sale-sync.json'
import { setSession } from './api'
import { db, type OutboxRow, type SaleRecord } from './db'
import { pendingCount, rejectedCount } from './sales'
import { BATCH_SIZE, pushOutbox, toServerPayload } from './sync-push'

const sale = (n: number): SaleRecord => ({
  id: `sale-${n}`,
  receiptNo: `TKN-A1-20261209-${String(n).padStart(4, '0')}`,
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
})
