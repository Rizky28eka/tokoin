import { db } from './db'

/**
 * Berapa kali struk sebuah penjualan sudah diberikan ke pelanggan (cetak, PDF, atau WhatsApp).
 * Pemberian pertama adalah asli; berikutnya ditandai SALINAN. Dicatat hanya setelah berhasil.
 */
export async function issueCount(saleId: string): Promise<number> {
  return (await db.receiptLog.get(saleId))?.count ?? 0
}

/** Nomor pemberian berikutnya (1 = asli). Atomik terhadap pemanggilan serentak. */
export async function nextIssueNo(saleId: string): Promise<number> {
  return (await issueCount(saleId)) + 1
}

export async function markIssued(saleId: string): Promise<number> {
  return db.transaction('rw', db.receiptLog, async () => {
    const count = ((await db.receiptLog.get(saleId))?.count ?? 0) + 1
    await db.receiptLog.put({ saleId, count, lastAt: new Date().toISOString() })
    return count
  })
}
