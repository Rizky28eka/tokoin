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

/** Keranjang yang disimpan di perangkat (aktif atau ditahan). Baris menyimpan id barang, bukan salinan barang. */
export interface StoredCart {
  id: string
  status: 'active' | 'held'
  label: string
  customerGroupId: number | null
  lines: { itemId: number; unitId: number; qty: number; discount?: { type: 'percent' | 'amount'; value: number } }[]
  updatedAt: number
}

export class TokoinDB extends Dexie {
  items!: EntityTable<LocalItem, 'id'>
  meta!: EntityTable<MetaRow, 'key'>
  carts!: EntityTable<StoredCart, 'id'>

  constructor(name = 'tokoin') {
    super(name)
    this.version(1).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
    })
    this.version(2).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
      carts: 'id, status, updatedAt',
    })
  }
}

export const db = new TokoinDB()
