import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from '../lib/api'
import ReportsSheet from './ReportsSheet.vue'

const salesData = {
  rows: [
    { period: '2026-12-08', sales_count: 0, gross: 0, discounts: 0, promo: 0, net: 0, returns: 0, net_after_returns: 0, voids_count: 0 },
    { period: '2026-12-09', sales_count: 2, gross: 12000, discounts: 0, promo: 0, net: 12000, returns: 3500, net_after_returns: 8500, voids_count: 1 },
  ],
  totals: { sales_count: 2, gross: 12000, discounts: 0, promo: 0, net: 12000, returns: 3500, net_after_returns: 8500, voids_count: 1 },
  payments: { cash: 7000, qris: 5000 },
}
const itemRow = (name: string, qty: number, extra: Record<string, unknown> = {}) => ({ item_id: 1, code: name, name, category: 'Makanan', qty_sold: qty, revenue: qty * 3500, stock_qty: 5, ...extra })
const itemsOwner = {
  rows: [itemRow('Mie', 3, { cost: 8400, margin: 2100, cost_incomplete: false }), itemRow('Sepi', 0, { cost: 0, margin: 0, cost_incomplete: false }), itemRow('Teh', 12, { cost: 36000, margin: 6000, cost_incomplete: true })],
  by_category: [{ category: 'Makanan', qty_sold: 15, revenue: 52500, cost: 44400, margin: 8100 }],
  totals: { qty_sold: 15, revenue: 52500, cost: 44400, margin: 8100, cost_incomplete: true },
}
const itemsManager = { rows: itemsOwner.rows.map((r) => ({ item_id: r.item_id, code: r.code, name: r.name, category: r.category, qty_sold: r.qty_sold, revenue: r.revenue, stock_qty: r.stock_qty })), by_category: [{ category: 'Makanan', qty_sold: 15, revenue: 52500 }], totals: { qty_sold: 15, revenue: 52500 } }

let calls: string[] = []
let fail = false
const server = (items: unknown) =>
  vi.fn(async (url: string) => {
    calls.push(url)
    if (fail) return new Response(JSON.stringify({ message: 'Rentang laporan paling lama 366 hari.' }), { status: 422 })
    if (url.includes('format=csv')) return new Response('a,b\n1,2', { status: 200 })
    const path = url.split('?')[0]
    const body = path.endsWith('/sales') ? salesData : path.endsWith('/items') ? items : path.endsWith('/stock-value') ? { rows: [{ category: 'Makanan', items: 2, qty: 10, value: 28000 }], totals: { value: 28000 } } : { rows: [] }
    return new Response(JSON.stringify(body), { status: 200 })
  })

const open = async (role: string, items: unknown = itemsOwner, online = true) => {
  vi.stubGlobal('fetch', server(items))
  const w = mount(ReportsSheet, { props: { online, role } })
  await flushPromises()
  return w
}
const headers = (w: ReturnType<typeof mount>) => w.findAll('thead th').map((th) => th.text())

beforeEach(() => {
  calls = []
  fail = false
  setSession({ token: 't', deviceKey: 'k' })
  URL.createObjectURL = vi.fn(() => 'blob:x')
  URL.revokeObjectURL = vi.fn()
  HTMLAnchorElement.prototype.click = vi.fn()
})
afterEach(() => vi.unstubAllGlobals())

describe('ReportsSheet', () => {
  it('memuat laporan penjualan 7 hari dan menampilkan baris, total, dan metode bayar', async () => {
    const w = await open('owner')
    expect(calls[0]).toMatch(/^\/api\/reports\/sales\?from=\d{4}-\d{2}-\d{2}&to=\d{4}-\d{2}-\d{2}&group=day$/)
    expect(headers(w)).toContain('Setelah retur')
    expect(w.text()).toContain('Rp 8.500')
    expect(w.find('tfoot').text()).toContain('Rp 12.000')
    expect(w.find('[aria-label="Metode pembayaran"]').text()).toContain('Tunai')
    expect(w.find('[aria-label="Metode pembayaran"]').text()).toContain('Rp 5.000')
  })

  it('Owner melihat biaya, margin, dan tab Nilai stok; peringatan biaya tak lengkap muncul', async () => {
    const w = await open('owner')
    expect(w.findAll('[role=tab]').map((t) => t.text())).toEqual(['Penjualan', 'Barang', 'Kasir', 'Stok mati', 'Nilai stok'])
    await w.findAll('[role=tab]')[1].trigger('click')
    await flushPromises()
    expect(headers(w)).toEqual(expect.arrayContaining(['Biaya', 'Margin']))
    expect(w.text()).toContain('Sebagian penjualan lama belum punya biaya')
  })

  it('Manager tidak melihat kolom biaya/margin maupun tab Nilai stok', async () => {
    const w = await open('manager', itemsManager)
    expect(w.findAll('[role=tab]').map((t) => t.text())).not.toContain('Nilai stok')
    await w.findAll('[role=tab]')[1].trigger('click')
    await flushPromises()
    expect(headers(w)).not.toContain('Biaya')
    expect(headers(w)).not.toContain('Margin')
    expect(w.text()).not.toContain('8.400')
  })

  it('terlaris urut dari terjual terbanyak, paling lambat dari yang paling sedikit (termasuk yang tak laku), dan per kategori', async () => {
    const w = await open('owner')
    await w.findAll('[role=tab]')[1].trigger('click')
    await flushPromises()
    const names = () => w.findAll('tbody tr').map((r) => r.findAll('td')[0].text())
    expect(names()).toEqual(['Teh', 'Mie', 'Sepi'])
    await w.find('select[aria-label="Tampilan barang"]').setValue('slow')
    expect(names()).toEqual(['Sepi', 'Mie', 'Teh'])
    await w.find('select[aria-label="Tampilan barang"]').setValue('category')
    expect(names()).toEqual(['Makanan'])
    expect(headers(w)).not.toContain('Barang')
  })

  it('mengganti rentang memuat ulang dengan tanggal baru', async () => {
    const w = await open('owner')
    calls.length = 0
    await w.findAll('.filters .chip')[0].trigger('click') // hari ini
    await flushPromises()
    const today = new Date()
    const ymd = `${today.getFullYear()}-${String(today.getMonth() + 1).padStart(2, '0')}-${String(today.getDate()).padStart(2, '0')}`
    expect(calls[0]).toContain(`from=${ymd}&to=${ymd}`)
  })

  it('unduh CSV memanggil server dengan format=csv dan memicu unduhan; PDF dibuat di perangkat', async () => {
    const w = await open('owner')
    const buttons = w.findAll('.actions button')
    await buttons[0].trigger('click')
    await flushPromises()
    expect(calls.at(-1)).toContain('format=csv')
    expect(HTMLAnchorElement.prototype.click).toHaveBeenCalledTimes(1)
    await buttons[1].trigger('click')
    expect(HTMLAnchorElement.prototype.click).toHaveBeenCalledTimes(2)
    const blob = (URL.createObjectURL as unknown as ReturnType<typeof vi.fn>).mock.calls.at(-1)![0] as Blob
    expect(blob.type).toBe('application/pdf')
  })

  it('offline: tidak menembak server dan menjelaskan sebabnya', async () => {
    const w = await open('owner', itemsOwner, false)
    expect(calls).toEqual([])
    expect(w.find('[role=alert]').text()).toContain('Butuh sinyal internet')
  })

  it('galat dari server ditampilkan, bukan layar kosong', async () => {
    fail = true
    const w = await open('owner')
    expect(w.find('[role=alert]').text()).toContain('366 hari')
    expect(w.find('table').exists()).toBe(false)
  })

  it('tanpa data: pesan kosong dan tombol unduh nonaktif', async () => {
    const w = await open('owner')
    await w.findAll('[role=tab]')[3].trigger('click') // stok mati: kosong
    await flushPromises()
    expect(w.text()).toContain('Tidak ada data')
    expect(w.findAll('.actions button').every((b) => b.attributes('disabled') !== undefined)).toBe(true)
  })
})
