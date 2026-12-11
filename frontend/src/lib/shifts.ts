import { db, type MovementRow, type OutboxRow, type ShiftRow } from './db'

const isWhole = (n: number) => Number.isInteger(n)

/** Shift yang sedang terbuka milik kasir ini di perangkat ini. */
export function currentShift(userId: number): Promise<ShiftRow | undefined> {
  return db.shifts.where('userId').equals(userId).and((s) => s.status === 'open').first()
}

/** Shift kasir yang masih terbuka menurut server, dikirim saat masuk. */
export interface ServerShift {
  id: string
  device_code: string
  opened_at: string
  opening_float: number
  sales_count: number
  movements_count: number
  returns_count: number
  voids_count: number
}

const elsewhereKey = (userId: number) => `shiftElsewhere:${userId}`

/**
 * Samakan perangkat dengan shift terbuka di server. Shift milik perangkat ini yang catatan lokalnya hilang
 * dibuat ulang (tanpa antrean buka shift). Catatan lokal yang masih ada tidak pernah ditimpa: ia bisa sudah ditutup
 * dan penutupannya belum terkirim. Shift di perangkat lain tidak bisa dilanjutkan di sini (server menolaknya).
 * `undefined` = server tidak mengirim apa-apa; `null` = tidak ada shift terbuka.
 */
export async function resumeShift(server: ServerShift | null | undefined, userId: number, deviceCode: string): Promise<void> {
  if (server === undefined) return
  await db.transaction('rw', db.shifts, db.meta, async () => {
    await db.meta.delete(elsewhereKey(userId))
    if (!server) return
    if (server.device_code !== deviceCode) {
      await db.meta.put({ key: elsewhereKey(userId), value: server.device_code })
      return
    }
    if ((await db.shifts.get(server.id)) || (await currentShift(userId))) return
    await db.shifts.add({
      id: server.id, userId, deviceCode, openedAt: new Date(server.opened_at).toISOString(), openingFloat: server.opening_float,
      closedAt: null, countedCash: null, status: 'open',
      resumed: {
        salesCount: server.sales_count, movementsCount: server.movements_count,
        returnsCount: server.returns_count, voidsCount: server.voids_count,
      },
    })
  })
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

  return db.transaction('rw', db.shifts, db.outbox, db.meta, async () => {
    const elsewhere = await db.meta.get(elsewhereKey(input.userId))
    if (elsewhere) {
      throw new RangeError(`Shift Anda masih terbuka di perangkat ${elsewhere.value}. Tutup di sana, lalu keluar dan masuk lagi di sini.`)
    }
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
    const before = shift.resumed ?? { salesCount: 0, movementsCount: 0, returnsCount: 0, voidsCount: 0 }
    const salesCount = before.salesCount + (await db.sales.where('shiftId').equals(shift.id).count())
    const movementsCount = before.movementsCount + (await db.movements.where('shiftId').equals(shift.id).count())
    const returnsCount = before.returnsCount + (await db.returns.where('shiftId').equals(shift.id).count())
    const voidsCount = before.voidsCount + (await db.voids.where('shiftId').equals(shift.id).count())

    await db.shifts.update(shift.id, { status: 'closed', closedAt: at, countedCash: input.countedCash })
    const row: OutboxRow = {
      id: `close-${shift.id}`, type: 'shift_close', status: 'queued', attempts: 0, lastError: null, createdAt: at,
      payload: { shiftId: shift.id, closedAt: at, countedCash: input.countedCash, salesCount, movementsCount, returnsCount, voidsCount, cashierId: input.userId },
    }
    await db.outbox.add(row)
    return { salesCount, movementsCount, returnsCount, voidsCount }
  })
}
