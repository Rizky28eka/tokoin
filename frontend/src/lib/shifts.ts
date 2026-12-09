import { db, type MovementRow, type OutboxRow, type ShiftRow } from './db'

const isWhole = (n: number) => Number.isInteger(n)

/** Shift yang sedang terbuka milik kasir ini di perangkat ini. */
export function currentShift(userId: number): Promise<ShiftRow | undefined> {
  return db.shifts.where('userId').equals(userId).and((s) => s.status === 'open').first()
}

export interface OpenInput {
  userId: number
  deviceCode: string
  openingFloat: number
  now?: Date
}

/** Buka shift dengan modal awal. Satu kasir hanya boleh punya satu shift terbuka. */
export async function openShift(input: OpenInput): Promise<ShiftRow> {
  if (!isWhole(input.openingFloat) || input.openingFloat < 0) throw new RangeError('Modal awal harus bilangan bulat ≥ 0')
  const at = (input.now ?? new Date()).toISOString()

  return db.transaction('rw', db.shifts, db.outbox, async () => {
    if (await currentShift(input.userId)) throw new RangeError('Shift masih terbuka. Tutup dulu sebelum membuka yang baru.')
    const shift: ShiftRow = {
      id: crypto.randomUUID(), userId: input.userId, deviceCode: input.deviceCode,
      openedAt: at, openingFloat: input.openingFloat, closedAt: null, countedCash: null, status: 'open',
    }
    await db.shifts.add(shift)
    await db.outbox.add({ id: shift.id, type: 'shift_open', status: 'queued', attempts: 0, lastError: null, createdAt: at, payload: shift })
    return shift
  })
}

export interface MovementInput {
  userId: number
  type: 'in' | 'out'
  amount: number
  reason: string
  now?: Date
}

/** Kas masuk/keluar dari laci, mis. membayar kurir. Alasan wajib. Hanya saat shift terbuka. */
export async function addMovement(input: MovementInput): Promise<MovementRow> {
  if (!isWhole(input.amount) || input.amount <= 0) throw new RangeError('Jumlah harus bilangan bulat lebih dari nol')
  const reason = input.reason.trim()
  if (!reason) throw new RangeError('Alasan wajib diisi')
  if (reason.length > 200) throw new RangeError('Alasan terlalu panjang (maksimal 200 huruf)')
  const at = (input.now ?? new Date()).toISOString()

  return db.transaction('rw', db.shifts, db.movements, db.outbox, async () => {
    const shift = await currentShift(input.userId)
    if (!shift) throw new RangeError('Shift belum dibuka')
    const m: MovementRow = {
      id: crypto.randomUUID(), shiftId: shift.id, userId: input.userId, type: input.type,
      amount: input.amount, reason, createdAt: at,
    }
    await db.movements.add(m)
    await db.outbox.add({ id: m.id, type: 'cash_movement', status: 'queued', attempts: 0, lastError: null, createdAt: at, payload: m })
    return m
  })
}

/**
 * Tutup shift dengan hitungan uang di laci. Hitungan BUTA: fungsi ini sengaja tidak mengembalikan jumlah yang
 * seharusnya ada maupun selisihnya; selisih dihitung server dan hanya dilihat Owner dan Manager.
 * Setelah ditutup, shift terkunci: tidak bisa lagi dipakai untuk menjual atau mencatat kas.
 */
export async function closeShift(input: { userId: number; countedCash: number; now?: Date }): Promise<{ salesCount: number; movementsCount: number; returnsCount: number; voidsCount: number }> {
  if (!isWhole(input.countedCash) || input.countedCash < 0) throw new RangeError('Hitungan uang harus bilangan bulat ≥ 0')
  const at = (input.now ?? new Date()).toISOString()

  return db.transaction('rw', [db.shifts, db.sales, db.movements, db.returns, db.voids, db.outbox], async () => {
    const shift = await currentShift(input.userId)
    if (!shift) throw new RangeError('Tidak ada shift yang terbuka')
    const salesCount = await db.sales.where('shiftId').equals(shift.id).count()
    const movementsCount = await db.movements.where('shiftId').equals(shift.id).count()
    const returnsCount = await db.returns.where('shiftId').equals(shift.id).count()
    const voidsCount = await db.voids.where('shiftId').equals(shift.id).count()

    await db.shifts.update(shift.id, { status: 'closed', closedAt: at, countedCash: input.countedCash })
    const row: OutboxRow = {
      id: `close-${shift.id}`, type: 'shift_close', status: 'queued', attempts: 0, lastError: null, createdAt: at,
      payload: { shiftId: shift.id, closedAt: at, countedCash: input.countedCash, salesCount, movementsCount, returnsCount, voidsCount, cashierId: input.userId },
    }
    await db.outbox.add(row)
    return { salesCount, movementsCount, returnsCount, voidsCount }
  })
}
