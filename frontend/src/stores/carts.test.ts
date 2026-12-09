import 'fake-indexeddb/auto'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { db, type LocalItem } from '../lib/db'
import { useCartsStore } from './carts'

const mk = (id: number, name: string, price: number, extra: Partial<LocalItem> = {}): LocalItem => ({
  id,
  code: null,
  name,
  nameLower: name.toLowerCase(),
  categoryId: null,
  baseUnitId: 1,
  price,
  conversions: [{ unitId: 3, factor: 40, price: 130000 }],
  priceTiers: [{ unitId: null, customerGroupId: null, minQty: 10, price: price - 200 }],
  isFavorite: false,
  isActive: true,
  stockQty: 0,
  barcodes: [],
  barcodeIndex: [],
  ...extra,
})

const mie = mk(1, 'Mie Goreng', 3500)
const teh = mk(2, 'Teh Botol', 5000)

async function fresh() {
  await db.items.clear()
  await db.carts.clear()
  await db.shifts.clear()
  await db.shifts.put({ id: 'sh-7', userId: 7, deviceCode: 'K1', openedAt: '2026-12-09T00:00:00.000Z', openingFloat: 0, closedAt: null, countedCash: null, status: 'open' })
  await db.items.bulkPut([mie, teh])
  setActivePinia(createPinia())
  const s = useCartsStore()
  await s.init()
  return s
}

beforeEach(async () => {
  await db.items.clear()
})

describe('keranjang', () => {
  it('menambah barang yang sama menaikkan jumlah, satuan berbeda baris berbeda', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await s.addItem(mie)
    await s.addItem(mie, 3)
    expect(s.active.lines.map((l) => [l.unitId, l.qty])).toEqual([[1, 2], [3, 1]])
    expect(s.result.total).toBe(2 * 3500 + 130000)
  })

  it('harga bertingkat ikut terhitung saat jumlah naik', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await s.setQty(0, 10)
    expect(s.result.lines[0].unitPrice).toBe(3300)
    expect(s.result.total).toBe(33000)
  })

  it('jumlah nol atau kurang menghapus baris; pecahan ditolak', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await expect(s.setQty(0, 1.5)).rejects.toThrow(RangeError)
    await s.setQty(0, 0)
    expect(s.active.lines).toHaveLength(0)
  })

  it('mengganti satuan ke satuan yang sudah ada menggabungkan baris', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await s.addItem(mie, 3)
    await s.setUnit(0, 3)
    expect(s.active.lines).toHaveLength(1)
    expect(s.active.lines[0]).toMatchObject({ unitId: 3, qty: 2 })
  })

  it('pembulatan mengikuti pengaturan', async () => {
    const s = await fresh()
    s.rounding = 500
    await s.addItem(mk(9, 'X', 1260))
    expect(s.result.total).toBe(1500)
    expect(s.result.rounding).toBe(240)
  })
})

describe('tahan dan lanjutkan', () => {
  it('menahan keranjang berisi memulai keranjang baru yang kosong', async () => {
    const s = await fresh()
    await s.addItem(mie)
    expect(await s.hold()).toBe(true)
    expect(s.active.lines).toHaveLength(0)
    expect(s.held).toHaveLength(1)
    expect(s.held[0].label).toBe('Tahan 1')
  })

  it('menahan keranjang kosong tidak melakukan apa-apa', async () => {
    const s = await fresh()
    expect(await s.hold()).toBe(false)
    expect(s.held).toHaveLength(0)
  })

  it('melanjutkan yang ditahan; keranjang aktif berisi otomatis ditahan', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await s.hold()
    await s.addItem(teh)
    const heldId = s.held[0].id

    await s.resume(heldId)

    expect(s.active.lines[0].item.name).toBe('Mie Goreng')
    expect(s.held).toHaveLength(1)
    expect(s.held[0].lines[0].item.name).toBe('Teh Botol')
  })

  it('melanjutkan saat keranjang aktif kosong tidak meninggalkan keranjang kosong', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await s.hold()
    await s.resume(s.held[0].id)
    expect(s.carts).toHaveLength(1)
    expect(s.held).toHaveLength(0)
  })

  it('banyak keranjang ditahan sekaligus tetap terpisah', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await s.hold()
    await s.addItem(teh)
    await s.hold()
    expect(s.held.map((h) => h.label)).toEqual(['Tahan 1', 'Tahan 2'])
    expect(s.held.map((h) => h.lines[0].item.name)).toEqual(['Mie Goreng', 'Teh Botol'])
  })

  it('melanjutkan id yang tidak ada: ditolak', async () => {
    const s = await fresh()
    await expect(s.resume('nope')).rejects.toThrow(RangeError)
  })
})

describe('bertahan setelah aplikasi ditutup', () => {
  it('keranjang aktif dan yang ditahan pulih setelah muat ulang', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await s.hold()
    await s.addItem(teh)
    await s.setQty(0, 3)

    setActivePinia(createPinia())
    const reopened = useCartsStore()
    await reopened.init()

    expect(reopened.active.lines[0]).toMatchObject({ qty: 3 })
    expect(reopened.active.lines[0].item.name).toBe('Teh Botol')
    expect(reopened.held).toHaveLength(1)
    expect(reopened.held[0].lines[0].item.name).toBe('Mie Goreng')
  })

  it('baris dengan barang yang sudah tidak ada dibuang saat pulih', async () => {
    const s = await fresh()
    await s.addItem(mie)
    await db.items.delete(1)

    setActivePinia(createPinia())
    const reopened = useCartsStore()
    await reopened.init()

    expect(reopened.active.lines).toHaveLength(0)
  })

  it('checkout() membuang keranjang aktif dari perangkat dan menyimpan penjualan', async () => {
    const s = await fresh()
    await s.addItem(mie)
    const sale = await s.checkout({ deviceCode: 'K1', cashierId: 7, cashierName: 'Sari', payments: [{ method: 'cash', amount: 3500, tendered: 5000, change: 1500 }] })
    expect(sale?.total).toBe(3500)
    expect(s.active.lines).toHaveLength(0)
    expect(await db.carts.count()).toBe(0)
    expect(await db.sales.count()).toBe(1)
  })
})
