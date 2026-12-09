import { db, type LocalItem } from './db'

export interface ScanHit {
  item: LocalItem
  /** satuan yang dipindai (barcode karton → karton); null = satuan dasar */
  unitId: number | null
}

export async function findByBarcode(code: string): Promise<ScanHit | null> {
  const item = await db.items.where('barcodeIndex').equals(code.trim()).and((i) => i.isActive).first()
  if (!item) return null
  return { item, unitId: item.barcodes.find((b) => b.barcode === code.trim())?.unitId ?? null }
}
