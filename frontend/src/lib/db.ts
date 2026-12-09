import Dexie, { type EntityTable } from 'dexie'
import type { CartItem } from './cart'

/** Barang di perangkat: bentuk CartItem + data pencarian. */
export interface LocalItem extends CartItem {
  code: string | null
  categoryId: number | null
  isFavorite: boolean
  isActive: boolean
  /** satuan tiap barcode (null = satuan dasar) */
  barcodes: { barcode: string; unitId: number | null }[]
  /** field terindeks: semua barcode barang, untuk pencarian cepat */
  barcodeIndex: string[]
  /** nama huruf kecil untuk pencarian */
  nameLower: string
}

export interface MetaRow {
  key: string
  value: string
}

export class TokoinDB extends Dexie {
  items!: EntityTable<LocalItem, 'id'>
  meta!: EntityTable<MetaRow, 'key'>

  constructor(name = 'tokoin') {
    super(name)
    this.version(1).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
    })
  }
}

export const db = new TokoinDB()
