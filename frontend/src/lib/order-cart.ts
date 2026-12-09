import type { CatalogueItem } from './catalogue'

/**
 * Keranjang pelanggan di halaman katalog. Hanya barang, satuan, dan jumlah yang dikirim ke server; harga di sini PERKIRAAN untuk
 * tampilan (server selalu menghitung ulang). Keranjang disimpan di perangkat pelanggan (tanpa nama dan nomor telepon) dan
 * divalidasi ketat saat dibaca kembali karena isi penyimpanan lokal bisa diubah siapa pun.
 */

export const MAX_LINES = 30
export const MAX_QTY = 999

export interface CartLine {
  publicId: string
  name: string
  unit: string
  /** harga satuan saat ditambahkan (perkiraan) */
  unitPrice: number
  qty: number
}

const KEY = 'tokoin.catalogue.cart.v1'

const sameLine = (a: { publicId: string; unit: string }, b: { publicId: string; unit: string }) => a.publicId === b.publicId && a.unit === b.unit

/** Tambah `qty` (bawaan 1) ke baris barang+satuan yang sama, atau buat baris baru. Mengembalikan keranjang baru; tidak mengubah yang lama. */
export function addLine(cart: CartLine[], item: Pick<CatalogueItem, 'public_id' | 'name'>, unit: string, unitPrice: number, qty = 1): CartLine[] {
  if (!Number.isInteger(qty) || qty < 1) return cart
  const found = cart.find((l) => sameLine(l, { publicId: item.public_id, unit }))
  if (found) return cart.map((l) => (l === found ? { ...l, qty: Math.min(MAX_QTY, l.qty + qty) } : l))
  if (cart.length >= MAX_LINES) return cart
  return [...cart, { publicId: item.public_id, name: item.name, unit, unitPrice, qty: Math.min(MAX_QTY, qty) }]
}

/** Ubah jumlah; 0 atau kurang menghapus baris. Dibatasi 1..MAX_QTY. */
export function setQty(cart: CartLine[], line: CartLine, qty: number): CartLine[] {
  if (!Number.isFinite(qty)) return cart
  const n = Math.trunc(qty)
  if (n <= 0) return cart.filter((l) => l !== line)
  return cart.map((l) => (l === line ? { ...l, qty: Math.min(MAX_QTY, n) } : l))
}

export function cartCount(cart: CartLine[]): number {
  return cart.reduce((n, l) => n + l.qty, 0)
}

/** Perkiraan total (bilangan bulat rupiah). */
export function cartTotal(cart: CartLine[]): number {
  return cart.reduce((n, l) => n + l.qty * l.unitPrice, 0)
}

/** Bentuk yang dikirim ke server: tanpa harga. */
export function toOrderLines(cart: CartLine[]): { public_id: string; unit: string; qty: number }[] {
  return cart.map((l) => ({ public_id: l.publicId, unit: l.unit, qty: l.qty }))
}

function isLine(x: unknown): x is CartLine {
  if (typeof x !== 'object' || x === null) return false
  const l = x as Record<string, unknown>
  return (
    typeof l.publicId === 'string' && /^[a-z0-9]{1,16}$/.test(l.publicId) &&
    typeof l.name === 'string' && l.name.length > 0 && l.name.length <= 255 &&
    typeof l.unit === 'string' && l.unit.length > 0 && l.unit.length <= 40 &&
    Number.isInteger(l.unitPrice) && (l.unitPrice as number) >= 0 && (l.unitPrice as number) <= 1_000_000_000 &&
    Number.isInteger(l.qty) && (l.qty as number) >= 1 && (l.qty as number) <= MAX_QTY
  )
}

export function loadCart(storage: Storage = localStorage): CartLine[] {
  try {
    const raw = storage.getItem(KEY)
    if (!raw) return []
    const data: unknown = JSON.parse(raw)
    if (!Array.isArray(data) || data.length > MAX_LINES || !data.every(isLine)) return []
    // baris kembar (barang+satuan sama) tidak sah: ambil sebagai keranjang rusak
    const keys = new Set(data.map((l) => `${l.publicId}\0${l.unit}`))
    return keys.size === data.length ? data.map((l) => ({ publicId: l.publicId, name: l.name, unit: l.unit, unitPrice: l.unitPrice, qty: l.qty })) : []
  } catch {
    return []
  }
}

export function saveCart(cart: CartLine[], storage: Storage = localStorage): void {
  try {
    if (cart.length === 0) storage.removeItem(KEY)
    else storage.setItem(KEY, JSON.stringify(cart))
  } catch {
    // penyimpanan penuh atau diblokir: keranjang tetap jalan di memori
  }
}
