import { ApiError, apiPost } from './api'
import { db, type OutboxRow, type SaleRecord } from './db'

export const BATCH_SIZE = 50

interface OpResult {
  id: string
  status: 'acknowledged' | 'duplicate' | 'rejected' | 'retry'
  errors?: string[]
}

export interface PushSummary {
  acknowledged: number
  rejected: number
  /** true bila jaringan/server gagal atau server minta coba lagi; baris tetap antre */
  failed: boolean
}

/** Bentuk penjualan yang diterima `POST /api/sync` (lihat SaleIngestor di server). */
export function toServerPayload(s: SaleRecord) {
  return {
    shift_id: s.shiftId,
    receipt_no: s.receiptNo,
    created_at: s.createdAt,
    cashier_id: s.cashierId,
    device_code: s.deviceCode,
    customer_group_id: s.customerGroupId,
    // hanya dikirim bila ada: penjualan tanpa kasbon tetap berbentuk sama seperti sebelumnya
    ...(s.customerId ? { customer_id: s.customerId } : {}),
    ...(s.creditApprovalToken ? { credit_approval_token: s.creditApprovalToken } : {}),
    subtotal: s.subtotal,
    line_discounts: s.lineDiscounts,
    cart_discount: s.cartDiscount,
    promo_discount: s.promoDiscount ?? 0,
    promos: s.promos ?? [],
    rounding: s.rounding,
    delivery_fee: s.deliveryFee ?? 0,
    order_id: s.orderId ?? null,
    total: s.total,
    lines: s.lines.map((l) => ({ ...l, promoDiscount: l.promoDiscount ?? 0 })),
    payments: s.payments,
  }
}

/** Payload tiap jenis operasi dalam bentuk yang diterima server. */
export function serverPayloadFor(row: OutboxRow): Record<string, unknown> {
  switch (row.type) {
    case 'sale':
      return toServerPayload(row.payload)
    case 'shift_open':
      return {
        opened_at: row.payload.openedAt,
        opening_float: row.payload.openingFloat,
        cashier_id: row.payload.userId,
        device_code: row.payload.deviceCode,
      }
    case 'cash_movement':
      return {
        shift_id: row.payload.shiftId,
        type: row.payload.type,
        amount: row.payload.amount,
        reason: row.payload.reason,
        created_at: row.payload.createdAt,
        cashier_id: row.payload.userId,
      }
    case 'return':
      return {
        shift_id: row.payload.shiftId,
        sale_id: row.payload.saleId,
        return_no: row.payload.returnNo,
        created_at: row.payload.createdAt,
        cashier_id: row.payload.cashierId,
        device_code: row.payload.deviceCode,
        total: row.payload.total,
        lines: row.payload.lines.map((l) => ({ line_index: l.lineIndex, qty: l.qty, amount: l.amount, condition: l.condition })),
        refunds: row.payload.refunds,
      }
    case 'sale_void':
      return {
        sale_id: row.payload.saleId,
        shift_id: row.payload.shiftId,
        created_at: row.payload.createdAt,
        cashier_id: row.payload.cashierId,
        device_code: row.payload.deviceCode,
        reason: row.payload.reason,
        approval_token: row.payload.approvalToken,
      }
    case 'shift_close':
      return {
        shift_id: row.payload.shiftId,
        closed_at: row.payload.closedAt,
        counted_cash: row.payload.countedCash,
        sales_count: row.payload.salesCount,
        movements_count: row.payload.movementsCount,
        returns_count: row.payload.returnsCount,
        voids_count: row.payload.voidsCount,
        cashier_id: row.payload.cashierId,
      }
  }
}

/** Urutan kirim: waktu kejadian; bila sama, buka shift dulu dan tutup shift terakhir. */
const RANK: Record<OutboxRow['type'], number> = { shift_open: 0, cash_movement: 1, sale: 1, return: 1, sale_void: 1, shift_close: 2 }

export function byEventTime(a: OutboxRow, b: OutboxRow): number {
  return a.createdAt.localeCompare(b.createdAt) || RANK[a.type] - RANK[b.type]
}

/** Id shift yang dirujuk operasi ini (null untuk buka shift itu sendiri tidak berlaku). */
function shiftOf(row: OutboxRow): string | null {
  if (row.type === 'sale') return row.payload.shiftId
  if (row.type === 'cash_movement' || row.type === 'shift_close' || row.type === 'return' || row.type === 'sale_void') return row.payload.shiftId
  return null
}

let running = false

/**
 * Kirim antrean ke server menurut urutan waktu kejadian (buka shift harus tiba sebelum penjualannya).
 * Kunci idempotensi = id operasi, jadi mengirim ulang tidak pernah mencatat dua kali. Gagal jaringan: tetap antre.
 * `retry` dari server (shift belum tiba) membuat baris tetap antre. Bila buka shift ditolak, semua operasi
 * yang bergantung padanya ikut ditandai ditolak agar tidak menggantung selamanya.
 * 401 (perangkat dicabut) dilempar ke pemanggil tanpa ada data yang hilang.
 */
export async function pushOutbox(fetchImpl?: typeof fetch): Promise<PushSummary> {
  const summary: PushSummary = { acknowledged: 0, rejected: 0, failed: false }
  if (running) return summary
  running = true
  try {
    for (;;) {
      const pending = await db.outbox.where('status').anyOf('queued', 'sent').toArray()
      const batch = pending.sort(byEventTime).slice(0, BATCH_SIZE)
      if (batch.length === 0) return summary

      await db.outbox.bulkPut(batch.map((r): OutboxRow => ({ ...r, status: 'sent', attempts: r.attempts + 1 })))

      let results: OpResult[]
      try {
        const res = await apiPost<{ results: OpResult[] }>(
          '/sync',
          { operations: batch.map((r) => ({ id: r.id, type: r.type, payload: serverPayloadFor(r) })) },
          fetchImpl,
        )
        if (!Array.isArray(res?.results)) throw new ApiError(502, 'Jawaban server tidak dikenal')
        results = res.results
      } catch (e) {
        await requeue(batch, e instanceof ApiError ? e.message : 'Tidak ada jaringan')
        if (e instanceof ApiError && e.status === 401) throw e
        summary.failed = true
        return summary
      }

      const byId = new Map(results.map((r) => [r.id, r]))
      const again: { row: OutboxRow; why: string }[] = []
      const rejectedShifts = new Set<string>()

      for (const row of batch) {
        const r = byId.get(row.id)
        if (!r) again.push({ row, why: 'Server tidak menjawab operasi ini' })
        else if (r.status === 'retry') again.push({ row, why: (r.errors ?? ['Coba lagi nanti']).join('; ') })
        else if (r.status === 'rejected') {
          await db.outbox.update(row.id, { status: 'rejected', lastError: (r.errors ?? ['Ditolak server']).join('; ') })
          summary.rejected++
          if (row.type === 'shift_open') rejectedShifts.add(row.id)
        } else {
          await db.outbox.update(row.id, { status: 'acknowledged', lastError: null })
          summary.acknowledged++
        }
      }

      // Yang bergantung pada shift ditolak ikut ditolak; jangan dikembalikan ke antrean oleh jalur "coba lagi" di bawah.
      const cascaded = rejectedShifts.size ? await rejectDependents(rejectedShifts) : new Set<string>()
      summary.rejected += cascaded.size
      const retry = again.filter((a) => !cascaded.has(a.row.id))

      if (retry.length) {
        for (const a of retry) await db.outbox.update(a.row.id, { status: 'queued', lastError: a.why })
        summary.failed = true
        return summary
      }
    }
  } finally {
    running = false
  }
}

async function rejectDependents(shiftIds: Set<string>): Promise<Set<string>> {
  const done = new Set<string>()
  const waiting = await db.outbox.where('status').anyOf('queued', 'sent').toArray()
  for (const row of waiting) {
    const sid = shiftOf(row)
    if (sid && shiftIds.has(sid)) {
      await db.outbox.update(row.id, { status: 'rejected', lastError: 'Shift ditolak server, sehingga operasi ini ikut ditolak' })
      done.add(row.id)
    }
  }
  return done
}

async function requeue(rows: OutboxRow[], error: string): Promise<void> {
  await db.outbox.bulkPut(rows.map((r): OutboxRow => ({ ...r, status: 'queued', attempts: r.attempts + 1, lastError: error })))
}
