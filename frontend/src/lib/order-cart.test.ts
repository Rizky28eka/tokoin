import { beforeEach, describe, expect, it } from 'vitest'
import { addLine, cartCount, cartTotal, loadCart, MAX_LINES, MAX_QTY, saveCart, setQty, toOrderLines, type CartLine } from './order-cart'

const item = (n: number) => ({ public_id: `pub${String(n).padStart(9, '0')}`, name: `Barang ${n}` })

beforeEach(() => localStorage.clear())

describe('addLine', () => {
  it('menambah baris baru, dan menjumlah baris barang+satuan yang sama tanpa mengubah keranjang lama', () => {
    const a = addLine([], item(1), 'pcs', 3500)
    const b = addLine(a, item(1), 'pcs', 3500, 2)

    expect(a).toEqual([{ publicId: 'pub000000001', name: 'Barang 1', unit: 'pcs', unitPrice: 3500, qty: 1 }])
    expect(b[0].qty).toBe(3)
    expect(a[0].qty).toBe(1)
  })

  it('satuan berbeda untuk barang yang sama adalah baris berbeda', () => {
    const c = addLine(addLine([], item(1), 'pcs', 3500), item(1), 'karton', 130000)
    expect(c).toHaveLength(2)
  })

  it('dibatasi jumlah per baris dan jumlah baris; jumlah tidak sah diabaikan', () => {
    let c: CartLine[] = []
    for (let i = 1; i <= MAX_LINES + 5; i++) c = addLine(c, item(i), 'pcs', 1000)
    expect(c).toHaveLength(MAX_LINES)

    const big = addLine([], item(1), 'pcs', 1000, MAX_QTY)
    expect(addLine(big, item(1), 'pcs', 1000, 5)[0].qty).toBe(MAX_QTY)
    for (const bad of [0, -1, 1.5, NaN]) expect(addLine([], item(1), 'pcs', 1000, bad)).toEqual([])
  })
})

describe('setQty, total, dan bentuk kiriman', () => {
  const cart = addLine(addLine([], item(1), 'pcs', 3500, 2), item(2), 'karton', 130000)

  it('mengubah jumlah, menghapus di 0 atau kurang, dan membatasi', () => {
    expect(setQty(cart, cart[0], 5)[0].qty).toBe(5)
    expect(setQty(cart, cart[0], 0)).toHaveLength(1)
    expect(setQty(cart, cart[0], -3)).toHaveLength(1)
    expect(setQty(cart, cart[0], 99999)[0].qty).toBe(MAX_QTY)
    expect(setQty(cart, cart[0], 2.9)[0].qty).toBe(2)
    expect(setQty(cart, cart[0], NaN)).toBe(cart)
  })

  it('perkiraan total dan jumlah barang adalah bilangan bulat', () => {
    expect(cartTotal(cart)).toBe(2 * 3500 + 130000)
    expect(cartCount(cart)).toBe(3)
  })

  it('kiriman ke server tidak memuat harga atau nama', () => {
    const lines = toOrderLines(cart)
    expect(lines).toEqual([{ public_id: 'pub000000001', unit: 'pcs', qty: 2 }, { public_id: 'pub000000002', unit: 'karton', qty: 1 }])
    expect(JSON.stringify(lines)).not.toContain('price')
  })
})

describe('penyimpanan keranjang', () => {
  it('disimpan dan dibaca kembali; keranjang kosong menghapus kuncinya', () => {
    const cart = addLine([], item(1), 'pcs', 3500, 2)
    saveCart(cart)
    expect(loadCart()).toEqual(cart)
    saveCart([])
    expect(localStorage.length).toBe(0)
    expect(loadCart()).toEqual([])
  })

  it('tidak pernah menyimpan nama atau nomor telepon (hanya baris keranjang)', () => {
    saveCart(addLine([], item(1), 'pcs', 3500))
    const raw = localStorage.getItem(localStorage.key(0)!)!
    expect(Object.keys(JSON.parse(raw)[0]).sort()).toEqual(['name', 'publicId', 'qty', 'unit', 'unitPrice'])
  })

  const store = (v: unknown) => localStorage.setItem('tokoin.catalogue.cart.v1', typeof v === 'string' ? v : JSON.stringify(v))
  const good = { publicId: 'pub000000001', name: 'Mie', unit: 'pcs', unitPrice: 3500, qty: 2 }

  it.each([
    ['bukan JSON', 'bukan json {'],
    ['bukan array', { a: 1 }],
    ['baris bukan objek', [1]],
    ['publicId berbahaya', [{ ...good, publicId: '<script>' }]],
    ['publicId terlalu panjang', [{ ...good, publicId: 'a'.repeat(17) }]],
    ['nama kosong', [{ ...good, name: '' }]],
    ['nama terlalu panjang', [{ ...good, name: 'x'.repeat(256) }]],
    ['satuan kosong', [{ ...good, unit: '' }]],
    ['harga pecahan', [{ ...good, unitPrice: 3500.5 }]],
    ['harga negatif', [{ ...good, unitPrice: -1 }]],
    ['qty nol', [{ ...good, qty: 0 }]],
    ['qty terlalu besar', [{ ...good, qty: MAX_QTY + 1 }]],
    ['qty pecahan', [{ ...good, qty: 1.5 }]],
    ['qty teks', [{ ...good, qty: '2' }]],
    ['baris kembar', [good, good]],
    ['terlalu banyak baris', Array.from({ length: MAX_LINES + 1 }, (_, i) => ({ ...good, publicId: `pub${i}` }))],
  ])('isi penyimpanan yang diubah-ubah diabaikan seluruhnya: %s', (_name, value) => {
    store(value)
    expect(loadCart()).toEqual([])
  })

  it('kolom tambahan pada baris sah dibuang', () => {
    store([{ ...good, evil: '<img src=x onerror=1>' }])
    expect(loadCart()[0]).toEqual(good)
  })

  it('penyimpanan yang melempar galat tidak merusak aplikasi', () => {
    const broken = { getItem: () => { throw new Error('diblokir') }, setItem: () => { throw new Error('penuh') }, removeItem: () => { throw new Error('x') } } as unknown as Storage
    expect(loadCart(broken)).toEqual([])
    expect(() => saveCart(addLine([], item(1), 'pcs', 1), broken)).not.toThrow()
  })
})
