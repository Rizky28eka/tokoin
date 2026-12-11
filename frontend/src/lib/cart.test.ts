import { describe, expect, it } from 'vitest'
import {
  calculateCart,
  discountAmount,
  needsManagerApproval,
  roundTo,
  unitPriceFor,
  type CartItem,
} from './cart'
import type { Promo } from './promo'

const PCS = 1
const PACK = 2
const KARTON = 3
const MEMBER = 10
const RESELLER = 11

const mie: CartItem = {
  id: 1,
  name: 'Mie Goreng',
  baseUnitId: PCS,
  price: 3500,
  conversions: [
    { unitId: PACK, factor: 12, price: null }, // 12 × 3500 = 42.000
    { unitId: KARTON, factor: 144, price: 480000 }, // harga karton sendiri
  ],
  priceTiers: [
    { unitId: null, customerGroupId: null, minQty: 10, price: 3300 },
    { unitId: null, customerGroupId: null, minQty: 40, price: 3200 },
    { unitId: null, customerGroupId: MEMBER, minQty: 1, price: 3400 },
    { unitId: null, customerGroupId: RESELLER, minQty: 1, price: 3000 },
  ],
}

const line = (qty: number, unitId = PCS, extra = {}) => ({ item: mie, unitId, qty, ...extra })

describe('harga satuan dan konversi', () => {
  it('memakai harga dasar untuk satuan dasar', () => {
    expect(unitPriceFor(mie, PCS, 1).price).toBe(3500)
  })
  it('harga satuan turunan = faktor × harga dasar bila tidak ada harga sendiri', () => {
    expect(unitPriceFor(mie, PACK, 1).price).toBe(42000)
  })
  it('memakai harga sendiri satuan turunan bila ada', () => {
    expect(unitPriceFor(mie, KARTON, 1).price).toBe(480000)
  })
  it('menolak satuan yang tidak dikenal', () => {
    expect(() => unitPriceFor(mie, 99, 1)).toThrow(RangeError)
  })
  it('baseQty mengikuti faktor konversi: 2 karton = 288 pcs', () => {
    expect(calculateCart({ lines: [line(2, KARTON)] }).lines[0].baseQty).toBe(288)
  })
})

describe('harga bertingkat', () => {
  it('belum memenuhi jumlah minimum: harga daftar', () => {
    const r = unitPriceFor(mie, PCS, 9)
    expect(r).toEqual({ price: 3500, list: 3500, tierApplied: false })
  })
  it('memenuhi minimum tepat di batas', () => {
    expect(unitPriceFor(mie, PCS, 10)).toMatchObject({ price: 3300, tierApplied: true })
  })
  it('memilih tingkat terendah yang berlaku', () => {
    expect(unitPriceFor(mie, PCS, 40).price).toBe(3200)
    expect(unitPriceFor(mie, PCS, 500).price).toBe(3200)
  })
  it('harga grup berlaku untuk jumlah berapa pun', () => {
    expect(unitPriceFor(mie, PCS, 1, MEMBER).price).toBe(3400)
    expect(unitPriceFor(mie, PCS, 1, RESELLER).price).toBe(3000)
  })
  it('grup lain tidak mendapat harga grup yang bukan miliknya', () => {
    expect(unitPriceFor(mie, PCS, 1, 999).price).toBe(3500)
    expect(unitPriceFor(mie, PCS, 1, null).price).toBe(3500)
  })
  it('harga grup dan harga grosir: yang termurah menang, tidak ditumpuk', () => {
    // member: 3400 (grup) vs 3200 (grosir 40+) → 3200
    expect(unitPriceFor(mie, PCS, 40, MEMBER).price).toBe(3200)
    // reseller: 3000 (grup) vs 3200 (grosir) → 3000
    expect(unitPriceFor(mie, PCS, 40, RESELLER).price).toBe(3000)
  })
  it('tingkat harga tidak pernah di atas harga daftar', () => {
    const item = { ...mie, priceTiers: [{ unitId: null, customerGroupId: null, minQty: 1, price: 9999 }] }
    expect(unitPriceFor(item, PCS, 5)).toMatchObject({ price: 3500, tierApplied: false })
  })
  it('tingkat harga satuan dasar tidak berlaku untuk satuan lain', () => {
    expect(unitPriceFor(mie, PACK, 10).price).toBe(42000)
  })
  it('tingkat harga khusus satuan turunan', () => {
    const item = {
      ...mie,
      priceTiers: [{ unitId: PACK, customerGroupId: null, minQty: 5, price: 40000 }],
    }
    expect(unitPriceFor(item, PACK, 4).price).toBe(42000)
    expect(unitPriceFor(item, PACK, 5).price).toBe(40000)
  })
})

describe('diskon', () => {
  it('persen dibulatkan ke rupiah terdekat, setengah naik', () => {
    expect(discountAmount(1050, { type: 'percent', value: 5 })).toBe(53) // 52,5 → 53
    expect(discountAmount(1000, { type: 'percent', value: 33 })).toBe(330)
    expect(discountAmount(999, { type: 'percent', value: 10 })).toBe(100) // 99,9 → 100
  })
  it('nominal tidak melebihi dasar diskon', () => {
    expect(discountAmount(1000, { type: 'amount', value: 5000 })).toBe(1000)
  })
  it('menolak persen di atas 100, nilai negatif, atau pecahan', () => {
    expect(() => discountAmount(1000, { type: 'percent', value: 101 })).toThrow(RangeError)
    expect(() => discountAmount(1000, { type: 'amount', value: -1 })).toThrow(RangeError)
    expect(() => discountAmount(1000, { type: 'amount', value: 10.5 })).toThrow(RangeError)
  })
  it('diskon baris, lalu diskon keranjang atas sisanya', () => {
    const r = calculateCart({
      lines: [line(10, PCS, { discount: { type: 'amount', value: 1000 } })], // 33.000 - 1.000 = 32.000
      discount: { type: 'percent', value: 10 }, // 3.200
    })
    expect(r.subtotal).toBe(33000)
    expect(r.lineDiscounts).toBe(1000)
    expect(r.cartDiscount).toBe(3200)
    expect(r.total).toBe(28800)
  })
})

describe('pembulatan', () => {
  it('step 0 tidak membulatkan', () => {
    expect(calculateCart({ lines: [line(1)] }).rounding).toBe(0)
  })
  it('membulatkan ke Rp 100 terdekat; selisih menjadi baris sendiri', () => {
    const r = calculateCart({ lines: [line(1), { item: { ...mie, id: 2, price: 1260 }, unitId: PCS, qty: 1 }], rounding: 100 })
    // 3500 + 1260 = 4760 → 4800, selisih +40
    expect(r.total).toBe(4800)
    expect(r.rounding).toBe(40)
  })
  it('bisa membulatkan ke bawah (selisih negatif)', () => {
    const item = { ...mie, price: 1240 }
    const r = calculateCart({ lines: [{ item, unitId: PCS, qty: 1 }], rounding: 100 })
    expect(r.total).toBe(1200)
    expect(r.rounding).toBe(-40)
  })
  it('Rp 500: setengah naik di 250', () => {
    expect(roundTo(1250, 500)).toBe(1500)
    expect(roundTo(1249, 500)).toBe(1000)
    expect(roundTo(1750, 500)).toBe(2000)
  })
  it('total + selisih pembulatan selalu menjelaskan jumlah akhir', () => {
    for (const step of [100, 500] as const) {
      for (let price = 1; price < 3000; price += 37) {
        const item = { ...mie, price }
        const r = calculateCart({ lines: [{ item, unitId: PCS, qty: 3 }], rounding: step })
        expect(r.total % step).toBe(0)
        expect(r.total).toBe(r.subtotal - r.lineDiscounts - r.cartDiscount + r.rounding)
      }
    }
  })
})

describe('keranjang lengkap', () => {
  it('menjumlah beberapa baris dengan satuan berbeda', () => {
    const r = calculateCart({ lines: [line(2, PACK), line(5, PCS)] })
    expect(r.lines.map((l) => l.total)).toEqual([84000, 17500])
    expect(r.total).toBe(101500)
  })
  it('harga grup memengaruhi seluruh baris', () => {
    const r = calculateCart({ lines: [line(3)], customerGroupId: RESELLER })
    expect(r.total).toBe(9000)
  })
  it('keranjang kosong bernilai nol', () => {
    expect(calculateCart({ lines: [] }).total).toBe(0)
  })
  it('menolak jumlah nol, negatif, atau pecahan', () => {
    expect(() => calculateCart({ lines: [line(0)] })).toThrow(RangeError)
    expect(() => calculateCart({ lines: [line(-1)] })).toThrow(RangeError)
    expect(() => calculateCart({ lines: [line(1.5)] })).toThrow(RangeError)
  })
  it('hasilnya selalu bilangan bulat', () => {
    const r = calculateCart({
      lines: [line(7, PCS, { discount: { type: 'percent', value: 7 } })],
      discount: { type: 'percent', value: 3 },
      rounding: 100,
    })
    for (const n of [r.subtotal, r.lineDiscounts, r.cartDiscount, r.rounding, r.total, ...r.lines.map((l) => l.total)]) {
      expect(Number.isInteger(n)).toBe(true)
    }
  })
})

describe('batas diskon per peran', () => {
  it('di bawah atau tepat di batas: tanpa persetujuan', () => {
    const r = calculateCart({ lines: [line(1)], discount: { type: 'percent', value: 5 } })
    expect(needsManagerApproval(r, 5)).toBe(false)
  })
  it('di atas batas: butuh PIN manajer', () => {
    const r = calculateCart({ lines: [line(1)], discount: { type: 'percent', value: 6 } })
    expect(needsManagerApproval(r, 5)).toBe(true)
  })
  it('diskon baris dan keranjang dijumlahkan terhadap subtotal', () => {
    const r = calculateCart({
      lines: [line(1, PCS, { discount: { type: 'percent', value: 3 } })],
      discount: { type: 'percent', value: 3 },
    })
    expect(needsManagerApproval(r, 5)).toBe(true) // ±5,9%
  })
})

describe('promo di keranjang', () => {
  const promo = (over: Partial<Promo>): Promo => ({
    id: 1, name: 'Beli 2 gratis 1', type: 'buy_x_get_y', itemId: 1, unitId: null, stackable: false, startsOn: null, endsOn: null, days: [],
    timeFrom: null, timeTo: null, buyQty: 2, freeQty: 1, bundleQty: null, bundlePrice: null, price: null, minAmount: null,
    discountType: null, discountValue: null, maxDiscount: null, ...over,
  })
  const at = { date: '2026-12-09', dow: 3, minutes: 600 }

  it('potongan promo dikurangkan dari total baris dan keranjang, terpisah dari diskon manual', () => {
    const r = calculateCart({ lines: [line(3)], promos: [promo({})], at })
    expect(r.subtotal).toBe(10500)
    expect(r.lines[0].promoDiscount).toBe(3500)
    expect(r.lines[0].total).toBe(7000)
    expect(r.lineDiscounts).toBe(0)
    expect(r.promoDiscount).toBe(3500)
    expect(r.appliedPromos).toEqual([{ promoId: 1, name: 'Beli 2 gratis 1', amount: 3500 }])
    expect(r.total).toBe(7000)
  })

  it('promo tidak masuk persentase diskon manual, jadi tidak memerlukan PIN manajer', () => {
    const r = calculateCart({ lines: [line(3)], promos: [promo({})], at })
    expect(needsManagerApproval(r, 5)).toBe(false)
  })

  it('diskon manual keranjang dihitung dari sisa setelah promo, lalu dibulatkan', () => {
    const r = calculateCart({ lines: [line(3)], promos: [promo({})], at, discount: { type: 'percent', value: 10 }, rounding: 500 })
    // 10.500 - 3.500 = 7.000; diskon 10% = 700; 6.300 dibulatkan ke 6.500
    expect(r.cartDiscount).toBe(700)
    expect(r.rounding).toBe(200)
    expect(r.total).toBe(6500)
  })

  it('promo belanja minimum menurunkan total dan tercatat sebagai potongan keranjang', () => {
    const spend = promo({ id: 4, name: 'Hemat', type: 'min_spend', itemId: null, minAmount: 10000, discountType: 'amount', discountValue: 1000, buyQty: null, freeQty: null })
    const r = calculateCart({ lines: [line(3)], promos: [spend], at })
    expect(r.lines[0].promoDiscount).toBe(0)
    expect(r.promoDiscount).toBe(1000)
    expect(r.total).toBe(9500)
  })

  it('tanpa promo hasilnya sama seperti sebelumnya', () => {
    const r = calculateCart({ lines: [line(3)] })
    expect(r.promoDiscount).toBe(0)
    expect(r.appliedPromos).toEqual([])
    expect(r.total).toBe(10500)
  })

  it('promo di luar jendela jam tidak berlaku', () => {
    const happy = promo({ type: 'time_price', price: 3000, buyQty: null, freeQty: null, timeFrom: '14:00', timeTo: '17:00' })
    expect(calculateCart({ lines: [line(2)], promos: [happy], at }).promoDiscount).toBe(0)
    expect(calculateCart({ lines: [line(2)], promos: [happy], at: { ...at, minutes: 15 * 60 } }).promoDiscount).toBe(1000)
  })
})
