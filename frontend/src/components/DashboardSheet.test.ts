import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from '../lib/api'
import DashboardSheet from './DashboardSheet.vue'

const overview = (owner: boolean) => ({
  date: '2026-12-09',
  cards: [
    { key: 'net', label: 'Omzet hari ini', value: 7000, fmt: 'rupiah', delta: 40, caption: 'dibanding kemarin' },
    { key: 'sales_count', label: 'Jumlah struk', value: 1, fmt: 'int', delta: 0, caption: 'dibanding kemarin' },
    { key: 'avg_basket', label: 'Rata-rata belanja', value: 7000, fmt: 'rupiah', delta: -12.5, caption: 'dibanding kemarin' },
    owner ? { key: 'margin', label: 'Margin kotor', value: 1400, fmt: 'rupiah', delta: null, caption: 'dibanding kemarin' } : { key: 'returns', label: 'Retur hari ini', value: 0, fmt: 'rupiah', delta: null, caption: 'dibanding kemarin' },
    { key: 'overdue', label: 'Piutang menunggak', value: 50000, fmt: 'rupiah', delta: null, caption: 'perlu ditagih' },
    { key: 'low_stock', label: 'Stok menipis', value: 2, fmt: 'int', delta: null, caption: 'di bawah stok minimum' },
  ],
  top_items: [{ name: 'Mie Goreng', qty_sold: 2, revenue: 7000 }],
  payments: { cash: 7000 },
  new_orders: 1,
})
const inbox = {
  data: [
    { id: 1, code: 'PSN-1', status: 'new', customer_name: 'Bu Sari', customer_phone: '628', total: 12000, lines: 2, created_at: '2026-12-09T03:00:00Z' },
    { id: 2, code: 'PSN-2', status: 'cancelled', customer_name: 'Pak Budi', customer_phone: '628', total: 5000, lines: 1, created_at: '2026-12-09T04:00:00Z' },
  ],
  summary: { new: 1 },
}
let calls: string[] = []
let summaryBody: unknown = { text: 'Ringkasan hari ini', whatsapp_url: 'https://wa.me/6281234567890?text=Ringkasan' }

const open = async (role: string, online = true) => {
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    calls.push(url)
    const body = url.includes('overview') ? overview(role === 'owner') : url.includes('day-summary') ? summaryBody : inbox
    return new Response(JSON.stringify(body), { status: 200 })
  }))
  const w = mount(DashboardSheet, { props: { online, role } })
  await flushPromises()
  return w
}

beforeEach(() => {
  calls = []
  summaryBody = { text: 'Ringkasan hari ini', whatsapp_url: 'https://wa.me/6281234567890?text=Ringkasan' }
  setSession({ token: 't', deviceKey: 'k' })
})
afterEach(() => vi.unstubAllGlobals())

describe('DashboardSheet', () => {
  it('menampilkan enam kartu Quick Stats dengan angka dan chip delta yang benar', async () => {
    const w = await open('owner')
    const cards = w.findAll('[data-card]')
    expect(cards).toHaveLength(6)
    expect(w.find('[data-card=net]').text()).toContain('Rp 7.000')
    expect(w.find('[data-card=net] .chip-delta').classes()).toContain('up')
    expect(w.find('[data-card=net] .chip-delta').text()).toContain('+40%')
    expect(w.find('[data-card=sales_count] .chip-delta').text()).toContain('sama')
    expect(w.find('[data-card=avg_basket] .chip-delta').classes()).toContain('down')
    expect(w.find('[data-card=avg_basket] .chip-delta').text()).toContain('-12,5%')
    expect(w.find('[data-card=overdue] .chip-delta').exists()).toBe(false)
    expect(w.find('[data-card=margin]').exists()).toBe(true)
  })

  it('Manager tidak melihat margin dan tidak punya tombol ringkasan WhatsApp', async () => {
    const w = await open('manager')
    expect(w.find('[data-card=margin]').exists()).toBe(false)
    expect(w.find('[data-card=returns]').exists()).toBe(true)
    expect(w.text()).not.toContain('Ringkasan ke WhatsApp')
  })

  it('tabel pesanan: tab menyaring, kolom status berwarna, dan pencarian', async () => {
    const w = await open('owner')
    expect(w.findAll('tbody tr')).toHaveLength(2)
    expect(w.findAll('[role=tab]').map((t) => t.text())).toEqual(['Semua 2', 'Baru 1', 'Diproses 0', 'Selesai/Batal 1'])
    await w.findAll('[role=tab]')[1].trigger('click')
    expect(w.findAll('tbody tr')).toHaveLength(1)
    expect(w.find('.status').text()).toBe('Baru')
    expect(w.find('.status').classes()).toContain('wait')
    await w.findAll('[role=tab]')[0].trigger('click')
    await w.find('input[type=search]').setValue('budi')
    expect(w.findAll('tbody tr')).toHaveLength(1)
    expect(w.find('.status').classes()).toContain('bad')
    await w.find('input[type=search]').setValue('tidak ada')
    expect(w.text()).toContain('Tidak ada pesanan')
  })

  it('Owner membuat ringkasan: teks tampil dan tautan WhatsApp hanya bila aman', async () => {
    const w = await open('owner')
    await w.findAll('.head-actions button')[0].trigger('click')
    await flushPromises()
    expect(w.find('.summary pre').text()).toBe('Ringkasan hari ini')
    expect(w.find('.summary a').attributes('href')).toBe('https://wa.me/6281234567890?text=Ringkasan')
    expect(w.find('.summary a').attributes('rel')).toContain('noopener')
  })

  it('tautan ringkasan yang tidak aman atau kosong tidak dijadikan tautan; teks tetap bisa disalin', async () => {
    summaryBody = { text: 'Ringkasan', whatsapp_url: 'javascript:alert(1)' }
    const w = await open('owner')
    await w.findAll('.head-actions button')[0].trigger('click')
    await flushPromises()
    expect(w.find('.summary a').exists()).toBe(false)
    expect(w.text()).toContain('Nomor WhatsApp pemilik belum diisi')
    expect(w.find('.summary pre').text()).toBe('Ringkasan')
  })

  it('offline: tidak menembak server dan menjelaskan', async () => {
    const w = await open('owner', false)
    expect(calls).toEqual([])
    expect(w.find('[role=alert]').text()).toContain('Butuh sinyal internet')
  })

  it('galat server menampilkan pesan, bukan layar kosong', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status: 500 })))
    const w = mount(DashboardSheet, { props: { online: true, role: 'owner' } })
    await flushPromises()
    expect(w.find('[role=alert]').text()).toContain('tidak bisa dimuat')
    expect(w.find('[data-card]').exists()).toBe(false)
  })
})
