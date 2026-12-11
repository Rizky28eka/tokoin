/**
 * Hitung keranjang: fungsi murni, semua uang bilangan bulat rupiah.
 * Dipakai di perangkat (offline) dan harus memberi hasil yang sama dengan yang dicatat server.
 */

export interface Conversion {
  unitId: number
  /** jumlah satuan dasar dalam 1 satuan ini (1 karton = 40 pcs → 40) */
  factor: number
  /** harga per satuan ini; kosong = factor × harga dasar */
  price: number | null
}

export interface PriceTier {
  /** kosong = satuan dasar */
  unitId: number | null
  /** kosong = berlaku untuk semua pelanggan */
  customerGroupId: number | null
  minQty: number
  price: number
}

export interface CartItem {
  id: number
  name: string
  baseUnitId: number
  price: number
  conversions: Conversion[]
  priceTiers: PriceTier[]
}

export type Discount = { type: 'percent'; value: number } | { type: 'amount'; value: number }

import { evaluatePromos, localTimeOf, type AppliedPromo, type LocalTime, type Promo } from './promo'

export interface CartLine {
  item: CartItem
  unitId: number
  qty: number
  discount?: Discount
  /** harga satuan yang sudah dijanjikan ke pelanggan (pesanan): mengalahkan harga sekarang dan harga bertingkat */
  fixedPrice?: number
}

export interface Cart {
  lines: CartLine[]
  customerGroupId?: number | null
  discount?: Discount
  /** ongkos antar pesanan; ditambahkan setelah diskon, tidak ikut diskon */
  deliveryFee?: number
  /** pembulatan total: 0 (tidak), 100 atau 500 */
  rounding?: 0 | 100 | 500
  /** promo yang diunduh perangkat; kosong = tanpa promo */
  promos?: Promo[]
  /** saat penjualan menurut jam toko, untuk jendela hari/jam promo; bawaan: sekarang */
  at?: LocalTime
}

export interface LineResult {
  itemId: number
  unitId: number
  qty: number
  /** jumlah dalam satuan dasar, untuk mengurangi stok */
  baseQty: number
  /** harga per satuan setelah harga bertingkat */
  unitPrice: number
  listPrice: number
  tierApplied: boolean
  subtotal: number
  discount: number
  /** potongan promo pada baris ini (terpisah dari diskon manual) */
  promoDiscount: number
  total: number
}

export interface CartResult {
  lines: LineResult[]
  subtotal: number
  lineDiscounts: number
  cartDiscount: number
  /** semua potongan promo (baris + keranjang); tidak masuk batas diskon manual kasir */
  promoDiscount: number
  appliedPromos: AppliedPromo[]
  deliveryFee: number
  /** selisih pembulatan sebagai baris tersendiri (bisa negatif) */
  rounding: number
  total: number
}

function assertWhole(n: number, what: string): void {
  if (!Number.isInteger(n) || n < 0) throw new RangeError(`${what} harus bilangan bulat ≥ 0, dapat ${n}`)
}

/** Bagi dan bulatkan ke terdekat, setengah naik, hanya dengan bilangan bulat. */
function roundDiv(numerator: number, denominator: number): number {
  return Math.floor((numerator * 2 + denominator) / (denominator * 2))
}

export function discountAmount(base: number, discount?: Discount): number {
  if (!discount) return 0
  assertWhole(discount.value, 'Nilai diskon')
  if (discount.type === 'percent') {
    if (discount.value > 100) throw new RangeError('Diskon persen tidak boleh lebih dari 100')
    return roundDiv(base * discount.value, 100)
  }
  return Math.min(discount.value, base)
}

/** Harga daftar satu satuan, sebelum harga bertingkat. */
export function listPriceFor(item: CartItem, unitId: number): number {
  if (unitId === item.baseUnitId) return item.price
  const conv = item.conversions.find((c) => c.unitId === unitId)
  if (!conv) throw new RangeError(`Satuan ${unitId} tidak dikenal untuk barang ${item.id}`)
  return conv.price ?? conv.factor * item.price
}

export function factorFor(item: CartItem, unitId: number): number {
  if (unitId === item.baseUnitId) return 1
  const conv = item.conversions.find((c) => c.unitId === unitId)
  if (!conv) throw new RangeError(`Satuan ${unitId} tidak dikenal untuk barang ${item.id}`)
  return conv.factor
}

/** Harga satuan terendah yang berlaku untuk jumlah, satuan, dan grup pelanggan ini; tak pernah di atas harga daftar. */
export function unitPriceFor(
  item: CartItem,
  unitId: number,
  qty: number,
  customerGroupId?: number | null,
): { price: number; list: number; tierApplied: boolean } {
  const list = listPriceFor(item, unitId)
  let best = list
  for (const tier of item.priceTiers) {
    const tierUnit = tier.unitId ?? item.baseUnitId
    if (tierUnit !== unitId) continue
    if (qty < tier.minQty) continue
    if (tier.customerGroupId !== null && tier.customerGroupId !== (customerGroupId ?? null)) continue
    if (tier.price < best) best = tier.price
  }
  return { price: best, list, tierApplied: best < list }
}

export function roundTo(amount: number, step: 0 | 100 | 500): number {
  if (step === 0) return amount
  return roundDiv(amount, step) * step
}

export function calculateCart(cart: Cart): CartResult {
  const lines: LineResult[] = cart.lines.map((line) => {
    assertWhole(line.qty, 'Jumlah')
    if (line.qty === 0) throw new RangeError('Jumlah tidak boleh nol')
    const current = unitPriceFor(line.item, line.unitId, line.qty, cart.customerGroupId)
    const { price, list, tierApplied } = line.fixedPrice === undefined ? current : { price: line.fixedPrice, list: current.list, tierApplied: false }
    const subtotal = price * line.qty
    const discount = discountAmount(subtotal, line.discount)
    return {
      itemId: line.item.id,
      unitId: line.unitId,
      qty: line.qty,
      baseQty: line.qty * factorFor(line.item, line.unitId),
      unitPrice: price,
      listPrice: list,
      tierApplied,
      subtotal,
      discount,
      promoDiscount: 0,
      total: subtotal - discount,
    }
  })

  // Promo dihitung setelah harga bertingkat dan diskon manual baris, sebelum diskon manual keranjang dan pembulatan.
  const promo = evaluatePromos(
    lines.map((l, i) => ({
      itemId: l.itemId,
      unitId: l.unitId,
      baseUnitId: cart.lines[i].item.baseUnitId,
      unitPrice: l.unitPrice,
      qty: l.qty,
      subtotal: l.subtotal,
      discount: l.discount,
    })),
    cart.promos ?? [],
    cart.at ?? localTimeOf(new Date()),
  )
  lines.forEach((l, i) => {
    l.promoDiscount = promo.lineAmounts[i]
    l.total = l.subtotal - l.discount - l.promoDiscount
  })

  const subtotal = lines.reduce((s, l) => s + l.subtotal, 0)
  const lineDiscounts = lines.reduce((s, l) => s + l.discount, 0)
  const promoDiscount = promo.lineAmounts.reduce((s, n) => s + n, 0) + promo.cartAmount
  const afterLines = subtotal - lineDiscounts - promoDiscount
  const cartDiscount = discountAmount(afterLines, cart.discount)
  const deliveryFee = cart.deliveryFee ?? 0
  assertWhole(deliveryFee, 'Ongkos antar')
  const beforeRounding = afterLines - cartDiscount + deliveryFee
  const total = roundTo(beforeRounding, cart.rounding ?? 0)

  return {
    lines,
    subtotal,
    lineDiscounts,
    cartDiscount,
    promoDiscount,
    appliedPromos: promo.applied,
    deliveryFee,
    rounding: total - beforeRounding,
    total,
  }
}

/** Persentase diskon total terhadap subtotal (0–100), untuk memeriksa batas per peran. */
export function effectiveDiscountPercent(result: CartResult): number {
  if (result.subtotal === 0) return 0
  return ((result.lineDiscounts + result.cartDiscount) / result.subtotal) * 100
}

/** Perlu PIN manajer bila total diskon melebihi batas peran (dalam persen). */
export function needsManagerApproval(result: CartResult, limitPercent: number): boolean {
  return effectiveDiscountPercent(result) > limitPercent
}
