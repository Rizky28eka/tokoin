import Dexie, { type DBCore, type DBCoreCursor, type DBCoreTable, type EntityTable, type Middleware } from 'dexie'
import type { CartItem } from './cart'
import type { PaymentRecord } from './payments'
import { seal, unseal } from './vault'

/** Pelanggan di perangkat (untuk kasbon), menurut sinkron terakhir. Saldo ditambah operasi lokal yang belum dikonfirmasi: lib/credit.ts. */
export interface LocalCustomer {
  id: number
  name: string
  nameLower: string
  phone: string | null
  isActive: boolean
  /** saldo server (positif = pelanggan berutang) */
  balance: number
  creditLimit: number
  /** utang yang sudah lewat jatuh tempo menurut server pada sinkron terakhir (hanya untuk pesan) */
  overdue: number
  /** jatuh tempo utang terbuka yang paling awal `YYYY-MM-DD`; menunggak dinilai perangkat dari tanggal ini dan jamnya sendiri */
  oldestDue: string | null
}

/** Barang di perangkat: bentuk CartItem + data pencarian. */
export interface LocalItem extends CartItem {
  code: string | null
  categoryId: number | null
  isFavorite: boolean
  isActive: boolean
  /** stok menurut server pada sinkron terakhir, satuan dasar (boleh negatif) */
  stockQty: number
  /** stok minimum, satuan dasar (0/kosong = tidak diatur; label "menipis" memakai ambang bawaan) */
  minStock?: number
  /** barang berkedaluwarsa: penjualan diblokir bila semua batch tercatat sudah lewat (lib/expiry.ts) */
  tracksExpiry?: boolean
  /** batch yang masih punya sisa menurut server pada sinkron terakhir */
  batches?: { expiryDate: string; qty: number }[]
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
  lines: { itemId: number; unitId: number; qty: number; discount?: { type: 'percent' | 'amount'; value: number }; fixedPrice?: number }[]
  /** keranjang yang dibuat dari pesanan: dibayar seperti penjualan biasa, lalu menutup pesanan itu di server */
  order?: { id: number; code: string; deliveryFee: number }
  updatedAt: number
}

export interface SaleLineRecord {
  itemId: number
  name: string
  unitId: number
  qty: number
  baseQty: number
  unitPrice: number
  listPrice: number
  subtotal: number
  discount: number
  /** potongan promo pada baris; kosong pada penjualan lama (anggap 0) */
  promoDiscount?: number
  total: number
}

/** Penjualan tersimpan di perangkat. `id` adalah kunci idempotensi saat dikirim ke server. */
export interface SaleRecord {
  id: string
  receiptNo: string
  /** shift tempat penjualan terjadi (id = id operasi buka shift) */
  shiftId: string
  createdAt: string
  cashierId: number
  /** hanya lokal (tidak dikirim ke server): nama pada struk */
  cashierName: string
  deviceCode: string
  customerGroupId: number | null
  /** pelanggan kasbon (wajib bila ada pembayaran kasbon) */
  customerId?: number | null
  /** hanya lokal: nama pada struk */
  customerName?: string | null
  /** persetujuan PIN online untuk kasbon di atas batas / pelanggan menunggak; sekali pakai */
  creditApprovalToken?: string | null
  lines: SaleLineRecord[]
  subtotal: number
  lineDiscounts: number
  cartDiscount: number
  /** semua potongan promo (baris + keranjang); kosong pada penjualan lama (anggap 0) */
  promoDiscount?: number
  /** rincian per promo; jumlahnya = promoDiscount */
  promos?: { promoId: number; name: string; amount: number }[]
  rounding: number
  /** ongkos antar (sudah termasuk total) dan pesanan yang ditutup; kosong pada penjualan biasa */
  deliveryFee?: number
  orderId?: number | null
  total: number
  /** jumlah semua `amount` = total (kecuali total nol); lihat recordsAreConsistent */
  payments: PaymentRecord[]
  /** `void`: dibatalkan seluruhnya; struk dan nomornya tetap ada */
  status: 'completed' | 'void'
}

export interface ShiftRow {
  /** juga menjadi id operasi `shift_open` dan kunci idempotensinya di server */
  id: string
  userId: number
  deviceCode: string
  openedAt: string
  openingFloat: number
  closedAt: string | null
  countedCash: number | null
  status: 'open' | 'closed'
  /** shift dilanjutkan dari server: jumlah kejadian yang sudah diterima server sebelum perangkat ini punya catatannya */
  resumed?: { salesCount: number; movementsCount: number; returnsCount: number; voidsCount: number }
}

export interface MovementRow {
  id: string
  shiftId: string
  userId: number
  type: 'in' | 'out'
  amount: number
  reason: string
  createdAt: string
}

export interface ShiftClosePayload {
  shiftId: string
  closedAt: string
  countedCash: number
  /** yang dicatat perangkat; server memastikan semuanya sudah tiba (reconciled) */
  salesCount: number
  movementsCount: number
  /** retur yang DIPROSES di shift ini */
  returnsCount: number
  /** void yang dibuat di shift ini */
  voidsCount: number
  cashierId: number
}

export interface ReturnLineRecord {
  /** urutan baris pada struk asli (0, 1, ...) */
  lineIndex: number
  itemId: number
  name: string
  unitId: number
  qty: number
  /** jumlah dalam satuan dasar (qty × faktor satuan jual); dipakai menghitung stok lokal sebelum retur tersinkron */
  baseQty: number
  /** nilai refund baris ini (dihitung dengan refund.ts; server memeriksa ulang) */
  amount: number
  condition: 'resellable' | 'damaged'
}

/** Retur terhadap struk asli. Dampak ke stok dicatat di Fase 3; di sini hanya kondisi barang. */
export interface ReturnRecord {
  id: string
  returnNo: string
  /** id penjualan asli (id operasi sinkronnya) */
  saleId: string
  /** shift tempat retur DIPROSES: retur tunai mengurangi laci shift ini */
  shiftId: string
  cashierId: number
  cashierName: string
  deviceCode: string
  createdAt: string
  lines: ReturnLineRecord[]
  refunds: { method: 'cash' | 'qris' | 'kasbon'; amount: number }[]
  total: number
}

/** Pembatalan seluruh penjualan, disetujui PIN Owner/Manager (persetujuan online, token sekali pakai). */
export interface VoidRecord {
  id: string
  saleId: string
  shiftId: string
  cashierId: number
  deviceCode: string
  createdAt: string
  reason: string
  approverName: string
  /** token sekali pakai (berlaku 5 menit sejak persetujuan); BUKAN PIN. PIN tidak pernah disimpan di perangkat. */
  approvalToken: string
}

export type OutboxOp =
  | { type: 'sale'; payload: SaleRecord }
  | { type: 'shift_open'; payload: ShiftRow }
  | { type: 'cash_movement'; payload: MovementRow }
  | { type: 'shift_close'; payload: ShiftClosePayload }
  | { type: 'return'; payload: ReturnRecord }
  | { type: 'sale_void'; payload: VoidRecord }

/**
 * Antrean sinkron: queued → sent → acknowledged (alur Sync di README).
 * rejected = ditolak server, tidak dikirim ulang. Dikirim berurutan menurut waktu kejadian.
 */
export type OutboxRow = {
  id: string
  status: 'queued' | 'sent' | 'acknowledged' | 'rejected'
  attempts: number
  lastError: string | null
  createdAt: string
} & OutboxOp

export interface ReceiptLogRow {
  saleId: string
  count: number
  lastAt: string
}

export class TokoinDB extends Dexie {
  items!: EntityTable<LocalItem, 'id'>
  meta!: EntityTable<MetaRow, 'key'>
  carts!: EntityTable<StoredCart, 'id'>
  sales!: EntityTable<SaleRecord, 'id'>
  outbox!: EntityTable<OutboxRow, 'id'>
  receiptLog!: EntityTable<ReceiptLogRow, 'saleId'>
  returns!: EntityTable<ReturnRecord, 'id'>
  voids!: EntityTable<VoidRecord, 'id'>
  customers!: EntityTable<LocalCustomer, 'id'>
  shifts!: EntityTable<ShiftRow, 'id'>
  movements!: EntityTable<MovementRow, 'id'>

  constructor(name = 'tokoin', dek?: Uint8Array) {
    super(name)
    if (dek) this.use(vaultMiddleware(dek))
    this.version(1).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
    })
    this.version(2).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
      carts: 'id, status, updatedAt',
    })
    // &receiptNo: nomor struk unik dijaga oleh basis data lokal, bukan hanya oleh kode.
    this.version(3).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
      carts: 'id, status, updatedAt',
      sales: 'id, &receiptNo, createdAt',
      outbox: 'id, status, createdAt',
    })
    this.version(4).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
      carts: 'id, status, updatedAt',
      sales: 'id, &receiptNo, createdAt',
      outbox: 'id, status, createdAt',
      receiptLog: 'saleId',
    })
    this.version(5).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
      carts: 'id, status, updatedAt',
      sales: 'id, &receiptNo, createdAt, shiftId',
      outbox: 'id, status, createdAt',
      receiptLog: 'saleId',
      shifts: 'id, userId, status',
      movements: 'id, shiftId',
    })
    this.version(6).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
      carts: 'id, status, updatedAt',
      sales: 'id, &receiptNo, createdAt, shiftId',
      outbox: 'id, status, createdAt',
      receiptLog: 'saleId',
      shifts: 'id, userId, status',
      movements: 'id, shiftId',
      returns: 'id, &returnNo, saleId, shiftId, createdAt',
    })
    this.version(7).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
      carts: 'id, status, updatedAt',
      sales: 'id, &receiptNo, createdAt, shiftId',
      outbox: 'id, status, createdAt',
      receiptLog: 'saleId',
      shifts: 'id, userId, status',
      movements: 'id, shiftId',
      returns: 'id, &returnNo, saleId, shiftId, createdAt',
      voids: 'id, &saleId, shiftId',
    })
    this.version(8).stores({
      items: 'id, code, *barcodeIndex, nameLower, isFavorite, isActive',
      meta: 'key',
      carts: 'id, status, updatedAt',
      sales: 'id, &receiptNo, createdAt, shiftId',
      outbox: 'id, status, createdAt',
      receiptLog: 'saleId',
      shifts: 'id, userId, status',
      movements: 'id, shiftId',
      returns: 'id, &returnNo, saleId, shiftId, createdAt',
      voids: 'id, &saleId, shiftId',
      customers: 'id, nameLower',
    })
  }
}

/**
 * Tabel yang berisi data pelanggan/penjualan dan karenanya disimpan terenkripsi di perangkat. Nilai = kolom yang tetap terbaca (kunci utama
 * dan kolom berindeks, supaya `where`/`orderBy` tetap jalan); semuanya selebihnya hanya ada di dalam blob terenkripsi `__e`.
 * `items`, `meta` (termasuk catatan brankas) dan `receiptLog` sengaja tidak dienkripsi: daftar harga publik dan kursor sinkron.
 */
const ENCRYPTED: Record<string, readonly string[] | 'indexed'> = {
  sales: 'indexed', outbox: 'indexed', returns: 'indexed', voids: 'indexed', shifts: 'indexed', movements: 'indexed', carts: 'indexed',
  // nama pelanggan hanya dicari di memori, jadi indeks `nameLower` tidak dipertahankan (akan membocorkan nama)
  customers: ['id'],
}

function keepFields(t: DBCoreTable, rule: readonly string[] | 'indexed'): string[] {
  if (rule !== 'indexed') return [...rule]
  const paths = [t.schema.primaryKey.keyPath, ...t.schema.indexes.map((i) => i.keyPath)].flat().filter((p): p is string => typeof p === 'string')
  return [...new Set(paths)]
}

/**
 * Kursor dengan `value` terdekripsi. Anggota lain diteruskan ke kursor ASLI dengan `this` yang asli: di peramban sungguhan kursor adalah objek
 * IDBCursor, dan memanggil metodenya lewat turunan (`Object.create`) melempar "Illegal invocation" (fake-indexeddb tidak memeriksanya).
 */
export function wrapCursor(c: DBCoreCursor, unlock: <T>(v: T) => T): DBCoreCursor {
  return {
    get trans() { return c.trans },
    get key() { return c.key },
    get primaryKey() { return c.primaryKey },
    get value() { return unlock(c.value) },
    get done() { return c.done },
    continue: (key?: unknown) => c.continue(key),
    continuePrimaryKey: (key: unknown, primaryKey: unknown) => c.continuePrimaryKey(key, primaryKey),
    advance: (n: number) => c.advance(n),
    start: (onNext: () => void) => c.start(onNext),
    stop: (value?: unknown) => c.stop(value),
    next: () => c.next().then((n) => wrapCursor(n, unlock)),
    fail: (error: Error) => c.fail(error),
  }
}

/** Middleware DBCore: enkripsi saat menulis, dekripsi saat membaca. Sinkron, jadi aman di dalam transaksi IndexedDB. */
function vaultMiddleware(dek: Uint8Array): Middleware<DBCore> {
  return {
    stack: 'dbcore',
    name: 'tokoin-vault',
    create(down) {
      return {
        ...down,
        table(name) {
          const t = down.table(name)
          const rule = ENCRYPTED[name]
          if (!rule) return t
          const keep = keepFields(t, rule)
          const lock = (v: Record<string, unknown>) => ({ ...Object.fromEntries(keep.filter((k) => k in v).map((k) => [k, v[k]])), __e: seal(dek, v) })
          const unlock = <T>(v: T): T => {
            const sealed = (v as { __e?: string } | null | undefined)?.__e
            return sealed ? unseal<T>(dek, sealed) : v
          }
          return {
            ...t,
            mutate: (req) => (req.type === 'add' || req.type === 'put' ? t.mutate({ ...req, values: req.values.map(lock) }) : t.mutate(req)),
            get: (req) => t.get(req).then(unlock),
            getMany: (req) => t.getMany(req).then((r) => r.map(unlock)),
            query: (req) => t.query(req).then((r) => (req.values ? { ...r, result: r.result.map(unlock) } : r)),
            openCursor: (req) => t.openCursor(req).then((c) => (c && req.values ? wrapCursor(c, unlock) : c)),
          }
        },
      }
    },
  }
}

let current = new TokoinDB()

/**
 * Basis data aktif. Sebelum masuk berupa basis data bawaan tanpa enkripsi (kosong); setelah PIN dimasukkan, basis data milik pengguna itu
 * yang terenkripsi (lihat vault-session.ts). Semua kode memakai `db` apa adanya; proxy ini meneruskan ke yang aktif.
 */
export const db: TokoinDB = new Proxy({} as TokoinDB, {
  get(_t, p) {
    const v = Reflect.get(current, p)
    return typeof v === 'function' ? v.bind(current) : v
  },
  set: (_t, p, v) => Reflect.set(current, p, v),
  has: (_t, p) => p in current,
})

export const activeDb = (): TokoinDB => current

/** Ganti basis data aktif; yang lama ditutup. */
export function useDb(next: TokoinDB): void {
  if (next === current) return
  const old = current
  current = next
  old.close()
}
