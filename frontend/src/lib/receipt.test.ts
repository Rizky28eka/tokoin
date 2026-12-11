import { describe, expect, it } from 'vitest'
import type { SaleRecord } from './db'
import { center, normalizePhone, pair, renderReceipt, whatsappLink, widthFor, wrap, type ReceiptShop } from './receipt'

const shop: ReceiptShop = { name: 'Toko Bu Tini', header: 'Jl. Mawar 3, Bandung', footer: 'Terima kasih', width: 32 }
const units = { 1: 'pcs', 3: 'karton' }

const sale = (over: Partial<SaleRecord> = {}): SaleRecord => ({
  id: 's1', receiptNo: 'TKN-K1-20261209-0001', shiftId: 'sh1', createdAt: new Date(2026, 11, 9, 10, 15).toISOString(),
  cashierId: 5, cashierName: 'Sari', deviceCode: 'K1', customerGroupId: null,
  lines: [{ itemId: 1, name: 'Mie Goreng Indomie', unitId: 1, qty: 2, baseQty: 2, unitPrice: 3500, listPrice: 3500, subtotal: 7000, discount: 0, total: 7000 }],
  subtotal: 7000, lineDiscounts: 0, cartDiscount: 0, rounding: 0, total: 7000,
  payments: [{ method: 'cash', amount: 7000, tendered: 10000, change: 3000 }], status: 'completed', ...over,
})

const render = (s = sale(), issueNo = 1, sh = shop) => renderReceipt({ sale: s, cashierName: s.cashierName, units, shop: sh, issueNo })
const lines = (t: string) => t.split('\n')

describe('tata letak', () => {
  it('wrap melipat di batas kata dan memotong kata yang lebih panjang dari lebar', () => {
    expect(wrap('Minyak Goreng Bimoli 2 Liter', 16)).toEqual(['Minyak Goreng', 'Bimoli 2 Liter'])
    expect(wrap('Supercalifragilistic', 8)).toEqual(['Supercal', 'ifragili', 'stic'])
  })
  it('center menengahkan', () => {
    expect(center('Toko', 10)).toEqual(['   Toko'])
  })
  it('pair rata kiri-kanan tepat selebar kertas', () => {
    expect(pair('Total', '7.000', 20)[0]).toBe('Total          7.000')
    expect(pair('Total', '7.000', 20)[0]).toHaveLength(20)
  })
  it('pair dengan kiri terlalu panjang melipat dan tidak melebihi lebar', () => {
    const out = pair('Nama barang yang sangat panjang sekali di sini', '123.456', 32)
    expect(out.length).toBeGreaterThan(1)
    expect(out.every((l) => l.length <= 32)).toBe(true)
    expect(out.at(-1)!.endsWith('123.456')).toBe(true)
  })
  it('lebar kertas: 58 mm = 32 kolom, 80 mm = 48 kolom', () => {
    expect(widthFor(58)).toBe(32)
    expect(widthFor(80)).toBe(48)
  })
})

describe('isi struk', () => {
  it('memuat nama toko, nomor, tanggal, kasir, baris barang, total, tunai, kembalian, dan penutup', () => {
    const t = render()
    for (const part of ['Toko Bu Tini', 'Jl. Mawar 3, Bandung', 'TKN-K1-20261209-0001', '09/12/2026 10:15', 'Sari',
      'Mie Goreng Indomie', '2 pcs x 3.500', 'TOTAL', 'Tunai', '10.000', 'Kembali', '3.000', 'Terima kasih']) {
      expect(t).toContain(part)
    }
  })
  it('tidak ada baris yang melebihi lebar kertas, di 58 mm maupun 80 mm', () => {
    const long = sale({ lines: [{ ...sale().lines[0], name: 'Minyak Goreng Bimoli Kemasan Pouch 2 Liter Promo' }] })
    for (const width of [32, 48] as const) {
      expect(lines(render(long, 1, { ...shop, width })).every((l) => l.length <= width)).toBe(true)
    }
  })
  it('selisih pembulatan tampil sebagai baris sendiri dengan tanda', () => {
    expect(render(sale({ rounding: -40, total: 6960, payments: [{ method: 'cash', amount: 6960, tendered: 6960, change: 0 }] })))
      .toMatch(/Pembulatan\s+-40/)
    expect(render(sale({ rounding: 40, total: 7040, payments: [{ method: 'cash', amount: 7040, tendered: 7040, change: 0 }] })))
      .toMatch(/Pembulatan\s+\+40/)
    expect(render()).not.toContain('Pembulatan')
  })
  it('diskon baris dan keranjang ditampilkan; tanpa diskon tidak ada barisnya', () => {
    const withDisc = render(sale({ lines: [{ ...sale().lines[0], discount: 210, total: 6790 }], lineDiscounts: 210, cartDiscount: 100, total: 6690,
      payments: [{ method: 'cash', amount: 6690, tendered: 6690, change: 0 }] }))
    expect(withDisc).toMatch(/Diskon\s+-210/)
    expect(withDisc).toMatch(/Diskon\s+-310/)
    expect(render()).not.toContain('Diskon')
  })
  it('pembayaran terpisah: QRIS dan tunai diterima, kembalian hanya dari tunai', () => {
    const t = render(sale({ total: 40600, subtotal: 40600, lines: [{ ...sale().lines[0], subtotal: 40600, total: 40600, unitPrice: 20300 }],
      payments: [{ method: 'qris', amount: 30000 }, { method: 'cash', amount: 10600, tendered: 20000, change: 9400 }] }))
    expect(t).toMatch(/QRIS\s+30\.000/)
    expect(t).toMatch(/Tunai\s+20\.000/)
    expect(t).toMatch(/Kembali\s+9\.400/)
  })
  it('uang pas: tidak ada baris Kembali', () => {
    expect(render(sale({ payments: [{ method: 'cash', amount: 7000, tendered: 7000, change: 0 }] }))).not.toContain('Kembali')
  })
  it('struk pertama asli; cetak ke-2 dan seterusnya ditandai SALINAN', () => {
    expect(render(sale(), 1)).not.toContain('SALINAN')
    expect(render(sale(), 2)).toContain('SALINAN (cetak ke-2)')
    expect(render(sale(), 3)).toContain('cetak ke-3')
  })
  it('alamat dan penutup kosong tidak menghasilkan baris kosong ekstra', () => {
    const t = render(sale(), 1, { ...shop, header: '', footer: '' })
    expect(t).not.toContain('Terima kasih')
    expect(lines(t)[1].startsWith('-')).toBe(true)
  })
  it('isi sama untuk penjualan yang sama (deterministik)', () => {
    expect(render()).toBe(render())
  })
})

describe('WhatsApp', () => {
  it('menormalkan nomor Indonesia', () => {
    expect(normalizePhone('0812-3456-7890')).toBe('6281234567890')
    expect(normalizePhone('+62 812 3456 7890')).toBe('6281234567890')
    expect(normalizePhone('81234567890')).toBe('6281234567890')
    expect(normalizePhone('6281234567890')).toBe('6281234567890')
  })
  it('menolak nomor tidak masuk akal', () => {
    for (const bad of ['', 'abc', '0812', '12345', '0812abc3456789', '+1 202 555 0100']) expect(normalizePhone(bad)).toBeNull()
  })
  it('tautan wa.me berisi struk yang dienkode dan hanya untuk nomor sah', () => {
    const link = whatsappLink('081234567890', render())!
    expect(link.startsWith('https://wa.me/6281234567890?text=')).toBe(true)
    expect(decodeURIComponent(link.split('text=')[1])).toContain('TKN-K1-20261209-0001')
    expect(whatsappLink('xyz', render())).toBeNull()
  })
})

describe('struk kasbon', () => {
  const kasbon = () => sale({
    customerId: 9, customerName: 'Bu Sari',
    payments: [{ method: 'cash', amount: 2000, tendered: 2000, change: 0 }, { method: 'kasbon', amount: 5000 }],
  })

  it('menampilkan nama pelanggan dan baris Kasbon tanpa kembalian', () => {
    const t = render(kasbon())
    expect(t).toContain('Pelanggan')
    expect(t).toContain('Bu Sari')
    expect(lines(t).find((l) => l.startsWith('Kasbon'))).toMatch(/Kasbon\s+5\.000$/)
    expect(t).not.toContain('Kembali')
  })

  it('struk tanpa kasbon tidak menampilkan pelanggan walau namanya tersimpan', () => {
    expect(render(sale({ customerName: 'Bu Sari' }))).not.toContain('Pelanggan')
  })
})

describe('promo di struk', () => {
  it('menampilkan potongan promo per baris dan per promo, terpisah dari diskon', () => {
    const out = render(sale({
      lines: [{ itemId: 1, name: 'Mie Goreng', unitId: 1, qty: 3, baseQty: 3, unitPrice: 3500, listPrice: 3500, subtotal: 10500, discount: 0, promoDiscount: 3500, total: 7000 }],
      subtotal: 10500, promoDiscount: 3500, promos: [{ promoId: 9, name: 'Beli 2 gratis 1', amount: 3500 }], total: 7000,
      payments: [{ method: 'cash', amount: 7000, tendered: 10000, change: 3000 }],
    }))
    const l = lines(out)
    expect(l.some((x) => /^\s+Promo\s+-3\.500$/.test(x))).toBe(true)
    expect(l.some((x) => x.startsWith('Promo Beli 2') && x.endsWith('-3.500'))).toBe(true)
    expect(l.every((x) => x.length <= 32)).toBe(true)
    expect(l.some((x) => x.startsWith('Diskon'))).toBe(false)
  })

  it('penjualan lama tanpa promo tercetak seperti biasa', () => {
    expect(lines(render()).some((x) => x.includes('Promo'))).toBe(false)
  })
})
