import 'fake-indexeddb/auto'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from '../lib/api'
import { db } from '../lib/db'
import CashierView from './CashierView.vue'

const apiItem = (id: number, name: string, price: number, barcode: string, extra: Record<string, unknown> = {}) => ({
  id, code: `K-${id}`, name, category_id: null, base_unit_id: 1, price,
  is_favorite: false, is_active: true, stock_qty: 20,
  barcodes: [{ barcode, unit_id: null }], conversions: [], price_tiers: [], ...extra,
})

type ApiItemFixture = ReturnType<typeof apiItem> & { tracks_expiry?: boolean; batches?: { expiry_date: string; qty: number }[] }
const ITEMS: ApiItemFixture[] = [
  apiItem(1, 'Mie Goreng Indomie', 3500, '8998866200318', {
    price_tiers: [{ unit_id: null, customer_group_id: null, min_qty: 10, price: 3300 }],
  }),
  apiItem(2, 'Teh Botol Sosro', 5000, '8991'),
  apiItem(3, 'Minyak Goreng Bimoli 2 L', 38000, '8993', { is_favorite: true }),
]

const apiCustomer = (id: number, name: string, extra: Record<string, unknown> = {}) => ({
  id, name, phone: null, is_active: true, balance: 20000, credit_limit: 100000, overdue: 0, oldest_due: null, ...extra,
})
let CUSTOMERS: ReturnType<typeof apiCustomer>[] = []

/** peran pengguna pada tes (bawaan kasir) dan jawaban laporan piutang */
let roleForTest: 'cashier' | 'owner' | 'manager' = 'cashier'
const row = (id: number, name: string, over: Record<string, unknown> = {}) => ({
  customer_id: id, name, phone: '628123456789', balance: 35000, buckets: { current: 10000, d1_7: 0, d8_30: 25000, d31_plus: 0 },
  overdue: 25000, days_overdue: 12, last_reminded_at: null, message: `Halo ${name}, utang Rp 25.000`, phone_missing: false,
  whatsapp_url: 'https://wa.me/628123456789?text=Halo', ...over,
})
let RECEIVABLES: ReturnType<typeof row>[] = []
const remindCalls: string[] = []

/** kotak masuk pesanan dari katalog publik */
const INBOX = [
  { id: 2, code: 'PSN-261209-K7QD', status: 'new', customer_name: 'Bu Sari', customer_phone: '6281234567890', total: 7000, lines: 1, created_at: '2026-12-09T03:05:00+00:00' },
  { id: 1, code: 'PSN-261209-AAAA', status: 'done', customer_name: 'Pak Budi', customer_phone: '6281234567891', total: 5000, lines: 2, created_at: '2026-12-09T02:00:00+00:00' },
]
let orderWa = 'https://wa.me/6281234567890?text=Halo'
let orderMode: 'ok' | 'short' = 'ok'
let orderShortfall = false
let cancelReason: string | null = null
const orderCalls: { action: string; body: Record<string, unknown> }[] = []
const orderDetailBody = (o: (typeof INBOX)[number]) => ({
  ...o, note: 'tolong sore ya', expires_at: '2026-12-10T03:05:00+00:00', cancel_reason: o.status === 'cancelled' ? cancelReason : null,
  reserved: o.status === 'confirmed' || o.status === 'ready', has_shortfall: orderShortfall && (o.status === 'confirmed' || o.status === 'ready'),
  lines: [{ item_id: 1, base_qty: 2, name: 'Mie Goreng', unit: 'pcs', qty: 2, unit_price: 3500, line_total: 7000, short_by: orderShortfall ? 1 : 0 }], customer_whatsapp_url: orderWa,
})

/** perilaku server untuk pembayaran utang */
let payMode: 'ok' | 'no-shift' | 'offline' = 'ok'
const payCalls: { url: string; body: Record<string, unknown> }[] = []
const callLog: string[] = []

/** perilaku server untuk /api/approvals pada tes void */
let approvalMode: 'ok' | 'deny' | 'offline' = 'ok'
const approvalCalls: unknown[] = []

function fakeServer(sync: 'ack' | 'offline' | 'reject' = 'offline', settingsExtra: Record<string, unknown> = {}) {
  return vi.fn(async (url: string, init?: RequestInit) => {
    callLog.push(url.split('?')[0])
    if (url.startsWith('/api/approvals')) {
      approvalCalls.push(JSON.parse(init!.body as string))
      if (approvalMode === 'offline') throw new TypeError('offline')
      if (approvalMode === 'deny') return new Response(JSON.stringify({ message: 'x' }), { status: 422 })
      return new Response(JSON.stringify({ token: 'tok-abc', expires_in: 300, approver: { id: 9, name: 'Bu Tini' } }), { status: 200 })
    }
    if (url.startsWith('/api/sales/lookup')) return new Response(JSON.stringify({ message: 'tidak ada' }), { status: 404 })
    if (url.startsWith('/api/sync')) {
      if (sync === 'offline') throw new TypeError('offline')
      const ops = JSON.parse(init!.body as string).operations as { id: string }[]
      const results = ops.map((o) => (sync === 'ack' ? { id: o.id, status: 'acknowledged' } : { id: o.id, status: 'rejected', errors: ['Total tidak sama'] }))
      return new Response(JSON.stringify({ results }), { status: 200 })
    }
    if (url === '/api/orders') return new Response(JSON.stringify({ data: INBOX, summary: { new: 1, done: 1 } }), { status: 200 })
    const orderAction = url.match(/^\/api\/orders\/(\d+)\/(confirm|ready|cancel)$/)
    if (orderAction) {
      const o = INBOX.find((x) => x.id === Number(orderAction[1]))!
      const body = JSON.parse(init?.body as string)
      orderCalls.push({ action: orderAction[2], body })
      if (orderMode === 'short' && orderAction[2] === 'confirm') {
        return new Response(JSON.stringify({ message: 'Stok tidak cukup untuk dikonfirmasi. Mie Goreng: butuh 2, yang bisa dijanjikan hanya 1.' }), { status: 422 })
      }
      o.status = { confirm: 'confirmed', ready: 'ready', cancel: 'cancelled' }[orderAction[2] as 'confirm' | 'ready' | 'cancel']
      if (orderAction[2] === 'cancel') cancelReason = body.reason
      return new Response(JSON.stringify(orderDetailBody(o)), { status: 200 })
    }
    const orderDetail = url.match(/^\/api\/orders\/(\d+)$/)
    if (orderDetail) return new Response(JSON.stringify(orderDetailBody(INBOX.find((x) => x.id === Number(orderDetail[1]))!)), { status: 200 })
    if (url.startsWith('/api/receivables')) {
      return new Response(JSON.stringify({
        as_of: '2026-12-31',
        totals: { buckets: { current: 10000, d1_7: 0, d8_30: 25000, d31_plus: 0 }, receivable: 35000, overdue: 25000, customers: RECEIVABLES.length,
          overdue_without_phone: RECEIVABLES.filter((r) => r.phone_missing).length, store_credit: 4000 },
        customers: RECEIVABLES,
      }), { status: 200 })
    }
    if (/^\/api\/customers\/\d+\/reminders/.test(url)) {
      remindCalls.push(url)
      return new Response(JSON.stringify({ customer_id: 1 }), { status: 200 })
    }
    const openItems = url.match(/^\/api\/customers\/(\d+)\/open-items/)
    if (openItems) {
      const c = CUSTOMERS.find((x) => x.id === Number(openItems[1]))!
      return new Response(JSON.stringify({ customer_id: c.id, balance: c.balance, store_credit: Math.max(0, -c.balance), items: c.balance > 0 ? [{ ref: 'sale:1', type: 'charge', due_date: '2026-12-16', open: c.balance }] : [] }), { status: 200 })
    }
    if (/^\/api\/customers\/\d+\/payments/.test(url)) {
      payCalls.push({ url, body: JSON.parse(init!.body as string) })
      if (payMode === 'offline') throw new TypeError('offline')
      if (payMode === 'no-shift') return new Response(JSON.stringify({ message: 'Buka shift dulu: pembayaran tunai masuk ke laci shift yang sedang terbuka.' }), { status: 422 })
      const body = JSON.parse(init!.body as string)
      const c = CUSTOMERS.find((x) => x.id === Number(url.match(/customers\/(\d+)/)![1]))!
      const applied = Math.min(body.amount, Math.max(0, c.balance))
      c.balance -= body.amount
      return new Response(JSON.stringify({ id: c.id, balance: c.balance, applied, store_credit_added: body.amount - applied, duplicate: false }), { status: 201 })
    }
    if (url.startsWith('/api/customers')) return new Response(JSON.stringify({ server_time: '2026-12-09T10:00:00Z', data: CUSTOMERS }), { status: 200 })
    const body = url.startsWith('/api/items')
      ? { server_time: '2026-12-09T10:00:00Z', items: ITEMS }
      : url.startsWith('/api/units')
        ? [{ id: 1, name: 'pcs' }]
        : { shop_name: 'Toko Bu Tini', rounding: 0, ...settingsExtra }
    return new Response(JSON.stringify(body), { status: 200 })
  })
}

const session = { token: 't', user: { id: 1, name: 'Sari', username: 'sari', role: 'cashier' as const }, device: { id: 1, code: 'K1' } }

/**
 * Tunggu penulisan IndexedDB palsu dan render ulang sampai tuntas: sedikitnya 60 ms, lalu terus selama tampilan masih berubah
 * (dua pengamatan berturut-turut sama), dengan batas 3 detik. Waktu tetap saja goyah saat mesin sibuk.
 */
const settle = async () => {
  await flushPromises()
  await new Promise((r) => setTimeout(r, 60))
  let prev = document.body.innerHTML
  for (let i = 0; i < 60; i++) {
    await flushPromises()
    await new Promise((r) => setTimeout(r, 50))
    const now = document.body.innerHTML
    if (now === prev) break
    prev = now
  }
  await flushPromises()
}

async function open(sync: 'ack' | 'offline' | 'reject' = 'offline', settingsExtra: Record<string, unknown> = {}, withShift = true) {
  for (const t of [db.items, db.meta, db.carts, db.sales, db.outbox, db.receiptLog, db.shifts, db.movements, db.returns, db.voids, db.customers]) await t.clear()
  if (withShift) await db.shifts.put({ id: 'sh-1', userId: 1, deviceCode: 'K1', openedAt: '2026-12-09T00:00:00.000Z', openingFloat: 100000, closedAt: null, countedCash: null, status: 'open' })
  approvalMode = 'ok'
  approvalCalls.length = 0
  vi.stubGlobal('fetch', fakeServer(sync, settingsExtra))
  setSession({ token: 't', deviceKey: 'k' })
  setActivePinia(createPinia())
  const w = mount(CashierView, { props: { session: { ...session, user: { ...session.user, role: roleForTest } } }, attachTo: document.body })
  // siap = barang sudah tampil dan status shift sudah dimuat (bukan menunggu waktu tetap)
  await vi.waitFor(() => {
    expect(w.findAll('.product').length).toBeGreaterThan(0)
    expect(w.find('.banner').exists()).toBe(!withShift)
  })
  await settle()
  return w
}

/** Isi satu barang lalu bayar uang pas lewat lembar pembayaran. */
async function payExact(w: Awaited<ReturnType<typeof open>>) {
  await w.findAll('.product')[0].trigger('click')
  await settle()
  await w.findAll('button').find((b) => b.text() === 'Bayar')!.trigger('click')
  await settle()
  await w.findAll('.quick .chip')[0].trigger('click')
  await settle()
  await w.findAll('button').find((b) => b.text() === 'Simpan penjualan')!.trigger('click')
  await vi.waitFor(async () => expect(await db.sales.count()).toBeGreaterThan(0))
  await settle()
}

const cartText = (w: Awaited<ReturnType<typeof open>>) => w.find('.cart').text()

beforeEach(() => {
  localStorage.clear() // catatan nomor urut tingkat perangkat
  CUSTOMERS = []
  roleForTest = 'cashier'
  orderWa = 'https://wa.me/6281234567890?text=Halo'
  orderMode = 'ok'
  orderShortfall = false
  cancelReason = null
  orderCalls.length = 0
  INBOX[0].status = 'new'
  RECEIVABLES = []
  remindCalls.length = 0
  payMode = 'ok'
  payCalls.length = 0
  callLog.length = 0
  document.body.innerHTML = ''
})

describe('CashierView', () => {
  it('menampilkan nama toko dan barang hasil sinkron', async () => {
    const w = await open()
    expect(w.text()).toContain('Toko Bu Tini')
    expect(w.text()).toContain('Mie Goreng Indomie')
    expect(w.text()).toContain('Rp 3.500')
  })

  it('kartu barang menampilkan stok; barang minus dan habis diberi tanda tetapi tetap bisa dijual', async () => {
    const original = ITEMS.map((i) => i.stock_qty)
    ITEMS[1].stock_qty = 0
    ITEMS[2].stock_qty = -2
    try {
      const w = await open('offline')
      const text = w.findAll('.product').map((p) => p.text()).join('|')
      expect(text).toContain('Stok 20')
      expect(text).toContain('Habis')
      expect(text).toContain('Minus 2')

      // barang habis tetap bisa dimasukkan ke keranjang
      await w.findAll('.product')[1].trigger('click')
      await settle()
      expect(w.find('.cart').text()).toContain('Teh Botol Sosro')
    } finally {
      ITEMS.forEach((i, n) => (i.stock_qty = original[n]))
    }
  })

  it('barang yang semua batchnya kedaluwarsa diberi tanda dan tidak masuk keranjang; batch layak membukanya', async () => {
    const original = { b1: ITEMS[1].batches, t1: ITEMS[1].tracks_expiry, b2: ITEMS[2].batches, t2: ITEMS[2].tracks_expiry }
    Object.assign(ITEMS[1], { tracks_expiry: true, batches: [{ expiry_date: '2020-01-01', qty: 3 }] }) // lewat
    Object.assign(ITEMS[2], { tracks_expiry: true, batches: [{ expiry_date: '2020-01-01', qty: 3 }, { expiry_date: '2999-01-01', qty: 9 }] }) // ada yang layak
    try {
      const w = await open('offline')
      const cards = w.findAll('.product')
      expect(cards[1].text()).toContain('Kedaluwarsa')
      expect(cards[1].classes()).toContain('expired')
      expect(cards[2].text()).not.toContain('Kedaluwarsa')

      await cards[1].trigger('click')
      await settle()
      expect(w.text()).toContain('Teh Botol Sosro kedaluwarsa, tidak boleh dijual')
      expect(w.find('.cart').text()).not.toContain('Teh Botol Sosro')

      await cards[2].trigger('click')
      await settle()
      expect(w.find('.cart').text()).toContain('Minyak Goreng Bimoli')
    } finally {
      ITEMS[1].batches = original.b1
      ITEMS[1].tracks_expiry = original.t1
      ITEMS[2].batches = original.b2
      ITEMS[2].tracks_expiry = original.t2
    }
  })

  it('penjualan yang belum terkirim langsung mengurangi stok yang ditampilkan', async () => {
    const w = await open('offline')
    await payExact(w) // Mie Goreng Indomie x1; server offline -> antrean
    await w.findAll('button').find((b) => b.text() === 'Selesai')!.trigger('click')
    await settle()
    expect(w.findAll('.product')[0].text()).toContain('Stok 19') // 20 dari server - 1 yang belum terkirim
  })

  it('mengetuk kartu barang memasukkannya ke keranjang dengan total benar', async () => {
    const w = await open()
    await w.findAll('.product')[0].trigger('click')
    await settle()
    expect(cartText(w)).toContain('Mie Goreng Indomie')
    expect(cartText(w)).toContain('Total')
    expect(cartText(w)).toContain('Rp 3.500')
  })

  it('pencarian toleran salah ketik menyaring barang', async () => {
    const w = await open()
    await w.find('input[type=search]').setValue('gorang')
    await vi.waitFor(() => expect(w.findAll('.product').length).toBeGreaterThan(0))
    const names = w.findAll('.product strong').map((e) => e.text())
    expect(names).toEqual(expect.arrayContaining(['Mie Goreng Indomie', 'Minyak Goreng Bimoli 2 L']))
    expect(names).not.toContain('Teh Botol Sosro')
  })

  it('Enter pada barcode persis menambah barang dan mengosongkan kolom cari', async () => {
    const w = await open()
    const input = w.find('input[type=search]')
    await input.setValue('8991')
    await w.find('form.search').trigger('submit')
    await settle()
    expect(cartText(w)).toContain('Teh Botol Sosro')
    expect((input.element as HTMLInputElement).value).toBe('')
  })

  it('barcode tidak dikenal memberi pemberitahuan dan keranjang tetap kosong', async () => {
    const w = await open()
    const input = w.find('input[type=search]')
    await input.setValue('0000000')
    await w.find('form.search').trigger('submit')
    await settle()
    expect(w.find('.toast').text()).toContain('tidak ditemukan')
    expect(cartText(w)).toContain('Pindai barcode atau pilih barang')
  })

  it('jumlah 10 memicu harga grosir di keranjang', async () => {
    const w = await open()
    await w.findAll('.product')[0].trigger('click')
    await flushPromises()
    const qty = w.find('.stepper input')
    await qty.setValue('10')
    await qty.trigger('change')
    await settle()
    expect(cartText(w)).toContain('Harga grosir')
    expect(cartText(w)).toContain('Rp 33.000')
  })

  it('tahan lalu lanjutkan: keranjang kosong, ada chip Ditahan, isi pulih saat dilanjutkan', async () => {
    const w = await open()
    await w.findAll('.product')[0].trigger('click')
    await flushPromises()
    await w.findAll('button').find((b) => b.text() === 'Tahan')!.trigger('click')
    await settle()

    expect(cartText(w)).toContain('Pindai barcode atau pilih barang')
    const chip = w.findAll('button.chip').find((b) => b.text().startsWith('Ditahan'))!
    expect(chip.text()).toContain('(1)')

    await chip.trigger('click')
    await w.find('.held .chip').trigger('click')
    await settle()
    expect(cartText(w)).toContain('Mie Goreng Indomie')
  })

  it('tab Favorit hanya menampilkan barang favorit', async () => {
    const w = await open()
    await w.findAll('[role=tab]')[1].trigger('click')
    expect(w.findAll('.product strong').map((e) => e.text())).toEqual(['Minyak Goreng Bimoli 2 L'])
  })

  it('Bayar: nonaktif saat keranjang kosong; bayar uang pas menyimpan penjualan bernomor struk dan menandai belum terkirim', async () => {
    const w = await open()
    const bayar = () => w.findAll('button').find((b) => b.text() === 'Bayar')!
    expect(bayar().attributes('disabled')).toBeDefined()

    await w.findAll('.product')[0].trigger('click')
    await settle()
    await bayar().trigger('click')
    await settle()
    await w.findAll('.quick .chip')[0].trigger('click') // Uang pas
    await settle()
    await w.findAll('button').find((b) => b.text() === 'Simpan penjualan')!.trigger('click')
    // menunggu kondisi, bukan waktu: tulisan IndexedDB dan render ulang bisa lambat saat mesin sibuk
    await vi.waitFor(() => expect(w.find('.toast').text()).toMatch(/Tersimpan TKN-K1-\d{8}-0001 · Rp 3\.500/))
    await vi.waitFor(() => expect(w.find('.pending').text()).toContain('1 penjualan belum terkirim'))
    expect(cartText(w)).toContain('Pindai barcode atau pilih barang')
    expect(await db.sales.count()).toBe(1)
    expect(await db.outbox.count()).toBe(1)
  })

  it('setelah dibayar dengan sinyal: penjualan terkirim otomatis dan lencana hilang', async () => {
    const w = await open('ack')
    await payExact(w)
    expect(w.find('.pending').exists()).toBe(false)
    expect((await db.outbox.toArray())[0].status).toBe('acknowledged')
  })

  it('penjualan ditolak server: lencana merah muncul dan antrean tidak dikirim ulang', async () => {
    const w = await open('reject')
    await payExact(w)
    await vi.waitFor(() => expect(w.find('.pending.bad').text()).toContain('1 penjualan ditolak server'))
    await vi.waitFor(async () => expect((await db.outbox.toArray())[0].lastError).toBe('Total tidak sama'))
  })

  it('tunai lebih: kembalian tampil di lembar bayar dan di pemberitahuan setelah disimpan', async () => {
    const w = await open()
    await w.findAll('.product')[0].trigger('click') // Rp 3.500
    await settle()
    await w.findAll('button').find((b) => b.text() === 'Bayar')!.trigger('click')
    await settle()
    await w.findAll('.quick .chip').find((c) => c.text() === 'Rp 5.000')!.trigger('click')
    await settle()
    expect(w.find('.change').text()).toContain('Rp 1.500')
    await w.findAll('button').find((b) => b.text() === 'Simpan penjualan')!.trigger('click')
    await settle()
    expect(w.find('.toast').text()).toContain('Kembalian Rp 1.500')
    expect((await db.sales.toArray())[0].payments).toEqual([{ method: 'cash', amount: 3500, tendered: 5000, change: 1500 }])
  })

  it('uang kurang: tombol simpan nonaktif dan menunjukkan kekurangan; tidak ada penjualan tersimpan', async () => {
    const w = await open()
    await w.findAll('.product')[1].trigger('click') // Teh Rp 5.000
    await settle()
    await w.findAll('button').find((b) => b.text() === 'Bayar')!.trigger('click')
    await settle()
    await w.find('.custom input').setValue('2000')
    await w.find('.custom').trigger('submit')
    await settle()
    const save = w.findAll('button').find((b) => b.text().startsWith('Kurang'))!
    expect(save.text()).toBe('Kurang Rp 3.000')
    expect(save.attributes('disabled')).toBeDefined()
    expect(await db.sales.count()).toBe(0)
  })

  it('QRIS tidak ditawarkan bila dimatikan di pengaturan', async () => {
    const w = await open()
    await w.findAll('.product')[0].trigger('click')
    await settle()
    await w.findAll('button').find((b) => b.text() === 'Bayar')!.trigger('click')
    await settle()
    expect(w.findAll('button').some((b) => b.text() === 'QRIS')).toBe(false)
  })

  it('QRIS aktif: terpisah QRIS + tunai; QRIS melebihi sisa ditolak; penjualan mencatat kedua metode', async () => {
    const w = await open('offline', { qris_enabled: true, qris_image_url: 'https://toko.example/qris.png' })
    await w.findAll('.product')[1].trigger('click') // Teh Rp 5.000
    await settle()
    await w.findAll('button').find((b) => b.text() === 'Bayar')!.trigger('click')
    await settle()

    await w.findAll('button').find((b) => b.text() === 'QRIS')!.trigger('click')
    expect(w.find('.qris img').attributes('src')).toBe('https://toko.example/qris.png')

    await w.find('.qris input').setValue('9000') // lebih dari sisa
    await w.findAll('button').find((b) => b.text() === 'Pembayaran sudah masuk')!.trigger('click')
    expect(w.find('[role=alert]').text()).toContain('QRIS tidak boleh melebihi')

    await w.find('.qris input').setValue('2000')
    await w.findAll('button').find((b) => b.text() === 'Pembayaran sudah masuk')!.trigger('click')
    await settle()
    await w.findAll('.quick .chip').find((c) => c.text() === 'Uang pas')!.trigger('click') // sisa 3.000 tunai
    await settle()
    await w.findAll('button').find((b) => b.text() === 'Simpan penjualan')!.trigger('click')
    await settle()

    expect((await db.sales.toArray())[0].payments).toEqual([
      { method: 'qris', amount: 2000 },
      { method: 'cash', amount: 3000, tendered: 3000, change: 0 },
    ])
  })

  describe('struk', () => {
    const btn = (w: Awaited<ReturnType<typeof open>>, text: string) => w.findAll('button').find((b) => b.text() === text)!
    const sheet = (w: Awaited<ReturnType<typeof open>>) => w.find('[aria-label=Struk]')

    async function reopenFromHistory(w: Awaited<ReturnType<typeof open>>) {
      await btn(w, 'Selesai').trigger('click') // tutup struk
      await btn(w, 'Riwayat').trigger('click')
      await settle()
      await w.find('[aria-label="Riwayat penjualan"] li button').trigger('click')
      await settle()
    }

    beforeEach(() => {
      vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }))
      vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
      vi.stubGlobal('open', vi.fn())
      Reflect.deleteProperty(navigator, 'bluetooth')
    })

    it('setelah dibayar struk langsung tampil: toko, nomor, barang, total, dan kembalian', async () => {
      const w = await open()
      await w.findAll('.product')[0].trigger('click')
      await settle()
      await btn(w, 'Bayar').trigger('click')
      await settle()
      await w.findAll('.quick .chip').find((c) => c.text() === 'Rp 5.000')!.trigger('click')
      await btn(w, 'Simpan penjualan').trigger('click')
      await settle()
      const t = sheet(w).text()
      for (const part of ['Toko Bu Tini', 'TKN-K1-', 'Mie Goreng Indomie', 'TOTAL', 'Kembali', 'Rp 1.500']) expect(t).toContain(part)
      expect(t).not.toContain('SALINAN')
    })

    it('hanya melihat struk tidak dihitung pemberian: dibuka lagi tetap asli', async () => {
      const w = await open()
      await payExact(w)
      await reopenFromHistory(w)
      expect(sheet(w).text()).not.toContain('SALINAN')
      expect(await db.receiptLog.count()).toBe(0)
    })

    it('PDF diunduh lalu dibuka lagi dari Riwayat: bertanda SALINAN ke-2', async () => {
      const w = await open()
      await payExact(w)
      await btn(w, 'PDF').trigger('click')
      await settle()
      expect(HTMLAnchorElement.prototype.click).toHaveBeenCalled()
      expect(sheet(w).text()).toContain('PDF diunduh.')
      expect(sheet(w).text()).toContain('Sudah diberikan 1×')

      await reopenFromHistory(w)
      expect(sheet(w).text()).toContain('SALINAN (cetak ke-2)')
      expect(sheet(w).text()).toContain('Sudah diberikan 1×')
    })

    it('WhatsApp: nomor salah ditolak tanpa mencatat; nomor benar membuka tautan wa.me dan mencatat', async () => {
      const w = await open()
      await payExact(w)
      await w.find('.wa input').setValue('abc')
      await w.find('.wa').trigger('submit')
      await settle()
      expect(sheet(w).find('[role=alert]').text()).toContain('Nomor WhatsApp tidak valid')
      expect(window.open).not.toHaveBeenCalled()
      expect(await db.receiptLog.count()).toBe(0)

      await w.find('.wa input').setValue('0812-3456-7890')
      await w.find('.wa').trigger('submit')
      await settle()
      expect((window.open as unknown as ReturnType<typeof vi.fn>).mock.calls[0][0]).toMatch(/^https:\/\/wa\.me\/6281234567890\?text=/)
      expect(await db.receiptLog.count()).toBe(1)
    })

    it('tombol Cetak tidak ada bila printer dimatikan di pengaturan', async () => {
      const w = await open()
      await payExact(w)
      expect(w.findAll('button').some((b) => b.text() === 'Cetak')).toBe(false)
    })

    it('printer aktif: Cetak mengirim byte ESC/POS lalu mencatat pemberian', async () => {
      const writes: Uint8Array[] = []
      const ch = { properties: { write: true, writeWithoutResponse: false }, writeValue: async (v: Uint8Array) => void writes.push(v) }
      const gatt = { connected: false, connect: async () => { gatt.connected = true; return gatt }, getPrimaryServices: async () => [{ getCharacteristics: async () => [ch] }] }
      Object.defineProperty(navigator, 'bluetooth', { configurable: true, value: { requestDevice: async () => ({ gatt }) } })
      const { resetPrinterConnection } = await import('../lib/printer')
      resetPrinterConnection()

      const w = await open('offline', { printer_enabled: true })
      await payExact(w)
      await btn(w, 'Cetak').trigger('click')
      await settle()

      const all = writes.flatMap((c) => [...c])
      expect(all.slice(0, 2)).toEqual([0x1b, 0x40])
      expect(all.slice(-4)).toEqual([0x1d, 0x56, 0x42, 0x00])
      expect(new TextDecoder().decode(Uint8Array.from(all))).toContain('TKN-K1-')
      expect(sheet(w).text()).toContain('Struk dicetak.')
      expect(await db.receiptLog.count()).toBe(1)
    })

    it('printer putus di tengah cetak: pesan jelas, tidak dicatat sebagai diberikan, bisa dicoba lagi', async () => {
      let n = 0
      const ch = { properties: { write: true, writeWithoutResponse: false }, writeValue: async () => { if (++n === 2) throw new Error('GATT lost') } }
      const gatt = { connected: false, connect: async () => { gatt.connected = true; return gatt }, getPrimaryServices: async () => [{ getCharacteristics: async () => [ch] }] }
      Object.defineProperty(navigator, 'bluetooth', { configurable: true, value: { requestDevice: async () => ({ gatt }) } })
      const { resetPrinterConnection } = await import('../lib/printer')
      resetPrinterConnection()

      const w = await open('offline', { printer_enabled: true })
      await payExact(w)
      await btn(w, 'Cetak').trigger('click')
      await settle()

      expect(sheet(w).find('[role=alert]').text()).toContain('terputus')
      expect(sheet(w).find('[role=alert]').text()).toContain('tercetak sebagian')
      expect(await db.receiptLog.count()).toBe(0)
      expect(sheet(w).text()).not.toContain('SALINAN')
    })
  })

  describe('shift', () => {
    const btn = (w: Awaited<ReturnType<typeof open>>, text: string) => w.findAll('button').find((b) => b.text() === text)!
    const shiftSheet = (w: Awaited<ReturnType<typeof open>>) => w.find('[aria-label=Shift]')

    beforeEach(() => {
      Reflect.deleteProperty(navigator, 'bluetooth')
    })

    it('tanpa shift: ada pengingat, Bayar membuka jendela shift dan tidak membuka pembayaran', async () => {
      const w = await open('offline', {}, false)
      expect(w.find('.banner').text()).toContain('Shift belum dibuka')

      await w.findAll('.product')[0].trigger('click')
      await settle()
      await btn(w, 'Bayar').trigger('click')
      await settle()

      expect(w.find('.toast').text()).toContain('Buka shift dulu')
      expect(shiftSheet(w).exists()).toBe(true)
      expect(w.find('[aria-label=Pembayaran]').exists()).toBe(false)
    })

    it('membuka shift: modal wajib diisi (0 sah), mencatat dan mengantre, pengingat hilang, lalu bisa bayar', async () => {
      const w = await open('offline', {}, false)
      await btn(w, 'Buka shift').trigger('click')
      await settle()

      await shiftSheet(w).find('form').trigger('submit') // kolom modal masih kosong
      await settle()
      expect(shiftSheet(w).find('[role=alert]').text()).toContain('Isi modal awal')
      expect(await db.shifts.count()).toBe(0)

      await w.find('input[aria-label="Modal awal"]').setValue('100.000')
      await shiftSheet(w).find('form').trigger('submit')
      await settle()

      expect(shiftSheet(w).exists()).toBe(false)
      expect(w.find('.banner').exists()).toBe(false)
      const [shift] = await db.shifts.toArray()
      expect(shift).toMatchObject({ openingFloat: 100000, status: 'open', userId: 1, deviceCode: 'K1' })
      expect((await db.outbox.get(shift.id))?.type).toBe('shift_open')

      await w.findAll('.product')[0].trigger('click')
      await settle()
      await btn(w, 'Bayar').trigger('click')
      await settle()
      expect(w.find('[aria-label=Pembayaran]').exists()).toBe(true)
    })

    it('kas keluar: alasan wajib; yang tercatat tampil di daftar dan masuk antrean', async () => {
      const w = await open()
      await btn(w, 'Shift').trigger('click')
      await settle()

      await w.find('input[aria-label="Jumlah kas"]').setValue('5000')
      await shiftSheet(w).find('form.move').trigger('submit')
      await settle()
      expect(shiftSheet(w).find('[role=alert]').text()).toContain('Alasan wajib')
      expect(await db.movements.count()).toBe(0)

      await w.find('input[aria-label="Alasan kas"]').setValue('bayar kurir')
      await shiftSheet(w).find('form.move').trigger('submit')
      await settle()

      expect(shiftSheet(w).find('[aria-label="Kas shift ini"]').text()).toContain('bayar kurir')
      expect(shiftSheet(w).find('[aria-label="Kas shift ini"]').text()).toContain('-Rp 5.000')
      expect((await db.outbox.toArray()).filter((o) => o.type === 'cash_movement')).toHaveLength(1)
    })

    it('tutup shift: hitungan buta (jumlah seharusnya tidak tampil), harus dikonfirmasi, lalu terkunci', async () => {
      const w = await open()
      await payExact(w) // penjualan Rp 3.500 tunai: seharusnya di laci 100.000 + 3.500 = 103.500
      await btn(w, 'Selesai').trigger('click') // tutup struk
      await btn(w, 'Shift').trigger('click')
      await settle()

      expect(shiftSheet(w).text()).not.toContain('103.500')
      expect(shiftSheet(w).text()).toContain('sengaja tidak ditampilkan')

      await w.find('input[aria-label="Uang di laci"]').setValue('103000')
      await shiftSheet(w).find('form.end').trigger('submit')
      await settle()
      expect(shiftSheet(w).find('[aria-label="Konfirmasi tutup shift"]').exists()).toBe(true)
      expect((await db.shifts.toArray())[0].status).toBe('open') // belum ditutup sebelum konfirmasi

      await btn(w, 'Ya, tutup shift').trigger('click')
      await settle()

      const text = shiftSheet(w).text()
      expect(text).toContain('Shift ditutup dan terkunci')
      expect(text).not.toMatch(/103\.(500|000)|selisih\s*:?\s*-?Rp/i)
      const [shift] = await db.shifts.toArray()
      expect(shift).toMatchObject({ status: 'closed', countedCash: 103000 })
      const close = (await db.outbox.toArray()).find((o) => o.type === 'shift_close')!
      expect(close.type === 'shift_close' && close.payload).toMatchObject({ countedCash: 103000, salesCount: 1, movementsCount: 0 })

      await btn(w, 'Selesai').trigger('click')
      await settle()
      expect(w.find('.banner').text()).toContain('Shift belum dibuka')
      await w.findAll('.product')[0].trigger('click')
      await settle()
      await btn(w, 'Bayar').trigger('click')
      await settle()
      expect(w.find('[aria-label=Pembayaran]').exists()).toBe(false) // terkunci: tidak bisa menjual lagi
    })

    it('membatalkan konfirmasi menutup tidak menutup shift', async () => {
      const w = await open()
      await btn(w, 'Shift').trigger('click')
      await settle()
      await w.find('input[aria-label="Uang di laci"]').setValue('100000')
      await shiftSheet(w).find('form.end').trigger('submit')
      await settle()
      await btn(w, 'Batal').trigger('click')
      await settle()
      expect((await db.shifts.toArray())[0].status).toBe('open')
      expect(await db.outbox.count()).toBe(0)
    })

    it('hitungan uang kosong: ditolak dengan pesan', async () => {
      const w = await open()
      await btn(w, 'Shift').trigger('click')
      await settle()
      await shiftSheet(w).find('form.end').trigger('submit')
      await settle()
      expect(shiftSheet(w).find('[role=alert]').text()).toContain('Hitung uang')
      expect(shiftSheet(w).find('[aria-label="Konfirmasi tutup shift"]').exists()).toBe(false)
    })
  })

  describe('retur', () => {
    const btn = (w: Awaited<ReturnType<typeof open>>, text: string) => w.findAll('button').find((b) => b.text() === text)!
    const sheet = (w: Awaited<ReturnType<typeof open>>) => w.find('[aria-label=Retur]')

    beforeEach(() => {
      Reflect.deleteProperty(navigator, 'bluetooth')
    })

    async function sellOne(w: Awaited<ReturnType<typeof open>>) {
      await payExact(w) // Mie Goreng Indomie Rp 3.500 tunai pas
      await btn(w, 'Selesai').trigger('click') // tutup struk
      return (await db.sales.toArray())[0]
    }

    async function search(w: Awaited<ReturnType<typeof open>>, no: string) {
      await btn(w, 'Retur').trigger('click')
      await settle()
      await w.find('input[aria-label="Nomor struk"]').setValue(no)
      await sheet(w).find('form.find').trigger('submit')
      await settle()
    }

    it('alur penuh: cari struk, pilih jumlah, proses; tersimpan dengan nomor, shift pemroses, dan masuk antrean', async () => {
      const w = await open()
      const sale = await sellOne(w)
      await search(w, sale.receiptNo)

      expect(sheet(w).text()).toContain('Mie Goreng Indomie')
      expect(btn(w, 'Proses retur').attributes('disabled')).toBeDefined() // belum memilih barang

      await sheet(w).find('[aria-label="Tambah retur Mie Goreng Indomie"]').trigger('click')
      await settle()
      expect(sheet(w).text()).toContain('Rp 3.500')
      await btn(w, 'Proses retur').trigger('click')
      await settle()

      expect(sheet(w).exists()).toBe(false)
      expect(w.find('.toast').text()).toMatch(/Retur RTN-K1-\d{8}-0001 tersimpan · kembalikan Rp 3\.500 \(tunai Rp 3\.500\)/)
      const [r] = await db.returns.toArray()
      expect(r).toMatchObject({ saleId: sale.id, total: 3500, shiftId: 'sh-1', refunds: [{ method: 'cash', amount: 3500 }] })
      expect(r.lines[0]).toMatchObject({ lineIndex: 0, qty: 1, amount: 3500, condition: 'resellable' })
      expect((await db.outbox.get(r.id))?.type).toBe('return')
    })

    it('kondisi barang bisa dipilih dan tercatat (rusak)', async () => {
      const w = await open()
      const sale = await sellOne(w)
      await search(w, sale.receiptNo)
      await sheet(w).find('[aria-label="Tambah retur Mie Goreng Indomie"]').trigger('click')
      await settle()
      await sheet(w).find('select[aria-label="Kondisi Mie Goreng Indomie"]').setValue('damaged')
      await btn(w, 'Proses retur').trigger('click')
      await settle()
      expect((await db.returns.toArray())[0].lines[0].condition).toBe('damaged')
    })

    it('nomor struk tidak dikenal: pesan jelas dan tidak ada daftar barang', async () => {
      const w = await open()
      await search(w, 'TKN-ZZ-20260101-0001')
      expect(sheet(w).find('[role=alert]').text()).toContain('Struk tidak ditemukan')
      expect(btn(w, 'Proses retur')).toBeUndefined()
    })

    it('tidak bisa meretur lebih dari yang dibeli: tombol tambah mati, dan setelah habis tidak bisa diretur lagi', async () => {
      const w = await open()
      const sale = await sellOne(w)
      await search(w, sale.receiptNo)
      const plus = () => sheet(w).find('[aria-label="Tambah retur Mie Goreng Indomie"]')
      await plus().trigger('click')
      await settle()
      expect(plus().attributes('disabled')).toBeDefined() // dibeli 1, sudah dipilih 1
      await btn(w, 'Proses retur').trigger('click')
      await settle()

      await search(w, sale.receiptNo)
      expect(sheet(w).text()).toContain('sudah diretur 1')
      expect(sheet(w).text()).toContain('sudah habis diretur')
      expect(plus().attributes('disabled')).toBeDefined()
      expect(await db.returns.count()).toBe(1)
    })

    it('di luar batas hari: pesan dan tombol proses mati', async () => {
      const w = await open()
      const sale = await sellOne(w)
      await db.sales.update(sale.id, { createdAt: new Date(Date.now() - 30 * 24 * 3600 * 1000).toISOString() })
      await search(w, sale.receiptNo)
      await sheet(w).find('[aria-label="Tambah retur Mie Goreng Indomie"]').trigger('click')
      await settle()
      expect(sheet(w).find('[role=alert]').text()).toContain('batas retur 7 hari')
      expect(btn(w, 'Proses retur').attributes('disabled')).toBeDefined()
      expect(await db.returns.count()).toBe(0)
    })

    it('tanpa shift terbuka: ditolak dengan pesan dan tidak tersimpan', async () => {
      const w = await open()
      const sale = await sellOne(w)
      await search(w, sale.receiptNo)
      await sheet(w).find('[aria-label="Tambah retur Mie Goreng Indomie"]').trigger('click')
      await settle()
      await db.shifts.update('sh-1', { status: 'closed', closedAt: new Date().toISOString(), countedCash: 0 })
      await btn(w, 'Proses retur').trigger('click')
      await settle()
      expect(sheet(w).find('[role=alert]').text()).toContain('Shift belum dibuka')
      expect(await db.returns.count()).toBe(0)
    })

    it('struk dibayar tunai + QRIS: pengembalian dibagi tunai dulu lalu QRIS, dan bisa diatur', async () => {
      const w = await open()
      const sale = await sellOne(w)
      // ubah struk lokal: 2 barang @5.000 = Rp 10.000, dibayar tunai 4.000 + QRIS 6.000; yang diretur 1 barang (Rp 5.000)
      await db.sales.update(sale.id, {
        total: 10000, subtotal: 10000,
        lines: [{ ...sale.lines[0], qty: 2, baseQty: 2, unitPrice: 5000, subtotal: 10000, total: 10000 }],
        payments: [{ method: 'cash', amount: 4000, tendered: 4000, change: 0 }, { method: 'qris', amount: 6000 }],
      })
      await search(w, sale.receiptNo)
      await sheet(w).find('[aria-label="Tambah retur Mie Goreng Indomie"]').trigger('click')
      await settle()

      const text = () => sheet(w).find('.sum').text()
      expect(text()).toContain('Rp 5.000')
      expect(text()).toMatch(/Tunai\s*Rp 4\.000/) // tunai dulu sampai batas yang dibayarkan tunai
      expect(text()).toMatch(/QRIS\s*Rp 1\.000/)

      await sheet(w).find('input[aria-label="Bagian tunai"]').setValue('1000')
      await settle()
      expect(text()).toMatch(/Tunai\s*Rp 1\.000/)
      expect(text()).toMatch(/QRIS\s*Rp 4\.000/)
      expect(sheet(w).find('[role=alert]').exists()).toBe(false)

      await sheet(w).find('input[aria-label="Bagian tunai"]').setValue('5000') // tunai melebihi yang dibayar tunai (4.000)
      await settle()
      expect(sheet(w).find('[role=alert]').text()).toContain('melebihi')
      expect(btn(w, 'Proses retur').attributes('disabled')).toBeDefined()
    })
  })

  describe('void', () => {
    const btn = (w: Awaited<ReturnType<typeof open>>, text: string) => w.findAll('button').find((b) => b.text() === text)
    const sheet = (w: Awaited<ReturnType<typeof open>>) => w.find('[aria-label="Void penjualan"]')
    const VOID = 'Batalkan penjualan (void)'

    beforeEach(() => {
      Reflect.deleteProperty(navigator, 'bluetooth')
    })

    async function fill(w: Awaited<ReturnType<typeof open>>, reason = 'salah input', user = 'butini', pin = '482913') {
      await w.find('input[aria-label="Alasan void"]').setValue(reason)
      await w.find('input[aria-label="Nama pengguna penyetuju"]').setValue(user)
      await w.find('input[aria-label="PIN penyetuju"]').setValue(pin)
    }

    it('tombol void muncul di struk shift yang masih terbuka dan belum void', async () => {
      const w = await open()
      await payExact(w) // struk terbuka setelah bayar
      expect(btn(w, VOID)).toBeDefined()
    })

    it('alur penuh: alasan + PIN penyetuju -> persetujuan server -> struk void, antrean, dan pemberitahuan', async () => {
      const w = await open()
      await payExact(w)
      await btn(w, VOID)!.trigger('click')
      await settle()
      await fill(w, 'pelanggan batal beli')
      await sheet(w).find('form').trigger('submit')
      await settle()

      expect(sheet(w).exists()).toBe(false)
      const [sale] = await db.sales.toArray()
      expect(sale.status).toBe('void')
      const [v] = await db.voids.toArray()
      expect(v).toMatchObject({ saleId: sale.id, reason: 'pelanggan batal beli', approverName: 'Bu Tini', approvalToken: 'tok-abc' })
      expect((await db.outbox.get(v.id))?.type).toBe('sale_void')
      expect(approvalCalls[0]).toEqual({ username: 'butini', pin: '482913', purpose: 'void', sale_id: sale.id })
      expect(w.find('[aria-label=Struk]').text()).toContain('VOID')
      expect(btn(w, VOID)).toBeUndefined() // sudah void: tombol hilang
      expect(w.find('.toast').text()).toContain('disetujui Bu Tini')
    })

    it('PIN tidak pernah tersimpan di perangkat dan kolom PIN dikosongkan setelah dipakai', async () => {
      const w = await open()
      await payExact(w)
      await btn(w, VOID)!.trigger('click')
      await settle()
      approvalMode = 'deny'
      await fill(w)
      await sheet(w).find('form').trigger('submit')
      await settle()

      expect((w.find('input[aria-label="PIN penyetuju"]').element as HTMLInputElement).value).toBe('')
      const dump = JSON.stringify({ meta: await db.meta.toArray(), outbox: await db.outbox.toArray(), voids: await db.voids.toArray(), sales: await db.sales.toArray() })
      expect(dump).not.toContain('482913')
    })

    it('PIN salah: pesan jelas, tidak ada yang berubah', async () => {
      approvalMode = 'deny'
      const w = await open()
      await payExact(w)
      await btn(w, VOID)!.trigger('click')
      await settle()
      approvalMode = 'deny'
      await fill(w, 'salah input', 'butini', '000000')
      await sheet(w).find('form').trigger('submit')
      await settle()

      expect(sheet(w).find('[role=alert]').text()).toContain('Persetujuan gagal')
      expect((await db.sales.toArray())[0].status).toBe('completed')
      expect(await db.voids.count()).toBe(0)
    })

    it('tanpa sinyal: pesan jelas bahwa void butuh online, tidak ada yang berubah', async () => {
      const w = await open()
      await payExact(w)
      await btn(w, VOID)!.trigger('click')
      await settle()
      approvalMode = 'offline'
      await fill(w)
      await sheet(w).find('form').trigger('submit')
      await settle()

      expect(sheet(w).find('[role=alert]').text()).toContain('online')
      expect((await db.sales.toArray())[0].status).toBe('completed')
      expect(await db.voids.count()).toBe(0)
    })

    it('alasan atau penyetuju kosong: ditolak tanpa menghubungi server', async () => {
      const w = await open()
      await payExact(w)
      await btn(w, VOID)!.trigger('click')
      await settle()

      await fill(w, '', 'butini', '482913')
      await sheet(w).find('form').trigger('submit')
      await settle()
      expect(sheet(w).find('[role=alert]').text()).toContain('Alasan void wajib')

      await fill(w, 'x', '', '')
      await sheet(w).find('form').trigger('submit')
      await settle()
      expect(sheet(w).find('[role=alert]').text()).toContain('Isi nama pengguna dan PIN')
      expect(approvalCalls).toHaveLength(0)
    })

    it('struk dari shift yang sudah ditutup tidak punya tombol void (gunakan retur)', async () => {
      const w = await open()
      await payExact(w)
      w.unmount()

      // shift lama ditutup, kasir membuka shift baru, aplikasi dibuka ulang
      await db.shifts.update('sh-1', { status: 'closed', closedAt: new Date().toISOString(), countedCash: 0 })
      await db.shifts.put({ id: 'sh-2', userId: 1, deviceCode: 'K1', openedAt: new Date().toISOString(), openingFloat: 0, closedAt: null, countedCash: null, status: 'open' })
      setActivePinia(createPinia())
      const w2 = mount(CashierView, { props: { session }, attachTo: document.body })
      await vi.waitFor(() => expect(w2.findAll('.product').length).toBeGreaterThan(0))
      await settle()

      await btn(w2, 'Riwayat')!.trigger('click')
      await settle()
      await w2.find('[aria-label="Riwayat penjualan"] li button').trigger('click')
      await settle()

      expect(w2.find('[aria-label=Struk]').exists()).toBe(true)
      expect(btn(w2, VOID)).toBeUndefined()
    })
  })

  it('401 saat sinkron (perangkat dicabut) memicu keluar', async () => {
    for (const t of [db.items, db.meta, db.carts, db.sales, db.outbox, db.receiptLog]) await t.clear()
    vi.stubGlobal('fetch', vi.fn(async () => new Response('{}', { status: 401 })))
    setSession({ token: 't', deviceKey: 'k' })
    setActivePinia(createPinia())
    const w = mount(CashierView, { props: { session }, attachTo: document.body })
    await flushPromises()
    await new Promise((r) => setTimeout(r, 20))
    await flushPromises()
    expect(w.emitted('logout')).toBeTruthy()
  })
})

describe('CashierView: kasbon', () => {
  type Wrapper = Awaited<ReturnType<typeof open>>

  const click = async (w: Wrapper, label: string) => {
    await w.findAll('button').find((b) => b.text() === label)!.trigger('click')
    await settle()
  }
  const toPayment = async (w: Wrapper) => {
    await w.findAll('.product')[0].trigger('click') // Mie Rp 3.500
    await settle()
    await click(w, 'Bayar')
  }
  const choose = async (w: Wrapper, name: string) => {
    await click(w, 'Kasbon')
    await w.find('input[aria-label="Cari pelanggan"]').setValue(name.slice(0, 4))
    await settle()
    await w.findAll('.people .chip').find((c) => c.text() === name)!.trigger('click')
    await settle()
  }
  const offline = () => vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false)

  it('tombol Kasbon hanya ada bila ada pelanggan aktif di perangkat', async () => {
    CUSTOMERS = []
    const none = await open()
    await toPayment(none)
    expect(none.findAll('button').some((b) => b.text() === 'Kasbon')).toBe(false)

    CUSTOMERS = [apiCustomer(1, 'Bu Sari')]
    const some = await open()
    await toPayment(some)
    expect(some.findAll('button').some((b) => b.text() === 'Kasbon')).toBe(true)
  })

  it('pelanggan tidak aktif tidak bisa dipilih', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari'), apiCustomer(2, 'Pak Tutup', { is_active: false })]
    const w = await open()
    await toPayment(w)
    await click(w, 'Kasbon')
    await w.find('input[aria-label="Cari pelanggan"]').setValue('')
    await settle()

    const names = w.findAll('.people .chip').map((c) => c.text())
    expect(names).toEqual(['Bu Sari'])
  })

  it('kasbon dalam batas: tersimpan dengan pelanggan, tanpa token, dan struk memuat nama pelanggan', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari')] // utang 20.000, batas 100.000
    const w = await open('offline')
    await toPayment(w)
    await choose(w, 'Bu Sari')
    expect(w.find('.kasbon').text()).toContain('sisa batas Rp 80.000')
    await click(w, 'Pakai kasbon')
    await click(w, 'Simpan penjualan')

    const sale = (await db.sales.toArray())[0]
    expect(sale.payments).toEqual([{ method: 'kasbon', amount: 3500 }])
    expect(sale.customerId).toBe(1)
    expect(sale.customerName).toBe('Bu Sari')
    expect(sale.creditApprovalToken).toBeNull()
    expect(approvalCalls).toHaveLength(0)
    expect(document.body.textContent).toContain('Bu Sari')
    expect(document.body.textContent).toContain('Kasbon')
  })

  it('melebihi batas: pesan jelas, tombol nonaktif sampai ada persetujuan PIN online; token ikut dengan penjualan', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { credit_limit: 21000 })] // sisa batas 1.000 < 3.500
    const w = await open('offline')
    await toPayment(w)
    await choose(w, 'Bu Sari')

    expect(w.find('.problems').text()).toContain('Melebihi batas kasbon')
    const use = () => w.findAll('button').find((b) => b.text() === 'Pakai kasbon')!
    expect(use().attributes('disabled')).toBeDefined()

    await w.find('input[aria-label="Nama pengguna penyetuju"]').setValue('manajer')
    await w.find('input[aria-label="PIN penyetuju"]').setValue('654321')
    await click(w, 'Minta persetujuan')

    expect(approvalCalls[0]).toEqual({ username: 'manajer', pin: '654321', purpose: 'credit', customer_id: 1, amount: 3500 })
    expect(w.find('.kasbon').text()).toContain('Disetujui oleh Bu Tini')
    expect((w.find('input[aria-label="PIN penyetuju"]').exists())).toBe(false) // PIN tidak dibiarkan di layar
    expect(use().attributes('disabled')).toBeUndefined()
    await click(w, 'Pakai kasbon')
    await click(w, 'Simpan penjualan')

    const sale = (await db.sales.toArray())[0]
    expect(sale.creditApprovalToken).toBe('tok-abc')
    expect(sale.customerId).toBe(1)
  })

  it('persetujuan terikat ke jumlah: mengubah jumlah kasbon membatalkannya dan harus diminta ulang', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { credit_limit: 0 })]
    const w = await open('offline')
    await toPayment(w)
    await choose(w, 'Bu Sari')
    await w.find('input[aria-label="Nama pengguna penyetuju"]').setValue('manajer')
    await w.find('input[aria-label="PIN penyetuju"]').setValue('654321')
    await click(w, 'Minta persetujuan')
    expect(w.find('.kasbon').text()).toContain('Disetujui oleh')

    await w.find('input[aria-label="Jumlah kasbon"]').setValue('2000')
    await settle()

    expect(w.find('.kasbon').text()).not.toContain('Disetujui oleh')
    expect(w.findAll('button').find((b) => b.text() === 'Pakai kasbon')!.attributes('disabled')).toBeDefined()
    expect(w.find('input[aria-label="PIN penyetuju"]').exists()).toBe(true)
  })

  it('PIN salah: persetujuan gagal dan kasbon tetap tidak bisa dipakai', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { credit_limit: 0 })]
    const w = await open('offline')
    approvalMode = 'deny'
    await toPayment(w)
    await choose(w, 'Bu Sari')
    expect(w.find('.problems').text()).toContain('belum diberi batas')
    await w.find('input[aria-label="Nama pengguna penyetuju"]').setValue('manajer')
    await w.find('input[aria-label="PIN penyetuju"]').setValue('000000')
    await click(w, 'Minta persetujuan')

    expect(w.find('.kasbon').text()).toContain('Persetujuan gagal')
    expect(w.findAll('button').find((b) => b.text() === 'Pakai kasbon')!.attributes('disabled')).toBeDefined()
  })

  it('tanpa sinyal: kasbon di atas batas tidak bisa disetujui dan perangkat menyarankan sisa batas', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { credit_limit: 21000 })]
    const w = await open('offline')
    offline()
    try {
      const gone = await open('offline')
      await toPayment(gone)
      await choose(gone, 'Bu Sari')

      expect(gone.find('.kasbon').text()).toContain('persetujuan butuh internet')
      expect(gone.find('input[aria-label="PIN penyetuju"]').exists()).toBe(false)
      expect(gone.findAll('button').find((b) => b.text() === 'Pakai kasbon')!.attributes('disabled')).toBeDefined()
      expect(approvalCalls).toHaveLength(0)
      w.unmount()
    } finally {
      vi.restoreAllMocks()
    }
  })

  it('pelanggan menunggak diblokir menurut jatuh tempo terdekat, walau di bawah batas', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { oldest_due: '2020-01-01', overdue: 15000 })]
    const w = await open('offline')
    await toPayment(w)
    await choose(w, 'Bu Sari')

    expect(w.find('.problems').text()).toContain('menunggak')
    expect(w.find('.problems').text()).not.toContain('Melebihi batas')
    expect(w.findAll('button').find((b) => b.text() === 'Pakai kasbon')!.attributes('disabled')).toBeDefined()
  })

  it('jatuh tempo di masa depan atau hari ini bukan tunggakan', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { oldest_due: '2999-01-01' })]
    const w = await open('offline')
    await toPayment(w)
    await choose(w, 'Bu Sari')

    expect(w.find('.problems').exists()).toBe(false)
  })

  it('kasbon yang belum terkirim dari penjualan sebelumnya ikut dihitung terhadap batas', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { balance: 0, credit_limit: 5000 })]
    const w = await open('offline')
    await toPayment(w)
    await choose(w, 'Bu Sari')
    await click(w, 'Pakai kasbon') // 3.500 <= 5.000
    await click(w, 'Simpan penjualan')
    expect((await db.sales.toArray())[0].customerId).toBe(1)
    await click(w, 'Selesai') // tutup struk

    await toPayment(w)
    await choose(w, 'Bu Sari')
    expect(w.find('.kasbon').text()).toContain('Utang Rp 3.500') // belum terkirim tetapi sudah dihitung
    expect(w.find('.problems').text()).toContain('Melebihi batas kasbon') // 3.500 + 3.500 > 5.000
  })

  it('kasbon dihapus dari pembayaran: pelanggan dan persetujuan dilepas dan penjualan tunai tidak membawa pelanggan', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari')]
    const w = await open('offline')
    await toPayment(w)
    await choose(w, 'Bu Sari')
    await click(w, 'Pakai kasbon')
    await w.find('button[aria-label="Hapus pembayaran 1"]').trigger('click')
    await settle()
    await w.findAll('.quick .chip')[0].trigger('click') // uang pas tunai
    await settle()
    await click(w, 'Simpan penjualan')

    const sale = (await db.sales.toArray())[0]
    expect(sale.payments[0].method).toBe('cash')
    expect(sale.customerId).toBeNull()
    expect(sale.creditApprovalToken).toBeNull()
  })
})

describe('CashierView: bayar utang', () => {
  type Wrapper = Awaited<ReturnType<typeof open>>
  const click = async (w: Wrapper, label: string) => {
    await w.findAll('button').find((b) => b.text() === label)!.trigger('click')
    await settle()
  }
  const openDebt = async (w: Wrapper, name = 'Bu Sari') => {
    await click(w, 'Bayar utang')
    await w.find('input[aria-label="Cari pelanggan"]').setValue(name.slice(0, 4))
    await settle()
    await w.findAll('.people .chip').find((c) => c.text() === name)!.trigger('click')
    await vi.waitFor(() => expect(w.find('[aria-label="Rincian utang"]').exists()).toBe(true))
  }

  it('tombol Bayar utang hanya ada bila ada pelanggan di perangkat', async () => {
    CUSTOMERS = []
    expect((await open()).findAll('button').some((b) => b.text() === 'Bayar utang')).toBe(false)
    CUSTOMERS = [apiCustomer(1, 'Bu Sari')]
    expect((await open()).findAll('button').some((b) => b.text() === 'Bayar utang')).toBe(true)
  })

  it('memuat rincian utang, mengisi jumlah dengan seluruh utang, dan mencatat pembayaran tunai (antrean dikirim lebih dulu)', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { balance: 50000 })]
    const w = await open('ack')
    await openDebt(w)

    expect(w.find('[aria-label="Rincian utang"]').text()).toContain('Rp 50.000')
    expect(w.find('[aria-label="Utang terbuka"]').text()).toContain('2026-12-16')
    expect((w.find('input[aria-label="Jumlah dibayar"]').element as HTMLInputElement).value).toBe('50000')

    await w.find('input[aria-label="Jumlah dibayar"]').setValue('20000')
    // ada operasi yang belum terkirim (mis. buka shift): harus dikirim SEBELUM pembayaran, karena tunai masuk laci shift di server
    await db.outbox.put({ id: 'sh-1', type: 'shift_open', status: 'queued', attempts: 0, lastError: null, createdAt: '2026-12-09T00:00:00.000Z',
      payload: { id: 'sh-1', userId: 1, deviceCode: 'K1', openedAt: '2026-12-09T00:00:00.000Z', openingFloat: 100000, closedAt: null, countedCash: null, status: 'open' } })
    const before = callLog.length
    await click(w, 'Catat pembayaran')

    expect(payCalls).toHaveLength(1)
    expect(payCalls[0].body).toMatchObject({ amount: 20000, method: 'cash', keep_credit: false })
    expect(typeof payCalls[0].body.client_id).toBe('string')
    const after = callLog.slice(before)
    expect(after).toContain('/api/sync')
    expect(after.indexOf('/api/sync')).toBeLessThan(after.indexOf(payCalls[0].url.split('?')[0]))
    expect(w.find('.toast').text()).toContain('Rp 20.000 dari Bu Sari tercatat')
    expect(w.find('[aria-label="Bayar utang"]').exists()).toBe(false)
  })

  it('melebihi utang: ditolak di layar sampai kelebihan sengaja disimpan sebagai kredit toko', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { balance: 30000 })]
    const w = await open('ack')
    await openDebt(w)
    await w.find('input[aria-label="Jumlah dibayar"]').setValue('50000')
    await settle()

    await click(w, 'Catat pembayaran')
    expect(payCalls).toHaveLength(0)
    expect(w.find('[role="alert"]').text()).toContain('melebihi utang')

    await w.find('[role=checkbox][aria-label="Simpan kelebihan sebagai kredit toko"]').trigger('click')
    await click(w, 'Catat pembayaran')

    expect(payCalls[0].body).toMatchObject({ amount: 50000, keep_credit: true })
    expect(w.find('.toast').text()).toContain('Rp 20.000 jadi kredit toko')
  })

  it('pesan server ditampilkan apa adanya (mis. belum ada shift) dan pembayaran tidak dianggap tercatat', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { balance: 30000 })]
    const w = await open('ack')
    payMode = 'no-shift'
    await openDebt(w)

    await click(w, 'Catat pembayaran')

    expect(w.find('[role="alert"]').text()).toContain('Buka shift dulu')
    expect(w.find('[aria-label="Bayar utang"]').exists()).toBe(true)
    expect(w.find('.toast').exists()).toBe(false)
  })

  it('percobaan ulang setelah jaringan putus memakai client_id yang sama; mengubah jumlah memakai yang baru', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { balance: 30000 })]
    const w = await open('ack')
    payMode = 'offline'
    await openDebt(w)
    await click(w, 'Catat pembayaran')
    expect(w.find('[role="alert"]').text()).toContain('Tidak ada sinyal')
    await click(w, 'Catat pembayaran')

    expect(payCalls).toHaveLength(2)
    expect(payCalls[1].body.client_id).toBe(payCalls[0].body.client_id)

    await w.find('input[aria-label="Jumlah dibayar"]').setValue('10000')
    await settle()
    await click(w, 'Catat pembayaran')
    expect(payCalls[2].body.client_id).not.toBe(payCalls[0].body.client_id)
  })

  it('tanpa sinyal: tombol nonaktif dan alasannya jelas', async () => {
    CUSTOMERS = [apiCustomer(1, 'Bu Sari', { balance: 30000 })]
    const w = await open('ack')
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false)
    try {
      const gone = await open('ack')
      await click(gone, 'Bayar utang')
      expect(gone.find('[aria-label="Bayar utang"]').text()).toContain('Butuh sinyal')
      expect(gone.findAll('button').find((b) => b.text() === 'Catat pembayaran')!.attributes('disabled')).toBeDefined()
      w.unmount()
    } finally {
      vi.restoreAllMocks()
    }
  })
})

describe('CashierView: piutang', () => {
  type Wrapper = Awaited<ReturnType<typeof open>>
  const click = async (w: Wrapper, label: string) => {
    await w.findAll('button').find((b) => b.text() === label)!.trigger('click')
    await settle()
  }
  const openReport = async (w: Wrapper) => {
    await click(w, 'Piutang')
    await vi.waitFor(() => expect(w.find('[aria-label="Umur piutang"]').exists()).toBe(true))
  }

  it('hanya Owner dan Manager melihat tombol Piutang; kasir tidak', async () => {
    RECEIVABLES = [row(1, 'Bu Sari')]
    expect((await open()).findAll('button').some((b) => b.text() === 'Piutang')).toBe(false)
    roleForTest = 'owner'
    expect((await open()).findAll('button').some((b) => b.text() === 'Piutang')).toBe(true)
    roleForTest = 'manager'
    expect((await open()).findAll('button').some((b) => b.text() === 'Piutang')).toBe(true)
  })

  it('menampilkan umur piutang per bucket, total, kredit toko, dan pelanggan yang menunggak', async () => {
    roleForTest = 'owner'
    RECEIVABLES = [row(1, 'Bu Sari'), row(2, 'Pak Budi', { overdue: 0, days_overdue: 0, message: null, whatsapp_url: null, balance: 5000 })]
    const w = await open()
    await openReport(w)

    const buckets = w.find('[aria-label="Umur piutang"]').text()
    expect(buckets).toContain('Lancar')
    expect(buckets).toContain('Telat 8-30 hari')
    expect(buckets).toContain('Telat lebih dari 30 hari')
    expect(buckets).toContain('Rp 35.000')
    expect(w.find('[aria-label="Piutang"]').text()).toContain('Kredit toko')
    const people = w.find('[aria-label="Pelanggan berutang"]').text()
    expect(people).toContain('Menunggak Rp 25.000 · telat 12 hari')
    expect(people).toContain('Belum jatuh tempo')
  })

  it('tombol WhatsApp memakai tautan wa.me dari server; tandai terkirim memanggil server dan menampilkan tanggalnya', async () => {
    roleForTest = 'owner'
    RECEIVABLES = [row(1, 'Bu Sari')]
    const w = await open()
    await openReport(w)

    const link = w.find('a[href^="https://wa.me/"]')
    expect(link.exists()).toBe(true)
    expect(link.attributes('target')).toBe('_blank')
    expect(link.attributes('rel')).toContain('noopener')

    await click(w, 'Tandai terkirim')
    expect(remindCalls).toHaveLength(1)
    expect(w.find('[role="status"]').text()).toContain('ditandai terkirim')
    expect(w.find('[aria-label="Pelanggan berutang"]').text()).toContain('diingatkan')
  })

  it('tautan yang bukan wa.me tidak pernah dijadikan link; pelanggan tanpa telepon ditandai dan pesannya bisa disalin', async () => {
    roleForTest = 'owner'
    RECEIVABLES = [
      row(1, 'Aneh', { whatsapp_url: 'https://evil.example/628123456789' }),
      row(2, 'Tanpa Telepon', { phone: null, phone_missing: true, whatsapp_url: null }),
    ]
    const w = await open()
    await openReport(w)

    expect(w.findAll('a').some((a) => (a.attributes('href') ?? '').includes('evil.example'))).toBe(false)
    expect(w.findAll('a[href^="https://wa.me/"]')).toHaveLength(0)
    expect(w.text()).toContain('Belum ada nomor telepon')
    expect(w.text()).toContain('1 pelanggan menunggak tetapi belum punya nomor telepon')
    expect(w.findAll('button').filter((b) => b.text() === 'Salin pesan')).toHaveLength(2)
  })

  it('tanpa sinyal: laporan tidak dimuat dan alasannya jelas', async () => {
    roleForTest = 'owner'
    const w = await open()
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false)
    try {
      const gone = await open()
      await click(gone, 'Piutang')
      expect(gone.find('[aria-label="Piutang"]').text()).toContain('Butuh sinyal')
      expect(gone.find('[aria-label="Umur piutang"]').exists()).toBe(false)
      w.unmount()
    } finally {
      vi.restoreAllMocks()
    }
  })
})

describe('CashierView: pesanan masuk', () => {
  type Wrapper = Awaited<ReturnType<typeof open>>
  const click = async (w: Wrapper, label: string) => {
    await w.findAll('button').find((b) => b.text() === label)!.trigger('click')
    await settle()
  }

  it('hanya Owner dan Manager melihat tombol Pesanan', async () => {
    expect((await open()).findAll('button').some((b) => b.text() === 'Pesanan')).toBe(false)
    roleForTest = 'owner'
    expect((await open()).findAll('button').some((b) => b.text() === 'Pesanan')).toBe(true)
    roleForTest = 'manager'
    expect((await open()).findAll('button').some((b) => b.text() === 'Pesanan')).toBe(true)
  })

  it('menampilkan daftar pesanan dengan jumlah yang baru, lalu rincian, catatan, dan tautan WhatsApp ke pelanggan', async () => {
    roleForTest = 'owner'
    const w = await open()
    await click(w, 'Pesanan')
    await vi.waitFor(() => expect(w.find('[aria-label="Daftar pesanan"]').exists()).toBe(true))

    expect(w.find('[aria-label="Pesanan masuk"]').text()).toContain('1 pesanan baru')
    const rows = w.findAll('[aria-label="Daftar pesanan"] .row')
    expect(rows[0].text()).toContain('PSN-261209-K7QD')
    expect(rows[0].text()).toContain('Bu Sari')
    expect(rows[0].text()).toContain('Baru')
    expect(rows[1].text()).toContain('Selesai')

    await rows[0].trigger('click')
    await vi.waitFor(() => expect(w.find('[aria-label="Isi pesanan"]').exists()).toBe(true))
    expect(w.find('[aria-label="Isi pesanan"]').text()).toContain('2 x Mie Goreng')
    expect(w.find('[aria-label="Pesanan masuk"]').text()).toContain('tolong sore ya')
    expect(w.find('[aria-label="Pesanan masuk"]').text()).toContain('6281234567890')
    const link = w.find('a[href^="https://wa.me/6281234567890"]')
    expect(link.exists()).toBe(true)
    expect(link.attributes('rel')).toContain('noopener')
  })

  it('tautan pelanggan yang bukan wa.me tidak pernah dijadikan link', async () => {
    roleForTest = 'owner'
    orderWa = 'javascript:alert(1)'
    const w = await open()
    await click(w, 'Pesanan')
    await vi.waitFor(() => expect(w.find('[aria-label="Daftar pesanan"]').exists()).toBe(true))
    await w.findAll('[aria-label="Daftar pesanan"] .row')[0].trigger('click')
    await vi.waitFor(() => expect(w.find('[aria-label="Isi pesanan"]').exists()).toBe(true))

    expect(w.findAll('a').some((a) => (a.attributes('href') ?? '').startsWith('javascript'))).toBe(false)
    expect(w.find('[aria-label="Pesanan masuk"] a').exists()).toBe(false)
  })

  it('teks pesanan dari pelanggan (nama, catatan) ditampilkan sebagai teks, bukan HTML', async () => {
    roleForTest = 'owner'
    INBOX[0].customer_name = '<img src=x onerror=alert(1)>'
    try {
      const w = await open()
      await click(w, 'Pesanan')
      await vi.waitFor(() => expect(w.find('[aria-label="Daftar pesanan"]').exists()).toBe(true))
      expect(w.find('[aria-label="Daftar pesanan"]').text()).toContain('<img src=x onerror=alert(1)>')
      expect(w.find('[aria-label="Daftar pesanan"] img').exists()).toBe(false)
    } finally {
      INBOX[0].customer_name = 'Bu Sari'
    }
  })

  it('tanpa sinyal: tidak dimuat dan alasannya jelas', async () => {
    roleForTest = 'owner'
    const w = await open()
    vi.spyOn(navigator, 'onLine', 'get').mockReturnValue(false)
    try {
      const gone = await open()
      await click(gone, 'Pesanan')
      expect(gone.find('[aria-label="Pesanan masuk"]').text()).toContain('Butuh sinyal')
      w.unmount()
    } finally {
      vi.restoreAllMocks()
    }
  })
})

describe('CashierView: status pesanan', () => {
  type Wrapper = Awaited<ReturnType<typeof open>>
  const click = async (w: Wrapper, label: string) => {
    await w.findAll('button').find((b) => b.text() === label)!.trigger('click')
    await settle()
  }
  const buttons = (w: Wrapper) => w.findAll('[aria-label="Pesanan masuk"] .actions button, [aria-label="Pesanan masuk"] .cancel button').map((b) => b.text())
  const openFirst = async () => {
    roleForTest = 'owner'
    const w = await open()
    await click(w, 'Pesanan')
    await vi.waitFor(() => expect(w.find('[aria-label="Daftar pesanan"]').exists()).toBe(true))
    await w.findAll('[aria-label="Daftar pesanan"] .row')[0].trigger('click')
    await vi.waitFor(() => expect(w.find('[aria-label="Isi pesanan"]').exists()).toBe(true))
    return w
  }

  it('pesanan baru: Konfirmasi lalu Tandai siap; tiap langkah memperbarui status dan memberi tahu stok ditahan', async () => {
    const w = await openFirst()
    expect(buttons(w)).toEqual(['Konfirmasi', 'Batalkan'])

    await click(w, 'Konfirmasi')
    await vi.waitFor(() => expect(w.find('[aria-label="Pesanan masuk"]').text()).toContain('Dikonfirmasi'))
    expect(orderCalls[0]).toEqual({ action: 'confirm', body: {} })
    expect(w.find('[aria-label="Pesanan masuk"]').text()).toContain('Stok ditahan sampai')
    expect(buttons(w)).toEqual(['Jadikan penjualan', 'Tandai siap', 'Batalkan'])

    await click(w, 'Tandai siap')
    await vi.waitFor(() => expect(w.find('[aria-label="Pesanan masuk"]').text()).toContain('Siap'))
    expect(orderCalls[1].action).toBe('ready')
    expect(buttons(w)).toEqual(['Jadikan penjualan', 'Batalkan'])
  })

  it('Jadikan penjualan: satu ketukan memindahkan pesanan ke keranjang kasir', async () => {
    const w = await openFirst()
    await click(w, 'Konfirmasi')
    await vi.waitFor(() => expect(buttons(w)).toContain('Jadikan penjualan'))

    await click(w, 'Jadikan penjualan')

    await vi.waitFor(() => expect(w.find('[aria-label="Pesanan masuk"]').exists()).toBe(false))
    expect(w.text()).toContain('masuk keranjang')
    expect(w.text()).toContain('Rp 7.000')
  })

  it('konfirmasi yang ditolak server (stok tidak cukup) menampilkan pesannya dan status tidak berubah', async () => {
    orderMode = 'short'
    const w = await openFirst()

    await click(w, 'Konfirmasi')

    expect(w.find('[role="alert"]').text()).toContain('Stok tidak cukup')
    expect(w.find('[role="alert"]').text()).toContain('hanya 1')
    expect(buttons(w)).toEqual(['Konfirmasi', 'Batalkan'])
    expect(INBOX[0].status).toBe('new')
  })

  it('membatalkan wajib beralasan; alasan dikirim, status menjadi Dibatalkan, dan tidak ada aksi lagi', async () => {
    const w = await openFirst()
    await click(w, 'Batalkan')

    await w.find('form.cancel').trigger('submit')
    await settle()
    expect(w.find('[role="alert"]').text()).toContain('alasan')
    expect(orderCalls).toHaveLength(0)

    await w.find('input[aria-label="Alasan pembatalan"]').setValue('stok ternyata rusak')
    await w.find('form.cancel').trigger('submit')
    await vi.waitFor(() => expect(w.find('[aria-label="Pesanan masuk"]').text()).toContain('Dibatalkan'))

    expect(orderCalls[0]).toEqual({ action: 'cancel', body: { reason: 'stok ternyata rusak' } })
    expect(w.find('[aria-label="Pesanan masuk"]').text()).toContain('Alasan batal: stok ternyata rusak')
    expect(buttons(w)).toEqual([])
  })

  it('kekurangan stok setelah dikonfirmasi diperingatkan dan baris yang kurang ditandai', async () => {
    orderShortfall = true
    INBOX[0].status = 'confirmed'
    const w = await openFirst()

    expect(w.find('[role="alert"]').text()).toContain('Stok kini kurang')
    expect(w.find('[aria-label="Isi pesanan"]').text()).toContain('kurang 1')
  })

  it.each(['done', 'cancelled', 'expired'])('pesanan berstatus %s tidak punya aksi', async (status) => {
    INBOX[0].status = status
    const w = await openFirst()
    expect(buttons(w)).toEqual([])
  })

  it('tanpa sinyal saat mengubah status: pesan jelas dan status tidak berubah', async () => {
    const w = await openFirst()
    vi.stubGlobal('fetch', vi.fn(async () => { throw new TypeError('offline') }))

    await click(w, 'Konfirmasi')

    expect(w.find('[role="alert"]').text()).toContain('Tidak ada sinyal')
    expect(buttons(w)).toEqual(['Konfirmasi', 'Batalkan'])
  })
})
