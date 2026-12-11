import 'fake-indexeddb/auto'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia } from 'pinia'
import Dexie from 'dexie'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import App from './App.vue'
import { setRevokedHandler } from './lib/api'
import { db } from './lib/db'
import { enterWithPin, hasVault, lock } from './lib/vault-session'

const user = { id: 5, name: 'Sari', username: 'sari', role: 'cashier' as const }
const session = { token: 'tok', user, device: { id: 1, code: 'A1' } }
let fetchBody: (url: string) => { status: number; body: unknown } = () => ({ status: 200, body: {} })

const stubCashier = { template: '<div data-cashier>kasir terbuka</div>', props: ['session'], emits: ['logout'] }

async function boot() {
  const w = mount(App, { global: { plugins: [createPinia()], stubs: { CashierView: stubCashier } } })
  await flushPromises()
  return w
}

beforeEach(async () => {
  lock()
  localStorage.clear()
  for (const n of await Dexie.getDatabaseNames()) await Dexie.delete(n)
  lock()
  window.history.pushState({}, '', '/')
  vi.stubGlobal('fetch', vi.fn(async (url: string) => {
    const r = fetchBody(url)
    return new Response(JSON.stringify(r.body), { status: r.status })
  }))
})
afterEach(() => {
  vi.unstubAllGlobals()
  setRevokedHandler(null)
})

const saveSession = () => {
  localStorage.setItem('tokoin.session', JSON.stringify(session))
  localStorage.setItem('tokoin.deviceKey', 'kunci-perangkat')
}

describe('App: data lokal terkunci sampai PIN dimasukkan', () => {
  it('sesi tersimpan dengan brankas: layar PIN muncul, kasir belum terbuka', async () => {
    await enterWithPin(5, '123456', { iter: 1000 })
    lock()
    saveSession()

    const w = await boot()

    expect(w.find('input[aria-label="PIN"]').exists()).toBe(true)
    expect(w.text()).toContain('Halo, Sari')
    expect(w.find('[data-cashier]').exists()).toBe(false)
  })

  it('PIN salah tetap terkunci dengan pesan; PIN benar membuka kasir dan data pengguna', async () => {
    await enterWithPin(5, '123456', { iter: 1000 })
    await db.sales.add({ id: 's1' } as never)
    lock()
    saveSession()
    const w = await boot()

    await w.find('input[aria-label="PIN"]').setValue('654321')
    await w.find('form').trigger('submit')
    await vi.waitFor(() => expect(w.find('[role=alert]').exists()).toBe(true))
    expect(w.find('[role=alert]').text()).toContain('PIN salah')
    expect(w.find('[data-cashier]').exists()).toBe(false)

    await w.find('input[aria-label="PIN"]').setValue('123456')
    await w.find('form').trigger('submit')
    await vi.waitFor(() => expect(w.find('[data-cashier]').exists()).toBe(true))
    expect(await db.sales.count()).toBe(1)
  })

  it('lupa PIN: butuh konfirmasi, lalu data lokal dihapus dan kembali ke layar masuk', async () => {
    await enterWithPin(5, '123456', { iter: 1000 })
    lock()
    saveSession()
    const w = await boot()

    expect(w.text()).not.toContain('Hapus data lokal dan keluar')
    await w.find('button.link').trigger('click')
    expect(w.find('.warn').text()).toContain('belum terkirim ke server akan hilang')
    await w.find('button.danger').trigger('click')
    await vi.waitFor(() => expect(w.text()).toContain('Nama pengguna'))

    expect(hasVault(5)).toBe(false)
    expect(await Dexie.getDatabaseNames()).not.toContain('tokoin-u5')
  })

  it('sesi tersimpan tanpa brankas (data lama tak terenkripsi) diminta masuk ulang, bukan dibuka begitu saja', async () => {
    saveSession()

    const w = await boot()

    expect(w.find('[data-cashier]').exists()).toBe(false)
    expect(w.text()).toContain('Nama pengguna')
    expect(localStorage.getItem('tokoin.session')).toBeNull()
  })

  it('masuk dengan PIN yang benar menurut server tetapi tidak cocok dengan data lama: ditahan sampai pengguna memutuskan', async () => {
    await enterWithPin(5, '111111', { iter: 1000 }) // data lama dibuat dengan PIN lama
    await db.sales.add({ id: 'lama' } as never)
    lock()
    fetchBody = () => ({ status: 200, body: { token: 'tok2', user, device: { id: 1, code: 'A1' } } })

    const w = await boot()
    await w.find('input[autocomplete=username]').setValue('sari')
    await w.find('input[type=password]').setValue('222222') // PIN baru, sudah diganti pemilik
    await w.find('input').setValue('kunci-perangkat')
    await w.find('form').trigger('submit')
    await vi.waitFor(() => expect(w.find('.warn').exists()).toBe(true))

    expect(w.find('[data-cashier]').exists()).toBe(false)
    expect(w.find('.warn').text()).toContain('PIN pernah diganti')
    expect(localStorage.getItem('tokoin.session')).toBeNull()

    await w.find('button.danger').trigger('click')
    await vi.waitFor(() => expect(w.find('[data-cashier]').exists()).toBe(true))
    expect(await db.sales.count()).toBe(0)
  })

  it('perangkat dicabut: semua data lokal dihapus dan kembali ke layar masuk', async () => {
    await enterWithPin(5, '123456', { iter: 1000 })
    await db.sales.add({ id: 's1' } as never)
    saveSession()
    const { apiGet, setSession } = await import('./lib/api')
    const w = await boot() // sesi tersimpan + terkunci; buka dulu
    await w.find('input[aria-label="PIN"]').setValue('123456')
    await w.find('form').trigger('submit')
    await vi.waitFor(() => expect(w.find('[data-cashier]').exists()).toBe(true))

    setSession({ token: 'tok', deviceKey: 'kunci-perangkat' })
    fetchBody = () => ({ status: 401, body: { message: 'Perangkat ini sudah dicabut.', code: 'device_revoked' } })
    await apiGet('/me').catch(() => undefined)
    await vi.waitFor(() => expect(w.text()).toContain('Nama pengguna'))

    expect(w.find('[data-cashier]').exists()).toBe(false)
    expect(hasVault(5)).toBe(false)
    expect(localStorage.getItem('tokoin.deviceKey')).toBeNull()
    expect((await Dexie.getDatabaseNames()).filter((n) => n.startsWith('tokoin-u'))).toEqual([])
  })
})
