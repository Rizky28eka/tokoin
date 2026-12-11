import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it } from 'vitest'
import { calculateCart } from './cart'
import { db } from './db'
import { finalizeSale } from './sales'
import { addMovement, closeShift, currentShift, openShift, resumeShift, type ServerShift } from './shifts'

const T = (h: number, m = 0) => new Date(Date.UTC(2026, 11, 9, h, m))

beforeEach(async () => {
  for (const t of [db.shifts, db.movements, db.outbox, db.sales, db.carts, db.meta, db.items]) await t.clear()
})

async function sell(userId: number, now: Date, id: string) {
  const item = { id: 1, name: 'Mie', baseUnitId: 1, price: 3500, conversions: [], priceTiers: [] }
  await db.carts.put({ id, status: 'active', label: '', customerGroupId: null, lines: [{ itemId: 1, unitId: 1, qty: 2 }], updatedAt: 0 })
  const result = calculateCart({ lines: [{ item, unitId: 1, qty: 2 }] })
  return finalizeSale({
    cartId: id, result, payments: [{ method: 'cash', amount: 7000, tendered: 7000, change: 0 }], lineNames: { 1: 'Mie' },
    customerGroupId: null, deviceCode: 'K1', cashierId: userId, cashierName: 'Sari', now,
  })
}

describe('buka shift', () => {
  it('mencatat modal awal dan mengantre operasi buka shift dengan id yang sama', async () => {
    const s = await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 100000, now: T(2) })
    expect(s).toMatchObject({ status: 'open', openingFloat: 100000, userId: 5, closedAt: null })
    const row = await db.outbox.get(s.id)
    expect(row).toMatchObject({ type: 'shift_open', status: 'queued', createdAt: T(2).toISOString() })
    expect((await currentShift(5))?.id).toBe(s.id)
  })
  it('menolak modal negatif atau pecahan', async () => {
    await expect(openShift({ userId: 5, deviceCode: 'K1', openingFloat: -1 })).rejects.toThrow(RangeError)
    await expect(openShift({ userId: 5, deviceCode: 'K1', openingFloat: 10.5 })).rejects.toThrow(RangeError)
    expect(await db.shifts.count()).toBe(0)
  })
  it('modal nol sah (laci kosong)', async () => {
    expect((await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })).openingFloat).toBe(0)
  })
  it('satu kasir hanya boleh punya satu shift terbuka, kasir lain tidak terpengaruh', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })
    await expect(openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })).rejects.toThrow('masih terbuka')
    await expect(openShift({ userId: 6, deviceCode: 'K1', openingFloat: 0 })).resolves.toBeTruthy()
    expect(await db.shifts.count()).toBe(2)
    expect(await db.outbox.count()).toBe(2)
  })
})

describe('kas masuk dan keluar', () => {
  it('mencatat dengan alasan dan mengantre', async () => {
    const s = await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    const m = await addMovement({ userId: 5, type: 'out', amount: 5000, reason: '  bayar kurir  ', now: T(3) })
    expect(m).toMatchObject({ shiftId: s.id, type: 'out', amount: 5000, reason: 'bayar kurir' })
    expect((await db.outbox.get(m.id))?.type).toBe('cash_movement')
  })
  it('alasan wajib; jumlah harus bulat positif', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })
    await expect(addMovement({ userId: 5, type: 'out', amount: 100, reason: '' })).rejects.toThrow('Alasan wajib')
    await expect(addMovement({ userId: 5, type: 'out', amount: 100, reason: '   ' })).rejects.toThrow('Alasan wajib')
    await expect(addMovement({ userId: 5, type: 'in', amount: 0, reason: 'x' })).rejects.toThrow(RangeError)
    await expect(addMovement({ userId: 5, type: 'in', amount: 1.5, reason: 'x' })).rejects.toThrow(RangeError)
    await expect(addMovement({ userId: 5, type: 'in', amount: 100, reason: 'x'.repeat(201) })).rejects.toThrow('terlalu panjang')
    expect(await db.movements.count()).toBe(0)
  })
  it('tanpa shift terbuka: ditolak', async () => {
    await expect(addMovement({ userId: 5, type: 'in', amount: 100, reason: 'x' })).rejects.toThrow('Shift belum dibuka')
  })
})

describe('tutup shift (hitungan buta)', () => {
  it('mengantre penutupan dengan hitungan uang dan jumlah penjualan/kas untuk rekonsiliasi', async () => {
    const s = await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 100000, now: T(2) })
    await sell(5, T(3), 'c1')
    await sell(5, T(4), 'c2')
    await addMovement({ userId: 5, type: 'out', amount: 5000, reason: 'kurir', now: T(5) })

    const r = await closeShift({ userId: 5, countedCash: 209000, now: T(10) })

    expect(r).toEqual({ salesCount: 2, movementsCount: 1, returnsCount: 0, voidsCount: 0 })
    const close = await db.outbox.get(`close-${s.id}`)
    expect(close).toMatchObject({ type: 'shift_close', status: 'queued', createdAt: T(10).toISOString() })
    expect(close?.type === 'shift_close' && close.payload).toMatchObject({ shiftId: s.id, countedCash: 209000, salesCount: 2, movementsCount: 1, cashierId: 5 })
    expect(await db.shifts.get(s.id)).toMatchObject({ status: 'closed', countedCash: 209000 })
  })
  it('BUTA: hasilnya tidak membuka jumlah yang seharusnya ada maupun selisih', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 100000 })
    await sell(5, T(3), 'c1')
    const r = await closeShift({ userId: 5, countedCash: 1 })
    expect(Object.keys(r).sort()).toEqual(['movementsCount', 'returnsCount', 'salesCount', 'voidsCount'])
    const row = (await db.outbox.toArray()).find((o) => o.type === 'shift_close')!
    expect(JSON.stringify(row.payload)).not.toMatch(/expected|variance|selisih/i)
  })
  it('hitungan harus bulat ≥ 0; tanpa shift terbuka ditolak', async () => {
    await expect(closeShift({ userId: 5, countedCash: 0 })).rejects.toThrow('Tidak ada shift')
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })
    await expect(closeShift({ userId: 5, countedCash: -1 })).rejects.toThrow(RangeError)
    await expect(closeShift({ userId: 5, countedCash: 10.5 })).rejects.toThrow(RangeError)
    expect((await currentShift(5))?.status).toBe('open')
  })
  it('terkunci setelah ditutup: tidak bisa menjual, mencatat kas, atau menutup lagi', async () => {
    await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    await closeShift({ userId: 5, countedCash: 0, now: T(10) })

    await expect(sell(5, T(11), 'c1')).rejects.toThrow('Shift belum dibuka')
    await expect(addMovement({ userId: 5, type: 'in', amount: 100, reason: 'x' })).rejects.toThrow('Shift belum dibuka')
    await expect(closeShift({ userId: 5, countedCash: 0 })).rejects.toThrow('Tidak ada shift')
    expect(await db.sales.count()).toBe(0)
  })
  it('shift baru bisa dibuka setelah yang lama ditutup, dan penjualan masuk ke shift yang baru', async () => {
    const a = await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(2) })
    await sell(5, T(3), 'c1')
    await closeShift({ userId: 5, countedCash: 7000, now: T(10) })
    const b = await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0, now: T(12) })
    const s2 = await sell(5, T(13), 'c2')
    expect(b.id).not.toBe(a.id)
    expect(s2.shiftId).toBe(b.id)
    expect((await db.sales.toArray()).map((s) => s.shiftId).sort()).toEqual([a.id, b.id].sort())
  })
})

describe('penjualan wajib punya shift', () => {
  it('tanpa shift terbuka: ditolak sebelum menyentuh basis data, nomor struk tidak terpakai', async () => {
    await expect(sell(5, T(3), 'c1')).rejects.toThrow('Shift belum dibuka')
    expect(await db.sales.count()).toBe(0)
    expect(await db.meta.get('seq:K1:20261209')).toBeUndefined()
    expect(await db.carts.get('c1')).toBeDefined()
  })
  it('penjualan mencatat shift kasirnya sendiri, bukan shift kasir lain', async () => {
    const a = await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })
    const b = await openShift({ userId: 6, deviceCode: 'K1', openingFloat: 0 })
    expect((await sell(5, T(3), 'c1')).shiftId).toBe(a.id)
    expect((await sell(6, T(3), 'c2')).shiftId).toBe(b.id)
    await expect(sell(7, T(3), 'c3')).rejects.toThrow('Shift belum dibuka')
  })
})

describe('melanjutkan shift yang masih terbuka di server', () => {
  const server: ServerShift = {
    id: 'srv-1', device_code: 'K1', opened_at: T(2).toISOString(), opening_float: 100000,
    sales_count: 3, movements_count: 1, returns_count: 1, voids_count: 0,
  }

  it('pemasangan baru: shift dilanjutkan tanpa mengantre buka shift lagi', async () => {
    await resumeShift(server, 5, 'K1')
    expect(await currentShift(5)).toMatchObject({ id: 'srv-1', openingFloat: 100000, openedAt: T(2).toISOString(), status: 'open' })
    expect(await db.outbox.count()).toBe(0)
    expect((await sell(5, T(3), 'c1')).shiftId).toBe('srv-1')
  })
  it('hitungan saat tutup memuat yang sudah diterima server ditambah yang baru', async () => {
    await resumeShift(server, 5, 'K1')
    await sell(5, T(3), 'c1')
    expect(await closeShift({ userId: 5, countedCash: 0, now: T(10) })).toEqual({ salesCount: 4, movementsCount: 1, returnsCount: 1, voidsCount: 0 })
  })
  it('data lokal masih ada: tidak ditimpa, dan shift yang sudah ditutup tetapi belum terkirim tidak dibuka lagi', async () => {
    const s = await openShift({ userId: 5, deviceCode: 'K1', openingFloat: 100000, now: T(2) })
    await sell(5, T(3), 'c1')
    await closeShift({ userId: 5, countedCash: 107000, now: T(10) })
    await resumeShift({ ...server, id: s.id }, 5, 'K1')
    expect(await currentShift(5)).toBeUndefined()
    expect(await db.shifts.count()).toBe(1)
  })
  it('shift terbuka di perangkat lain: tidak dilanjutkan dan buka shift ditolak dengan menyebut perangkatnya', async () => {
    await resumeShift({ ...server, device_code: 'K2' }, 5, 'K1')
    expect(await currentShift(5)).toBeUndefined()
    await expect(openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })).rejects.toThrow('perangkat K2')
    expect(await db.outbox.count()).toBe(0)
  })
  it('setelah ditutup di perangkat lain, masuk lagi membuka blokirnya', async () => {
    await resumeShift({ ...server, device_code: 'K2' }, 5, 'K1')
    await resumeShift(null, 5, 'K1')
    await expect(openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })).resolves.toBeTruthy()
  })
  it('server lama tanpa open_shift: tidak mengubah apa pun', async () => {
    await resumeShift({ ...server, device_code: 'K2' }, 5, 'K1')
    await resumeShift(undefined, 5, 'K1')
    await expect(openShift({ userId: 5, deviceCode: 'K1', openingFloat: 0 })).rejects.toThrow('perangkat K2')
  })
})
