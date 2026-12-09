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
