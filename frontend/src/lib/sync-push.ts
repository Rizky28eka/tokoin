import { ApiError, apiPost } from './api'
import { db, type OutboxRow, type SaleRecord } from './db'

export const BATCH_SIZE = 50

interface OpResult {
  id: string
  status: 'acknowledged' | 'duplicate' | 'rejected'
  errors?: string[]
}

export interface PushSummary {
  acknowledged: number
  rejected: number
  /** true bila jaringan/server gagal; baris tetap antre dan dicoba lagi nanti */
  failed: boolean
}

/** Bentuk yang diterima `POST /api/sync` (lihat SaleIngestor di server). */
export function toServerPayload(s: SaleRecord) {
  return {
    receipt_no: s.receiptNo,
    created_at: s.createdAt,
    cashier_id: s.cashierId,
    device_code: s.deviceCode,
    customer_group_id: s.customerGroupId,
    subtotal: s.subtotal,
    line_discounts: s.lineDiscounts,
    cart_discount: s.cartDiscount,
    rounding: s.rounding,
    total: s.total,
    lines: s.lines,
    payments: s.payments,
  }
}

let running = false

/**
 * Kirim antrean ke server. Kunci idempotensi = id penjualan, jadi mengirim ulang (mis. setelah aplikasi
 * mati saat status `sent`) tidak pernah mencatat dua kali. Gagal jaringan: baris tetap antre.
 * 401 (perangkat dicabut) dilempar ke pemanggil dan tidak ada data yang hilang.
 */
export async function pushOutbox(fetchImpl?: typeof fetch): Promise<PushSummary> {
  const summary: PushSummary = { acknowledged: 0, rejected: 0, failed: false }
  if (running) return summary
  running = true
  try {
    for (;;) {
      const batch = await db.outbox
        .where('status')
        .anyOf('queued', 'sent')
        .limit(BATCH_SIZE)
        .toArray()
      if (batch.length === 0) return summary

      await db.outbox.bulkPut(batch.map((r): OutboxRow => ({ ...r, status: 'sent', attempts: r.attempts + 1 })))

      let results: OpResult[]
      try {
        const res = await apiPost<{ results: OpResult[] }>(
          '/sync',
          { operations: batch.map((r) => ({ id: r.id, type: r.type, payload: toServerPayload(r.payload) })) },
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
      const unanswered: OutboxRow[] = []
      for (const row of batch) {
        const r = byId.get(row.id)
        if (!r) unanswered.push(row)
        else if (r.status === 'rejected') {
          await db.outbox.update(row.id, { status: 'rejected', lastError: (r.errors ?? ['Ditolak server']).join('; ') })
          summary.rejected++
        } else {
          await db.outbox.update(row.id, { status: 'acknowledged', lastError: null })
          summary.acknowledged++
        }
      }
      if (unanswered.length) {
        await requeue(unanswered, 'Server tidak menjawab operasi ini')
        summary.failed = true
        return summary
      }
    }
  } finally {
    running = false
  }
}

async function requeue(rows: OutboxRow[], error: string): Promise<void> {
  await db.outbox.bulkPut(rows.map((r): OutboxRow => ({ ...r, status: 'queued', attempts: r.attempts + 1, lastError: error })))
}
