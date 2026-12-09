import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from './api'
import { db } from './db'
import { CUSTOMER_CURSOR_OVERLAP_MS, pullCustomers } from './sync-customers'

const api = (over: Record<string, unknown> = {}) => ({
  id: 1, name: 'Bu Sari', phone: '628123456789', is_active: true, balance: 20000, credit_limit: 100000, overdue: 0, oldest_due: '2026-12-16', ...over,
})
const respond = (body: unknown) => vi.fn(async () => new Response(JSON.stringify(body), { status: 200 })) as unknown as typeof fetch

beforeEach(async () => {
  await db.customers.clear()
  await db.meta.clear()
  setSession({ token: 't', deviceKey: 'k' })
})

describe('pullCustomers', () => {
  it('menyimpan pelanggan dengan batas, jatuh tempo terdekat, dan nama huruf kecil', async () => {
    await pullCustomers(respond({ server_time: '2026-12-09T10:00:00Z', data: [api()] }))

    expect(await db.customers.get(1)).toEqual({
      id: 1, name: 'Bu Sari', nameLower: 'bu sari', phone: '628123456789', isActive: true, balance: 20000, creditLimit: 100000, overdue: 0, oldestDue: '2026-12-16',
    })
  })

  it('sinkron berikutnya memakai kursor bertumpang tindih dan memperbarui saldo tanpa menggandakan', async () => {
    await pullCustomers(respond({ server_time: '2026-12-09T10:00:00Z', data: [api()] }))
    const cursor = (await db.meta.get('customers_cursor'))!.value
    expect(cursor).toBe(new Date(new Date('2026-12-09T10:00:00Z').getTime() - CUSTOMER_CURSOR_OVERLAP_MS).toISOString())

    const f = respond({ server_time: '2026-12-09T11:00:00Z', data: [api({ balance: 5000 })] })
    await pullCustomers(f)

    expect((f as unknown as ReturnType<typeof vi.fn>).mock.calls[0][0]).toContain(`updated_since=${encodeURIComponent(cursor)}`)
    expect(await db.customers.count()).toBe(1)
    expect((await db.customers.get(1))?.balance).toBe(5000)
  })

  it('jaringan gagal membiarkan data lokal utuh', async () => {
    await pullCustomers(respond({ server_time: '2026-12-09T10:00:00Z', data: [api()] }))
    const down = vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch

    await expect(pullCustomers(down)).rejects.toBeTruthy()

    expect(await db.customers.count()).toBe(1)
  })
})
