import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import App from './App.vue'

const catalogueBody = {
  shop: { name: 'Toko Bu Tini', logo_url: null, primary_color: null, whatsapp_number: null },
  categories: [], items: [], page: 1, per_page: 24, total: 0, last_page: 1,
}

let fetchCalls: { url: string; init?: RequestInit }[] = []

beforeEach(() => {
  fetchCalls = []
  vi.stubGlobal('fetch', vi.fn(async (url: string, init?: RequestInit) => {
    fetchCalls.push({ url, init })
    return new Response(JSON.stringify(catalogueBody), { status: 200 })
  }))
  localStorage.clear()
})
afterEach(() => {
  vi.unstubAllGlobals()
  window.history.pushState({}, '', '/')
})

async function at(path: string) {
  window.history.pushState({}, '', path)
  // App membaca alamat saat dimuat: pasang baru tiap kali
  const w = mount(App, { global: { plugins: [createPinia()] } })
  await flushPromises()
  return w
}

describe('App: halaman pelanggan dan kasir terpisah', () => {
  it('/katalog menampilkan katalog tanpa masuk, tanpa formulir login', async () => {
    const w = await at('/katalog')

    expect(w.find('h1').text()).toBe('Toko Bu Tini')
    expect(w.find('input[aria-label="Cari produk"]').exists()).toBe(true)
    expect(w.text()).not.toContain('PIN')
    expect(fetchCalls[0].url).toBe('/api/public/catalogue')
  })

  it('/katalog tidak membaca sesi kasir yang tersimpan dan tidak mengirimnya ke server', async () => {
    localStorage.setItem('tokoin.session', JSON.stringify({ token: 'rahasia-token', deviceKey: 'rahasia-kunci', user: { id: 1, name: 'Sari', username: 'sari', role: 'cashier' }, device: { id: 1, code: 'K1' } }))
    const w = await at('/katalog')

    expect(w.text()).not.toContain('Sari')
    expect(JSON.stringify(fetchCalls)).not.toContain('rahasia')
  })

  it('alamat lain tetap aplikasi kasir (masuk lebih dulu)', async () => {
    const w = await at('/')
    expect(w.find('h1').text()).not.toBe('Toko Bu Tini')
    expect(fetchCalls.some((c) => c.url.includes('/public/catalogue'))).toBe(false)
  })

  it('alamat yang mirip bukan katalog', async () => {
    const w = await at('/katalog-rahasia')
    expect(fetchCalls.some((c) => c.url.includes('/public/catalogue'))).toBe(false)
    expect(w.exists()).toBe(true)
  })
})
