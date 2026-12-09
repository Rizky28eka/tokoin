import { db, type VoidRecord } from './db'
import type { Approval } from './approvals'
import { currentShift } from './shifts'

export interface VoidInput {
  saleId: string
  reason: string
  approval: Approval
  cashierId: number
  deviceCode: string
  now?: Date
}

/**
 * Batalkan seluruh penjualan. Syarat: struk milik shift yang SEDANG terbuka milik kasir ini (setelah shift ditutup,
 * gunakan retur), belum di-void, belum ada retur, ada alasan, dan ada token persetujuan. Struk tetap ada dengan status
 * `void` dan nomornya tidak dipakai ulang. Disimpan atomik bersama antrean sinkron.
 */
export async function voidSale(input: VoidInput): Promise<VoidRecord> {
  const reason = input.reason.trim()
  if (!reason) throw new RangeError('Alasan void wajib diisi')
  if (reason.length > 200) throw new RangeError('Alasan terlalu panjang (maksimal 200 huruf)')
  if (!input.approval.token) throw new RangeError('Persetujuan manajer diperlukan')
  const at = (input.now ?? new Date()).toISOString()

  return db.transaction('rw', db.sales, db.shifts, db.returns, db.outbox, db.voids, async () => {
    const sale = await db.sales.get(input.saleId)
    if (!sale) throw new RangeError('Struk tidak ditemukan di perangkat ini')
    if (sale.status === 'void') throw new RangeError('Struk ini sudah di-void')

    const shift = await currentShift(input.cashierId)
    if (!shift || shift.id !== sale.shiftId) {
      throw new RangeError('Void hanya bisa dilakukan selama shift penjualan itu masih terbuka. Setelah ditutup, gunakan retur.')
    }

    const returns = await db.returns.where('saleId').equals(sale.id).toArray()
    for (const r of returns) {
      if ((await db.outbox.get(r.id))?.status !== 'rejected') throw new RangeError('Struk ini sudah punya retur; tidak bisa di-void')
    }

    const rec: VoidRecord = {
      id: crypto.randomUUID(), saleId: sale.id, shiftId: shift.id, cashierId: input.cashierId, deviceCode: input.deviceCode,
      createdAt: at, reason, approverName: input.approval.approverName, approvalToken: input.approval.token,
    }
    await db.voids.add(rec)
    await db.sales.update(sale.id, { status: 'void' })
    await db.outbox.add({ id: rec.id, type: 'sale_void', status: 'queued', attempts: 0, lastError: null, createdAt: at, payload: rec })
    return rec
  })
}
