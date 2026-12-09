import { flushPromises, mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import CatalogueView from './CatalogueView.vue'

const item = (n: number, over: Record<string, unknown> = {}) => ({
  public_id: `pub${String(n).padStart(9, '0')}`, name: `Barang ${n}`, category: 'Makanan', price: 3500, unit: 'pcs', packs: [],
  available: true, description: null, photo_url: null, ...over,
})

const page = (items: ReturnType<typeof item>[], over: Record<string, unknown> = {}) => ({
  shop: { name: 'Toko Bu Tini', logo_url: null, primary_color: '#1f2937', whatsapp_number: '628123456789' },
  categories: [{ id: 1, name: 'Makanan' }, { id: 2, name: 'Minuman' }],
  items, page: 1, per_page: 24, total: items.length, last_page: 1, ...over,
})

let calls: string[] = []
let handler: (url: string) => Response | Promise<Response>

beforeEach(() => {
  localStorage.clear()
  calls = []
  document.body.innerHTML = ''
  vi.useFakeTimers()
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    calls.push(url)
    return handler(url)
  }))
})
afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
})

const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status })

async function mountView() {
  const w = mount(CatalogueView, { attachTo: document.body })
  await flushPromises()
  return w
}

describe('CatalogueView', () => {
  it('menampilkan nama toko, kategori, produk dengan harga, kemasan, dan status tersedia/habis', async () => {
    handler = () => json(page([
      item(1, { packs: [{ unit: 'karton', factor: 40, price: 130000 }], description: 'Mie instan' }),
      item(2, { available: false }),
    ]))
    const w = await mountView()

    expect(w.find('h1').text()).toBe('Toko Bu Tini')
    expect(w.find('[aria-label="Kategori"]').text()).toContain('Minuman')
    const cards = w.findAll('.card')
    expect(cards[0].text()).toContain('Barang 1')
    expect(cards[0].text()).toContain('Rp 3.500')
    expect(cards[0].text()).toContain('karton isi 40 · Rp 130.000')
    expect(cards[0].text()).toContain('Mie instan')
    expect(cards[0].find('.status').text()).toBe('Tersedia')
    expect(cards[1].find('.status').text()).toBe('Habis')
    expect(cards[1].classes()).toContain('gone')
  })

  it('tidak menampilkan angka stok, biaya, atau id internal walau server (salah) mengirimnya', async () => {
    handler = () => json(page([item(1, { stock_qty: 4242, cost: 7777, id: 99, code: 'RAHASIA-KODE' })]))
    const w = await mountView()

    const text = w.text() + w.html()
    for (const secret of ['4242', '7777', 'RAHASIA-KODE', 'stock']) expect(text).not.toContain(secret)
  })

  it('pencarian menunggu pengetikan berhenti (300 ms) lalu mengulang dari halaman pertama', async () => {
    handler = (url) => json(page(url.includes('q=teh') ? [item(5, { name: 'Teh Botol' })] : [item(1)]))
    const w = await mountView()
    expect(calls).toHaveLength(1)

    await w.find('input[type="search"]').setValue('te')
    await w.find('input[type="search"]').setValue('teh')
    await vi.advanceTimersByTimeAsync(299)
    expect(calls).toHaveLength(1)
    await vi.advanceTimersByTimeAsync(2)
    await flushPromises()

    expect(calls).toHaveLength(2)
    expect(calls[1]).toBe('/api/public/catalogue?q=teh')
    expect(w.findAll('.card').map((c) => c.find('strong').text())).toEqual(['Teh Botol'])
  })

  it('memilih kategori memuat ulang dengan kategori itu; Semua melepasnya', async () => {
    handler = (url) => json(page(url.includes('category=2') ? [item(7, { name: 'Es Teh' })] : [item(1), item(2)]))
    const w = await mountView()

    await w.findAll('[role="tab"]').find((t) => t.text() === 'Minuman')!.trigger('click')
    await flushPromises()
    expect(calls[1]).toBe('/api/public/catalogue?category=2')
    expect(w.findAll('.card')).toHaveLength(1)
    expect(w.findAll('[role="tab"]').find((t) => t.text() === 'Minuman')!.attributes('aria-selected')).toBe('true')

    await w.findAll('[role="tab"]').find((t) => t.text() === 'Semua')!.trigger('click')
    await flushPromises()
    expect(calls[2]).toBe('/api/public/catalogue')
    expect(w.findAll('.card')).toHaveLength(2)
  })

  it('Muat lebih banyak menambahkan halaman berikutnya dan hilang di halaman terakhir', async () => {
    handler = (url) => (url.includes('page=2')
      ? json(page([item(3)], { page: 2, last_page: 2, total: 3 }))
      : json(page([item(1), item(2)], { page: 1, last_page: 2, total: 3 })))
    const w = await mountView()
    const more = () => w.findAll('button').find((b) => b.text() === 'Muat lebih banyak')

    expect(more()).toBeDefined()
    await more()!.trigger('click')
    await flushPromises()

    expect(calls[1]).toBe('/api/public/catalogue?page=2')
    expect(w.findAll('.card')).toHaveLength(3)
    expect(more()).toBeUndefined()
  })

  it('mengganti kategori atau pencarian setelah memuat halaman 2 kembali ke halaman pertama', async () => {
    handler = (url) => json(page([item(1)], { page: url.includes('page=2') ? 2 : 1, last_page: 3, total: 5 }))
    const w = await mountView()
    await w.findAll('button').find((b) => b.text() === 'Muat lebih banyak')!.trigger('click')
    await flushPromises()
    expect(calls[1]).toBe('/api/public/catalogue?page=2')

    await w.findAll('[role="tab"]').find((t) => t.text() === 'Minuman')!.trigger('click')
    await flushPromises()

    expect(calls[2]).toBe('/api/public/catalogue?category=2')
    expect(w.findAll('.card')).toHaveLength(1)
  })

  it('jawaban terlambat dari permintaan lama tidak menimpa hasil pencarian terbaru', async () => {
    let releaseOld: (r: Response) => void = () => undefined
    handler = (url) => {
      if (url.includes('q=baru')) return json(page([item(9, { name: 'Hasil Baru' })]))
      if (calls.length === 1) return new Promise<Response>((r) => (releaseOld = r)) // permintaan awal yang lambat
      return json(page([]))
    }
    const w = mount(CatalogueView, { attachTo: document.body })
    await flushPromises()
    await w.find('input[type="search"]').setValue('baru')
    await vi.advanceTimersByTimeAsync(301)
    await flushPromises()
    expect(w.findAll('.card').map((c) => c.find('strong').text())).toEqual(['Hasil Baru'])

    releaseOld(json(page([item(1, { name: 'Hasil Lama' })])))
    await flushPromises()

    expect(w.findAll('.card').map((c) => c.find('strong').text())).toEqual(['Hasil Baru'])
  })

  it.each([
    [404, 'Katalog sedang tidak tersedia.'],
    [429, 'Terlalu sering memuat'],
    [500, 'tidak bisa dimuat'],
  ])('galat %i ditampilkan dengan pesan yang jelas dan tanpa produk', async (status, text) => {
    handler = () => json({}, status)
    const w = await mountView()

    expect(w.find('[role="alert"]').text()).toContain(text)
    expect(w.findAll('.card')).toHaveLength(0)
  })

  it('tanpa koneksi: pesan jelas', async () => {
    handler = () => { throw new TypeError('offline') }
    const w = await mountView()
    expect(w.find('[role="alert"]').text()).toContain('Tidak ada koneksi')
  })

  it('hasil kosong diberi pesan', async () => {
    handler = () => json(page([]))
    const w = await mountView()
    expect(w.text()).toContain('Tidak ada produk yang cocok')
  })

  it('foto dan logo hanya dari https; warna aksen hanya #rrggbb', async () => {
    handler = () => json({
      ...page([item(1, { photo_url: 'https://example.com/a.jpg' }), item(2, { photo_url: 'javascript:alert(1)' }), item(3, { photo_url: 'http://example.com/b.jpg' })]),
      shop: { name: 'Toko', logo_url: 'http://evil.example/logo.png', primary_color: '#fff; background:url(x)', whatsapp_number: null },
    })
    const w = await mountView()

    const srcs = w.findAll('img').map((i) => i.attributes('src'))
    expect(srcs).toEqual(['https://example.com/a.jpg'])
    expect(w.findAll('img').every((i) => i.attributes('referrerpolicy') === 'no-referrer')).toBe(true)
    expect(w.find('.catalogue').attributes('style') ?? '').not.toContain('url(')
  })

  it('teks dari server ditampilkan sebagai teks, bukan HTML', async () => {
    handler = () => json(page([item(1, { name: '<img src=x onerror=alert(1)>', description: '<script>alert(1)</script>' })]))
    const w = await mountView()

    expect(w.find('.card strong').text()).toBe('<img src=x onerror=alert(1)>')
    expect(w.find('.card script').exists()).toBe(false)
    expect(w.findAll('.card img')).toHaveLength(0)
  })
})

describe('CatalogueView: keranjang dan pesanan', () => {
  const open = (items: ReturnType<typeof item>[], extra: Record<string, unknown> = {}) => ({
    ...page(items, extra), shop: { name: 'Toko Bu Tini', logo_url: null, primary_color: '#1f2937', whatsapp_number: '628111222333', orders_open: true },
  })
  const fill = async (w: Awaited<ReturnType<typeof mountView>>, name = 'Bu Sari', phone = '081234567890') => {
    await w.find('input[aria-label="Nama"]').setValue(name)
    await w.find('input[aria-label="Nomor WhatsApp"]').setValue(phone)
    await w.find('input[type="checkbox"]').setValue(true)
  }
  let orderCalls: Record<string, unknown>[] = []
  let orderHandler: () => Response | Promise<Response>
  beforeEach(() => {
    orderCalls = []
    orderHandler = () => json({ code: 'PSN-261209-K7QD', total: 7000, lines: [{ name: 'Barang 1', unit: 'pcs', qty: 2, unit_price: 3500, line_total: 7000 }], whatsapp_url: 'https://wa.me/628111222333?text=Halo', duplicate: false }, 201)
    vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
      if (url === '/api/public/orders') {
        orderCalls.push(JSON.parse(init!.body as string))
        return orderHandler()
      }
      calls.push(url)
      return handler(url)
    }))
  })

  it('tombol tambah dan keranjang hanya ada bila pemesanan dibuka toko', async () => {
    handler = () => json(page([item(1)]))
    const closed = await mountView()
    expect(closed.find('button[aria-label^="Tambah"]').exists()).toBe(false)
    expect(closed.find('.cart-bar').exists()).toBe(false)

    handler = () => json(open([item(1), item(2, { available: false })]))
    const opened = await mountView()
    expect(opened.findAll('button[aria-label^="Tambah"]')).toHaveLength(1) // barang habis tidak bisa dipesan
    expect(opened.find('.cart-bar').exists()).toBe(true)
  })

  it('menambah barang memperbarui keranjang, perkiraan total, dan tersimpan di perangkat', async () => {
    handler = () => json(open([item(1)]))
    const w = await mountView()

    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await flushPromises()

    expect(w.find('.cart-bar').text()).toContain('Keranjang · 2 · Rp 7.000')
    expect(JSON.parse(localStorage.getItem('tokoin.catalogue.cart.v1')!)).toEqual([{ publicId: 'pub000000001', name: 'Barang 1', unit: 'pcs', unitPrice: 3500, qty: 2 }])
  })

  it('kemasan dipilih lewat satuan: harga dan satuan kemasan yang masuk keranjang', async () => {
    handler = () => json(open([item(1, { packs: [{ unit: 'karton', factor: 40, price: 130000 }] })]))
    const w = await mountView()

    await w.find('select[aria-label="Satuan Barang 1"]').setValue('karton')
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await flushPromises()

    expect(w.find('.cart-bar').text()).toContain('Rp 130.000')
    expect(JSON.parse(localStorage.getItem('tokoin.catalogue.cart.v1')!)[0]).toMatchObject({ unit: 'karton', unitPrice: 130000 })
  })

  it('keranjang yang tersimpan dipulihkan saat halaman dibuka lagi', async () => {
    localStorage.setItem('tokoin.catalogue.cart.v1', JSON.stringify([{ publicId: 'pub000000001', name: 'Barang 1', unit: 'pcs', unitPrice: 3500, qty: 3 }]))
    handler = () => json(open([item(1)]))
    const w = await mountView()
    expect(w.find('.cart-bar').text()).toContain('Keranjang · 3 · Rp 10.500')
  })

  it('mengirim pesanan: hanya barang/satuan/jumlah dan isian, lalu menampilkan kode, total server, dan tautan WhatsApp; keranjang kosong dan data pribadi tidak disimpan', async () => {
    handler = () => json(open([item(1)]))
    const w = await mountView()
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await w.find('.cart-bar').trigger('click')
    await fill(w)
    await w.find('form.form').trigger('submit')
    await flushPromises()

    expect(orderCalls).toHaveLength(1)
    expect(orderCalls[0]).toMatchObject({ name: 'Bu Sari', phone: '081234567890', consent: true, website: '', lines: [{ public_id: 'pub000000001', unit: 'pcs', qty: 2 }] })
    expect(JSON.stringify(orderCalls[0])).not.toContain('price')
    expect(w.find('[aria-label="Kode pesanan"]').text()).toBe('PSN-261209-K7QD')
    expect(w.find('[aria-label="Isi pesanan"]').text()).toContain('Rp 7.000')
    const link = w.find('a[href^="https://wa.me/628111222333"]')
    expect(link.exists()).toBe(true)
    expect(link.attributes('rel')).toContain('noopener')
    expect(localStorage.getItem('tokoin.catalogue.cart.v1')).toBeNull()
    expect(JSON.stringify(Object.entries(localStorage))).not.toContain('Bu Sari')
    expect(JSON.stringify(Object.entries(localStorage))).not.toContain('0812345')
  })

  it('tautan WhatsApp yang bukan wa.me dari server tidak dijadikan link', async () => {
    handler = () => json(open([item(1)]))
    orderHandler = () => json({ code: 'PSN-X', total: 3500, lines: [], whatsapp_url: 'https://evil.example/628111222333', duplicate: false }, 201)
    const w = await mountView()
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await w.find('.cart-bar').trigger('click')
    await fill(w)
    await w.find('form.form').trigger('submit')
    await flushPromises()

    expect(w.find('[aria-label="Kode pesanan"]').exists()).toBe(true)
    expect(w.findAll('a').some((a) => (a.attributes('href') ?? '').includes('evil'))).toBe(false)
    expect(w.text()).toContain('Toko akan menghubungi Anda')
  })

  it('isian kurang: pesan jelas dan tidak ada permintaan ke server', async () => {
    handler = () => json(open([item(1)]))
    const w = await mountView()
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await w.find('.cart-bar').trigger('click')

    await w.find('form.form').trigger('submit')
    await flushPromises()
    expect(w.find('[role="alert"]').text()).toContain('nama')

    await w.find('input[aria-label="Nama"]').setValue('Bu Sari')
    await w.find('input[aria-label="Nomor WhatsApp"]').setValue('081234567890')
    await w.find('form.form').trigger('submit')
    await flushPromises()
    expect(w.find('[role="alert"]').text()).toContain('persetujuan')
    expect(orderCalls).toHaveLength(0)
  })

  it('kolom jebakan (honeypot) tidak terlihat dan tidak bisa difokuskan, tetapi ikut terkirim bila terisi', async () => {
    handler = () => json(open([item(1)]))
    const w = await mountView()
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await w.find('.cart-bar').trigger('click')

    const trap = w.find('input[name="website"]')
    expect(trap.attributes('tabindex')).toBe('-1')
    expect(trap.attributes('aria-hidden')).toBe('true')
    await fill(w)
    await trap.setValue('http://spam.example')
    await w.find('form.form').trigger('submit')
    await flushPromises()
    expect(orderCalls[0].website).toBe('http://spam.example')
  })

  it('galat server ditampilkan, keranjang tetap utuh, dan percobaan ulang memakai id yang sama; mengubah isi memakai id baru', async () => {
    handler = () => json(open([item(1)]))
    orderHandler = () => json({ message: 'Barang 1: sedang habis.' }, 422)
    const w = await mountView()
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await w.find('.cart-bar').trigger('click')
    await fill(w)
    await w.find('form.form').trigger('submit')
    await flushPromises()
    expect(w.find('[role="alert"]').text()).toContain('sedang habis')
    expect(localStorage.getItem('tokoin.catalogue.cart.v1')).not.toBeNull()

    await w.find('form.form').trigger('submit')
    await flushPromises()
    expect(orderCalls[1].client_id).toBe(orderCalls[0].client_id)

    await w.find('button[aria-label="Tambah Barang 1"]').trigger('click')
    await flushPromises()
    await w.find('form.form').trigger('submit')
    await flushPromises()
    expect(orderCalls[2].client_id).not.toBe(orderCalls[0].client_id)
  })

  it('mengurangi sampai nol menghapus baris dan mengosongkan keranjang', async () => {
    handler = () => json(open([item(1)]))
    const w = await mountView()
    await w.find('button[aria-label="Tambah Barang 1 ke keranjang"]').trigger('click')
    await w.find('.cart-bar').trigger('click')

    await w.find('button[aria-label="Kurangi Barang 1"]').trigger('click')
    await flushPromises()

    expect(w.text()).toContain('Keranjang masih kosong')
    expect(localStorage.getItem('tokoin.catalogue.cart.v1')).toBeNull()
  })
})
