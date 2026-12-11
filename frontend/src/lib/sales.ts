import type { CartResult } from './cart'
import { counterFloor, rememberCounter } from './device-counter'
import { db, type OutboxRow, type SaleRecord } from './db'
import { recordsAreConsistent, type PaymentRecord } from './payments'

const DEVICE_CODE = /^[A-Z0-9]{1,8}$/

/** TKN-{perangkat}-{YYYYMMDD}-{urut 4 digit}, mis. TKN-A3-20261209-0007. Tanggal memakai jam perangkat. */
export function formatReceiptNo(deviceCode: string, date: Date, seq: number): string {
  if (!DEVICE_CODE.test(deviceCode)) throw new RangeError(`Kode perangkat tidak valid: ${deviceCode}`)
  const ymd = `${date.getFullYear()}${String(date.getMonth() + 1).padStart(2, '0')}${String(date.getDate()).padStart(2, '0')}`
  return `TKN-${deviceCode}-${ymd}-${String(seq).padStart(4, '0')}`
}

export interface FinalizeInput {
  /** id keranjang aktif; keranjang itu dihapus dalam transaksi yang sama */
  cartId: string
  result: CartResult
  /** hasil settle(); harus lunas persis sebesar total */
  payments: PaymentRecord[]
  lineNames: Record<number, string>
  customerGroupId: number | null
  orderId?: number | null
  /** wajib bila ada pembayaran kasbon */
  customerId?: number | null
  customerName?: string | null
  creditApprovalToken?: string | null
  deviceCode: string
  cashierId: number
  cashierName: string
  now?: Date
  /** hanya untuk tes: paksa id penjualan */
  id?: string
}

/**
 * Simpan penjualan, ambil nomor struk berikutnya, antre untuk sinkron, dan hapus keranjang
 * dalam SATU transaksi. Bila salah satu gagal, semuanya batal: nomor tidak terpakai, keranjang utuh.
 * Bila keranjang sudah tidak ada (ketukan ganda), tidak ada penjualan kedua.
 */
export async function finalizeSale(input: FinalizeInput): Promise<SaleRecord> {
  const now = input.now ?? new Date()
  if (input.result.lines.length === 0) throw new RangeError('Keranjang kosong')
  if (!recordsAreConsistent(input.result.total, input.payments)) {
    throw new RangeError('Pembayaran belum lunas atau tidak konsisten dengan total')
  }
  if (input.payments.some((p) => p.method === 'kasbon') && !input.customerId) {
    throw new RangeError('Kasbon wajib memilih pelanggan')
  }

  let used: { key: string; seq: number } | null = null
  const saved = await db.transaction('rw', db.sales, db.outbox, db.meta, db.carts, db.shifts, async () => {
    if (!(await db.carts.get(input.cartId))) throw new RangeError('Keranjang sudah diselesaikan')

    const shift = await db.shifts.where('userId').equals(input.cashierId).and((x) => x.status === 'open').first()
    if (!shift) throw new RangeError('Shift belum dibuka. Buka shift sebelum berjualan.')

    const ymd = formatReceiptNo(input.deviceCode, now, 0).split('-')[2]
    const counterKey = `seq:${input.deviceCode}:${ymd}`
    const seq = Math.max(Number((await db.meta.get(counterKey))?.value ?? 0), counterFloor(counterKey)) + 1
    used = { key: counterKey, seq }
    await db.meta.put({ key: counterKey, value: String(seq) })

    const sale: SaleRecord = {
      id: input.id ?? crypto.randomUUID(),
      receiptNo: formatReceiptNo(input.deviceCode, now, seq),
      shiftId: shift.id,
      createdAt: now.toISOString(),
      cashierId: input.cashierId,
      cashierName: input.cashierName,
      deviceCode: input.deviceCode,
      customerGroupId: input.customerGroupId,
      customerId: input.customerId ?? null,
      customerName: input.customerName ?? null,
      creditApprovalToken: input.creditApprovalToken ?? null,
      lines: input.result.lines.map((l) => ({
        itemId: l.itemId,
        name: input.lineNames[l.itemId] ?? '',
        unitId: l.unitId,
        qty: l.qty,
        baseQty: l.baseQty,
        unitPrice: l.unitPrice,
        listPrice: l.listPrice,
        subtotal: l.subtotal,
        discount: l.discount,
        promoDiscount: l.promoDiscount,
        total: l.total,
      })),
      subtotal: input.result.subtotal,
      lineDiscounts: input.result.lineDiscounts,
      cartDiscount: input.result.cartDiscount,
      promoDiscount: input.result.promoDiscount,
      promos: input.result.appliedPromos,
      rounding: input.result.rounding,
      deliveryFee: input.result.deliveryFee,
      orderId: input.orderId ?? null,
      total: input.result.total,
      payments: input.payments,
      status: 'completed',
    }
    const row: OutboxRow = {
      id: sale.id,
      type: 'sale',
      status: 'queued',
      attempts: 0,
      lastError: null,
      createdAt: sale.createdAt,
      payload: sale,
    }

    await db.sales.add(sale)
    await db.outbox.add(row)
    await db.carts.delete(input.cartId)
    return sale
  })
  const done = used as { key: string; seq: number } | null
  if (done) rememberCounter(done.key, done.seq)
  return saved
}

/** Jumlah penjualan yang belum dikonfirmasi server. */
export function pendingCount(): Promise<number> {
  return db.outbox.where('status').anyOf('queued', 'sent').count()
}

/** Penjualan yang ditolak server: perlu ditinjau pemilik, tidak dikirim ulang otomatis. */
export function rejectedCount(): Promise<number> {
  return db.outbox.where('status').equals('rejected').count()
}
