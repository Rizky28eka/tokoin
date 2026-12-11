import 'fake-indexeddb/auto'
import Dexie from 'dexie'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, apiGet, setRevokedHandler, setSession } from './api'
import { activeDb, db, type SaleRecord } from './db'
import { enterWithPin, hasVault, lock, resetLocal, wipeAll } from './vault-session'

const ITER = 1000
const sale = (id: string, cashierId: number): SaleRecord => ({
  id, receiptNo: `TKN-A1-20261209-${id}`, shiftId: 'sh', createdAt: '2026-12-09T03:00:00.000Z', cashierId, cashierName: 'Rahasia', deviceCode: 'A1', customerGroupId: null,
  lines: [], subtotal: 1, lineDiscounts: 0, cartDiscount: 0, rounding: 0, total: 1, payments: [], status: 'completed',
})
const dbNames = async () => (await Dexie.getDatabaseNames()).sort()

beforeEach(async () => {
  lock()
  localStorage.clear()
  for (const n of await Dexie.getDatabaseNames()) await Dexie.delete(n)
  lock()
})

describe('masuk dengan PIN', () => {
  it('masuk pertama membuat brankas dan basis data terenkripsi milik pengguna; masuk berikutnya membukanya', async () => {
    expect(hasVault(5)).toBe(false)
    expect(await enterWithPin(5, '123456', { iter: ITER })).toBe('created')
    expect(hasVault(5)).toBe(true)
    await db.sales.add(sale('0001', 5))
    expect(activeDb().name).toBe('tokoin-u5')

    lock()
    expect(await db.sales.count()).toBe(0) // basis data bawaan yang kosong; data pengguna tidak terlihat saat terkunci
    expect(await enterWithPin(5, '123456')).toBe('unlocked')
    expect((await db.sales.get('0001'))?.cashierName).toBe('Rahasia')
  })

  it('membuat brankas pertama membuang basis data lama yang tidak terenkripsi', async () => {
    await db.sales.add(sale('lama', 5)) // basis data bawaan, teks biasa
    expect(await dbNames()).toContain('tokoin')

    await enterWithPin(5, '123456', { iter: ITER })

    expect(await dbNames()).not.toContain('tokoin')
    expect(await db.sales.count()).toBe(0)
  })

  it('PIN salah tidak membuka apa pun dan tidak mengubah basis data aktif', async () => {
    await enterWithPin(5, '123456', { iter: ITER })
    await db.sales.add(sale('0001', 5))
    lock()

    expect(await enterWithPin(5, '654321')).toBe('wrong-pin')
    expect(activeDb().name).toBe('tokoin')
    expect(await enterWithPin(5, '123456')).toBe('unlocked')
    expect(await db.sales.count()).toBe(1)
  })

  it('tiap pengguna punya basis data dan PIN sendiri, tidak saling melihat', async () => {
    await enterWithPin(5, '111111', { iter: ITER })
    await db.sales.add(sale('0001', 5))
    lock()
    await enterWithPin(6, '222222', { iter: ITER })
    expect(await db.sales.count()).toBe(0)
    await db.sales.add(sale('0002', 6))
    lock()

    expect(await enterWithPin(5, '222222')).toBe('wrong-pin')
    await enterWithPin(5, '111111')
    expect((await db.sales.toArray()).map((s) => s.id)).toEqual(['0001'])
    expect(await dbNames()).toEqual(expect.arrayContaining(['tokoin-u5', 'tokoin-u6']))
  })
})

describe('lupa PIN / PIN diganti', () => {
  it('resetLocal membuang data dan catatan kunci pengguna itu saja; masuk berikutnya mulai dari kosong', async () => {
    await enterWithPin(5, '111111', { iter: ITER })
    await db.sales.add(sale('0001', 5))
    lock()
    await enterWithPin(6, '222222', { iter: ITER })
    await db.sales.add(sale('0002', 6))
    lock()

    await resetLocal(5)

    expect(hasVault(5)).toBe(false)
    expect(await dbNames()).not.toContain('tokoin-u5')
    expect(hasVault(6)).toBe(true)
    expect(await enterWithPin(5, '999999', { iter: ITER })).toBe('created')
    expect(await db.sales.count()).toBe(0)
    lock()
    await enterWithPin(6, '222222')
    expect(await db.sales.count()).toBe(1)
  })
})

describe('perangkat dicabut', () => {
  it('wipeAll menghapus semua basis data pengguna, catatan kunci, dan sesi', async () => {
    for (const [id, pin] of [[5, '111111'], [6, '222222']] as const) {
      await enterWithPin(id, pin, { iter: ITER })
      await db.sales.add(sale(`000${id}`, id))
      lock()
    }
    localStorage.setItem('tokoin.session', '{"token":"x"}')
    localStorage.setItem('tokoin.deviceKey', 'kunci')

    await wipeAll()

    expect(hasVault(5) || hasVault(6)).toBe(false)
    expect(localStorage.getItem('tokoin.session')).toBeNull()
    expect(localStorage.getItem('tokoin.deviceKey')).toBeNull()
    expect((await dbNames()).filter((n) => n.startsWith('tokoin-u'))).toEqual([])
    expect(await db.sales.count()).toBe(0)
  })

  it('wipeAll juga bekerja saat pengguna sedang masuk (basis data aktif milik pengguna)', async () => {
    await enterWithPin(5, '111111', { iter: ITER })
    await db.sales.add(sale('0001', 5))
    await wipeAll()
    expect(activeDb().name).toBe('tokoin')
    expect((await dbNames()).filter((n) => n.startsWith('tokoin-u'))).toEqual([])
  })

  const reply = (status: number, body: unknown) => vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch

  it('jawaban 401 dengan kode device_revoked memicu penanganan pencabutan; token habis biasa tidak', async () => {
    setSession({ token: 't', deviceKey: 'k' })
    const handler = vi.fn()
    setRevokedHandler(handler)

    await expect(apiGet('/me', reply(401, { message: 'Unauthenticated.', code: 'unauthenticated' }))).rejects.toBeInstanceOf(ApiError)
    expect(handler).not.toHaveBeenCalled()
    await expect(apiGet('/me', reply(403, { message: 'x', code: 'device_revoked' }))).rejects.toBeInstanceOf(ApiError)
    expect(handler).not.toHaveBeenCalled()

    await expect(apiGet('/me', reply(401, { message: 'Perangkat ini sudah dicabut.', code: 'device_revoked' }))).rejects.toMatchObject({ status: 401, code: 'device_revoked' })
    expect(handler).toHaveBeenCalledTimes(1)
    setRevokedHandler(null)
  })
})
