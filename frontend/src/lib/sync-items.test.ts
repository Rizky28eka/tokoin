import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, setSession } from './api'
import { db } from './db'
import { findByBarcode } from './item-lookup'
import { CURSOR_OVERLAP_MS, pullItems } from './sync-items'

const apiItem = (over: Record<string, unknown> = {}) => ({
  id: 1,
  code: 'MIE-01',
  name: 'Mie Goreng',
  category_id: null,
  base_unit_id: 1,
  price: 3500,
  is_favorite: false,
  is_active: true,
  stock_qty: 12,
  barcodes: [
    { barcode: '8998866200318', unit_id: null },
    { barcode: '18998866200315', unit_id: 3 },
  ],
  conversions: [{ unit_id: 3, factor: 144, price: 480000 }],
  price_tiers: [{ unit_id: null, customer_group_id: null, min_qty: 10, price: 3300 }],
  ...over,
})

const respond = (body: unknown, status = 200) =>
  vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch

beforeEach(async () => {
  await db.items.clear()
  await db.meta.clear()
  setSession({ token: 't0k', deviceKey: 'dev-key' })
})

describe('pullItems', () => {
  it('menyimpan barang ke penyimpanan lokal dan mengirim token + kunci perangkat', async () => {
    const f = respond({ server_time: '2026-12-09T10:00:00+00:00', items: [apiItem()] })

    const r = await pullItems(f)

    expect(r.received).toBe(1)
    const [url, init] = (f as unknown as ReturnType<typeof vi.fn>).mock.calls[0]
    expect(url).toBe('/api/items')
    expect(init.headers.Authorization).toBe('Bearer t0k')
    expect(init.headers['X-Device-Key']).toBe('dev-key')
    const stored = await db.items.get(1)
    expect(stored?.price).toBe(3500)
    expect(stored?.stockQty).toBe(12)
    expect(stored?.conversions[0]).toEqual({ unitId: 3, factor: 144, price: 480000 })
    expect(stored?.priceTiers[0].minQty).toBe(10)
  })

  it('sinkron berikutnya meminta hanya yang berubah sejak kursor (dengan tumpang tindih)', async () => {
    await pullItems(respond({ server_time: '2026-12-09T10:00:00.000Z', items: [apiItem()] }))
    const f = respond({ server_time: '2026-12-09T10:05:00.000Z', items: [] })

    await pullItems(f)

    const expected = new Date(Date.parse('2026-12-09T10:00:00.000Z') - CURSOR_OVERLAP_MS).toISOString()
    expect((f as unknown as ReturnType<typeof vi.fn>).mock.calls[0][0]).toBe(`/api/items?updated_since=${encodeURIComponent(expected)}`)
  })

  it('barang yang berubah menimpa yang lama dan tidak menggandakan', async () => {
    await pullItems(respond({ server_time: '2026-12-09T10:00:00Z', items: [apiItem()] }))
    await pullItems(respond({ server_time: '2026-12-09T11:00:00Z', items: [apiItem({ price: 3700 })] }))

    expect(await db.items.count()).toBe(1)
    expect((await db.items.get(1))?.price).toBe(3700)
  })

  it('gagal jaringan/server: data lokal dan kursor tidak berubah', async () => {
    await pullItems(respond({ server_time: '2026-12-09T10:00:00Z', items: [apiItem()] }))
    const cursor = (await db.meta.get('items_cursor'))?.value

    await expect(pullItems(respond({}, 500))).rejects.toBeInstanceOf(ApiError)
    await expect(pullItems(vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch)).rejects.toThrow()

    expect(await db.items.count()).toBe(1)
    expect((await db.meta.get('items_cursor'))?.value).toBe(cursor)
  })

  it('perangkat dicabut (401): ditolak dan data tidak disentuh', async () => {
    await expect(pullItems(respond({}, 401))).rejects.toMatchObject({ status: 401 })
    expect(await db.items.count()).toBe(0)
  })

  it('tanpa sesi: ditolak sebelum menghubungi jaringan', async () => {
    setSession(null)
    const f = respond({})
    await expect(pullItems(f)).rejects.toMatchObject({ status: 401 })
    expect(f).not.toHaveBeenCalled()
  })
})

describe('findByBarcode', () => {
  it('menemukan barang dari barcode satuan dasar dan karton', async () => {
    await pullItems(respond({ server_time: '2026-12-09T10:00:00Z', items: [apiItem()] }))

    expect((await findByBarcode('8998866200318'))?.unitId).toBeNull()
    expect((await findByBarcode(' 18998866200315 '))?.unitId).toBe(3)
    expect(await findByBarcode('0000')).toBeNull()
  })

  it('barang nonaktif tidak ditemukan', async () => {
    await pullItems(respond({ server_time: '2026-12-09T10:00:00Z', items: [apiItem({ is_active: false })] }))
    expect(await findByBarcode('8998866200318')).toBeNull()
  })

  it('membawa penanda kedaluwarsa dan batch ke perangkat; barang tanpa pelacakan tidak membawa batch', async () => {
    await pullItems(respond({
      server_time: '2026-12-09T10:00:00Z',
      items: [apiItem({ id: 7, tracks_expiry: true, batches: [{ expiry_date: '2026-12-20', qty: 4 }] }), apiItem({ id: 8, code: 'X', barcodes: [] })],
    }))
    const tracked = await db.items.get(7)
    expect(tracked?.tracksExpiry).toBe(true)
    expect(tracked?.batches).toEqual([{ expiryDate: '2026-12-20', qty: 4 }])
    const plain = await db.items.get(8)
    expect(plain?.tracksExpiry).toBe(false)
    expect(plain?.batches).toEqual([])
    expect(plain?.minStock).toBe(0)
  })

  it('membawa stok minimum barang ke perangkat', async () => {
    await pullItems(respond({ server_time: '2026-12-09T10:00:00Z', items: [apiItem({ id: 9, min_stock: 24 })] }))
    expect((await db.items.get(9))?.minStock).toBe(24)
  })
})
