import 'fake-indexeddb/auto'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from '../lib/api'
import { db } from '../lib/db'
import CashierView from './CashierView.vue'

const apiItem = (id: number, name: string, price: number, barcode: string, extra = {}) => ({
  id, code: `K-${id}`, name, category_id: null, base_unit_id: 1, price,
  is_favorite: false, is_active: true,
  barcodes: [{ barcode, unit_id: null }], conversions: [], price_tiers: [], ...extra,
})

const ITEMS = [
  apiItem(1, 'Mie Goreng Indomie', 3500, '8998866200318', {
    price_tiers: [{ unit_id: null, customer_group_id: null, min_qty: 10, price: 3300 }],
  }),
  apiItem(2, 'Teh Botol Sosro', 5000, '8991'),
  apiItem(3, 'Minyak Goreng Bimoli 2 L', 38000, '8993', { is_favorite: true }),
]

function fakeServer(sync: 'ack' | 'offline' | 'reject' = 'offline', settingsExtra: Record<string, unknown> = {}) {
  return vi.fn(async (url: string, init?: RequestInit) => {
    if (url.startsWith('/api/sync')) {
      if (sync === 'offline') throw new TypeError('offline')
      const ops = JSON.parse(init!.body as string).operations as { id: string }[]
      const results = ops.map((o) => (sync === 'ack' ? { id: o.id, status: 'acknowledged' } : { id: o.id, status: 'rejected', errors: ['Total tidak sama'] }))
      return new Response(JSON.stringify({ results }), { status: 200 })
    }
    const body = url.startsWith('/api/items')
      ? { server_time: '2026-12-09T10:00:00Z', items: ITEMS }
      : url.startsWith('/api/units')
        ? [{ id: 1, name: 'pcs' }]
        : { shop_name: 'Toko Bu Tini', rounding: 0, ...settingsExtra }
    return new Response(JSON.stringify(body), { status: 200 })
  })
}

const session = { token: 't', user: { id: 1, name: 'Sari', username: 'sari', role: 'cashier' as const }, device: { id: 1, code: 'K1' } }

/** Tunggu penulisan IndexedDB palsu dan render ulang sampai tuntas. */
const settle = async () => {
  await flushPromises()
  await new Promise((r) => setTimeout(r, 30))
  await flushPromises()
}

async function open(sync: 'ack' | 'offline' | 'reject' = 'offline', settingsExtra: Record<string, unknown> = {}) {
  for (const t of [db.items, db.meta, db.carts, db.sales, db.outbox, db.receiptLog]) await t.clear()
  vi.stubGlobal('fetch', fakeServer(sync, settingsExtra))
  setSession({ token: 't', deviceKey: 'k' })
  setActivePinia(createPinia())
  const w = mount(CashierView, { props: { session }, attachTo: document.body })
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
  await settle()
}

const cartText = (w: Awaited<ReturnType<typeof open>>) => w.find('.cart').text()

beforeEach(() => {
  document.body.innerHTML = ''
})

describe('CashierView', () => {
  it('menampilkan nama toko dan barang hasil sinkron', async () => {
    const w = await open()
    expect(w.text()).toContain('Toko Bu Tini')
    expect(w.text()).toContain('Mie Goreng Indomie')
    expect(w.text()).toContain('Rp 3.500')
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
    await settle()

    expect(w.find('.toast').text()).toMatch(/Tersimpan TKN-K1-\d{8}-0001 · Rp 3\.500/)
    expect(w.find('.pending').text()).toContain('1 penjualan belum terkirim')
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
    expect(w.find('.pending.bad').text()).toContain('1 penjualan ditolak server')
    expect((await db.outbox.toArray())[0].lastError).toBe('Total tidak sama')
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
