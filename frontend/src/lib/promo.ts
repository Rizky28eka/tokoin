/**
 * Mesin promo: fungsi murni, bilangan bulat rupiah. Hasilnya harus sama dengan `App\Support\Promos` di server;
 * keduanya diuji dengan vektor bersama `docs/contract/promo-vectors.json`.
 *
 * Aturan menumpuk (keputusan sementara, bisa diubah pemilik):
 * - Promo tidak menumpuk (`stackable` = false) tidak berlaku pada baris yang sudah diberi diskon manual kasir.
 * - Pada satu baris, hanya SATU promo tidak menumpuk yang berlaku (yang memberi potongan terbesar); promo menumpuk
 *   ditambahkan di atasnya. Total promo satu baris tidak pernah melebihi harga baris setelah diskon manual.
 * - Promo belanja minimum (tingkat keranjang) yang tidak menumpuk tidak berlaku bila ada promo baris yang berlaku;
 *   di antara promo belanja minimum yang tidak menumpuk hanya yang terbesar yang berlaku.
 */

export type PromoType = 'buy_x_get_y' | 'bundle' | 'time_price' | 'min_spend'

export interface Promo {
  id: number
  name: string
  type: PromoType
  /** barang yang kena promo (kosong untuk belanja minimum) */
  itemId: number | null
  /** satuan jual yang kena promo; kosong = satuan dasar barang */
  unitId: number | null
  stackable: boolean
  /** `YYYY-MM-DD`, jam lokal toko; kosong = tanpa batas */
  startsOn: string | null
  endsOn: string | null
  /** hari berlaku, 0 = Minggu … 6 = Sabtu; kosong = setiap hari */
  days: number[]
  /** `HH:MM`, awal termasuk, akhir tidak termasuk; melewati tengah malam diperbolehkan */
  timeFrom: string | null
  timeTo: string | null
  buyQty: number | null
  freeQty: number | null
  bundleQty: number | null
  bundlePrice: number | null
  /** harga satuan khusus (time_price) */
  price: number | null
  minAmount: number | null
  discountType: 'percent' | 'amount' | null
  discountValue: number | null
  /** batas potongan untuk diskon persen */
  maxDiscount: number | null
}

export interface PromoLine {
  itemId: number
  unitId: number
  baseUnitId: number
  unitPrice: number
  qty: number
  subtotal: number
  /** diskon manual kasir pada baris ini */
  discount: number
}

export interface LocalTime {
  /** `YYYY-MM-DD` */
  date: string
  /** 0 = Minggu */
  dow: number
  /** menit sejak tengah malam */
  minutes: number
}

export interface AppliedPromo {
  promoId: number
  name: string
  amount: number
}

export interface PromoResult {
  /** potongan promo per baris, urutan sama dengan baris masukan */
  lineAmounts: number[]
  /** potongan promo tingkat keranjang */
  cartAmount: number
  applied: AppliedPromo[]
}

export function localTimeOf(d: Date): LocalTime {
  const p = (n: number) => String(n).padStart(2, '0')
  return {
    date: `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`,
    dow: d.getDay(),
    minutes: d.getHours() * 60 + d.getMinutes(),
  }
}

function toMinutes(hhmm: string): number {
  const [h, m] = hhmm.split(':').map(Number)
  return h * 60 + m
}

/** Apakah promo berlaku pada saat ini (tanggal, hari, jam). Promo nonaktif tidak pernah berlaku. */
export function isActiveAt(p: Promo, t: LocalTime): boolean {
  if (p.startsOn && t.date < p.startsOn) return false
  if (p.endsOn && t.date > p.endsOn) return false
  if (p.days.length > 0 && !p.days.includes(t.dow)) return false
  if (p.timeFrom && p.timeTo) {
    const from = toMinutes(p.timeFrom)
    const to = toMinutes(p.timeTo)
    if (from <= to) return t.minutes >= from && t.minutes < to
    return t.minutes >= from || t.minutes < to
  }
  return true
}

function roundDiv(numerator: number, denominator: number): number {
  return Math.floor((numerator * 2 + denominator) / (denominator * 2))
}

/** Potongan satu promo baris untuk satu baris; 0 bila promo tidak cocok dengan baris itu. */
export function lineDiscountFor(p: Promo, l: PromoLine): number {
  if (p.itemId !== l.itemId) return 0
  if ((p.unitId ?? l.baseUnitId) !== l.unitId) return 0
  switch (p.type) {
    case 'buy_x_get_y': {
      const buy = p.buyQty ?? 0
      const free = p.freeQty ?? 0
      if (buy < 1 || free < 1) return 0
      return Math.floor(l.qty / (buy + free)) * free * l.unitPrice
    }
    case 'bundle': {
      const size = p.bundleQty ?? 0
      if (size < 2 || p.bundlePrice === null) return 0
      return Math.floor(l.qty / size) * Math.max(0, size * l.unitPrice - p.bundlePrice)
    }
    case 'time_price': {
      if (p.price === null) return 0
      return Math.max(0, l.unitPrice - p.price) * l.qty
    }
    default:
      return 0
  }
}

function cartDiscountFor(p: Promo, base: number): number {
  if (p.minAmount === null || p.discountType === null || p.discountValue === null) return 0
  if (base < p.minAmount) return 0
  const raw = p.discountType === 'percent' ? roundDiv(base * Math.min(p.discountValue, 100), 100) : p.discountValue
  const capped = p.discountType === 'percent' && p.maxDiscount !== null ? Math.min(raw, p.maxDiscount) : raw
  return Math.min(capped, base)
}

export function evaluatePromos(lines: PromoLine[], promos: Promo[], at: LocalTime): PromoResult {
  const active = promos.filter((p) => isActiveAt(p, at)).sort((a, b) => a.id - b.id)
  const totals = new Map<number, number>()
  const note = (p: Promo, amount: number) => {
    if (amount > 0) totals.set(p.id, (totals.get(p.id) ?? 0) + amount)
  }

  const lineAmounts = lines.map((l) => {
    const room = l.subtotal - l.discount
    const cands = active
      .filter((p) => p.type !== 'min_spend' && (p.stackable || l.discount === 0))
      .map((p) => ({ p, amount: lineDiscountFor(p, l) }))
      .filter((c) => c.amount > 0)
    const best = cands
      .filter((c) => !c.p.stackable)
      .sort((a, b) => b.amount - a.amount || a.p.id - b.p.id)[0]
    const picked = [...(best ? [best] : []), ...cands.filter((c) => c.p.stackable)]
    let left = room
    for (const c of picked) {
      const take = Math.min(c.amount, left)
      left -= take
      note(c.p, take)
    }
    return room - left
  })

  const lineSum = lineAmounts.reduce((s, n) => s + n, 0)
  const base = lines.reduce((s, l) => s + l.subtotal - l.discount, 0) - lineSum
  const spends = active
    .filter((p) => p.type === 'min_spend')
    .map((p) => ({ p, amount: cartDiscountFor(p, base) }))
    .filter((c) => c.amount > 0)
  const bestSpend = lineSum === 0 ? spends.filter((c) => !c.p.stackable).sort((a, b) => b.amount - a.amount || a.p.id - b.p.id)[0] : undefined
  let cartLeft = base
  for (const c of [...(bestSpend ? [bestSpend] : []), ...spends.filter((c) => c.p.stackable)]) {
    const take = Math.min(c.amount, cartLeft)
    cartLeft -= take
    note(c.p, take)
  }

  const applied = [...totals.entries()]
    .sort((a, b) => a[0] - b[0])
    .map(([promoId, amount]) => ({ promoId, name: active.find((p) => p.id === promoId)!.name, amount }))
  return { lineAmounts, cartAmount: base - cartLeft, applied }
}
