import { db, type LocalCustomer } from './db'
import { localDate } from './expiry'

/**
 * Kasbon di perangkat. Angka dari server hanya perkiraan (seperti stok): saldo = saldo server pada sinkron terakhir + pengaruh
 * operasi lokal yang BELUM dikonfirmasi server. Penjualan kasbon dari perangkat lain baru terlihat setelah sinkron berikutnya;
 * karena itu server tetap menilai ulang dan menandai pelanggaran (lihat CreditPolicy di backend).
 */

/** Pengaruh operasi lokal yang belum dikonfirmasi ke saldo tiap pelanggan: kasbon menambah; void dan retur lewat kasbon mengurangi. */
export async function pendingCustomerDelta(): Promise<Map<number, number>> {
  const delta = new Map<number, number>()
  const add = (id: number, n: number) => delta.set(id, (delta.get(id) ?? 0) + n)
  const kasbonOf = (payments: { method: string; amount: number }[]) => payments.filter((p) => p.method === 'kasbon').reduce((s, p) => s + p.amount, 0)

  const pending = await db.outbox.where('status').anyOf('queued', 'sent').toArray()
  for (const row of pending) {
    if (row.type === 'sale') {
      if (row.payload.customerId) add(row.payload.customerId, kasbonOf(row.payload.payments))
    } else if (row.type === 'sale_void') {
      const sale = await db.sales.get(row.payload.saleId)
      if (sale?.customerId) add(sale.customerId, -kasbonOf(sale.payments))
    } else if (row.type === 'return') {
      const sale = await db.sales.get(row.payload.saleId)
      const refund = row.payload.refunds.filter((r) => r.method === 'kasbon').reduce((s, r) => s + r.amount, 0)
      if (sale?.customerId && refund > 0) add(sale.customerId, -refund)
    }
  }
  return delta
}

export interface CustomerView {
  balance: number
  /** sisa kasbon yang boleh diambil tanpa persetujuan */
  available: number
}

export function viewCustomer(c: Pick<LocalCustomer, 'id' | 'balance' | 'creditLimit'>, delta: Map<number, number>): CustomerView {
  const balance = c.balance + (delta.get(c.id) ?? 0)
  return { balance, available: Math.max(0, c.creditLimit - balance) }
}

export type CreditProblem = 'over_limit' | 'overdue' | 'inactive'

export interface CreditCheck {
  /** boleh langsung tanpa persetujuan */
  ok: boolean
  /** bila tidak ok: pelanggan tidak aktif tidak bisa disetujui; selain itu bisa dengan persetujuan PIN Owner/Manager */
  approvable: boolean
  problems: CreditProblem[]
  messages: string[]
}

/** Menunggak = ada utang terbuka yang jatuh temponya SEBELUM hari ini (jatuh tempo hari ini belum menunggak), menurut jam perangkat. */
export function isOverdue(c: Pick<LocalCustomer, 'oldestDue'>, today: string = localDate()): boolean {
  return c.oldestDue != null && c.oldestDue < today
}

/**
 * Perangkat memeriksa batas dan tunggakan memakai angka sinkron terakhir. Persis di batas masih boleh; lebih satu rupiah butuh
 * persetujuan.
 */
export function creditCheck(
  c: LocalCustomer,
  amount: number,
  delta: Map<number, number>,
  rupiah: (n: number) => string,
  today: string = localDate(),
): CreditCheck {
  const problems: CreditProblem[] = []
  const messages: string[] = []
  if (!c.isActive) {
    return { ok: false, approvable: false, problems: ['inactive'], messages: ['Pelanggan ini tidak aktif.'] }
  }
  const v = viewCustomer(c, delta)
  if (v.balance + amount > c.creditLimit) {
    problems.push('over_limit')
    messages.push(
      c.creditLimit > 0
        ? `Melebihi batas kasbon: utang ${rupiah(v.balance)} + ${rupiah(amount)} lebih dari batas ${rupiah(c.creditLimit)}.`
        : 'Pelanggan ini belum diberi batas kasbon.',
    )
  }
  if (isOverdue(c, today)) {
    problems.push('overdue')
    messages.push(`Pelanggan menunggak: ada utang yang jatuh tempo ${c.oldestDue}${c.overdue > 0 ? ` (${rupiah(c.overdue)} saat sinkron terakhir)` : ''}.`)
  }
  return { ok: problems.length === 0, approvable: true, problems, messages }
}
