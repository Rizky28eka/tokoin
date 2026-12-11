import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from './api'
import { db } from './db'
import { loadLookups, loadPromos } from './sync-lookups'

const ok = (body: unknown) => new Response(JSON.stringify(body), { status: 200 })

beforeEach(async () => {
  await db.meta.clear()
  setSession({ token: 't', deviceKey: 'k' })
})

describe('loadLookups', () => {
  it('mengambil dari server dan menyimpan salinan', async () => {
    const f = vi.fn(async (url: string) => (url.endsWith('/units') ? ok([{ id: 1, name: 'pcs' }]) : ok({ shop_name: 'Toko Bu Tini', rounding: 100 }))) as unknown as typeof fetch
    const r = await loadLookups(f)
    expect(r.units).toEqual({ 1: 'pcs' })
    expect(r.settings.shop_name).toBe('Toko Bu Tini')
    expect(r.settings.rounding).toBe(100)
  })

  it('offline: memakai salinan terakhir', async () => {
    await loadLookups(vi.fn(async (url: string) => (url.endsWith('/units') ? ok([{ id: 1, name: 'pcs' }]) : ok({ shop_name: 'Toko Bu Tini' }))) as unknown as typeof fetch)
    const offline = vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch
    const r = await loadLookups(offline)
    expect(r.units).toEqual({ 1: 'pcs' })
    expect(r.settings.shop_name).toBe('Toko Bu Tini')
  })

  it('offline dan belum pernah sinkron: nilai bawaan, tidak error', async () => {
    const offline = vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch
    const r = await loadLookups(offline)
    expect(r.units).toEqual({})
    expect(r.settings.rounding).toBe(0)
  })

  it('401 (perangkat dicabut) diteruskan, tidak disembunyikan oleh salinan lama', async () => {
    await loadLookups(vi.fn(async () => ok([])) as unknown as typeof fetch)
    const revoked = vi.fn(async () => new Response('{}', { status: 401 })) as unknown as typeof fetch
    await expect(loadLookups(revoked)).rejects.toMatchObject({ status: 401 })
  })
})

describe('loadPromos', () => {
  const promo = { id: 1, name: 'Beli 2 gratis 1', type: 'buy_x_get_y', itemId: 1 }

  it('mengambil dari server dan menyimpan salinan untuk offline', async () => {
    const online = vi.fn(async () => ok({ promos: [promo] })) as unknown as typeof fetch
    expect(await loadPromos(online)).toEqual([promo])
    const offline = vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch
    expect(await loadPromos(offline)).toEqual([promo])
  })

  it('belum pernah terunduh dan offline: tanpa promo, bukan galat', async () => {
    const offline = vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch
    expect(await loadPromos(offline)).toEqual([])
  })

  it('sesi habis (401) diteruskan agar layar kembali ke login', async () => {
    const expired = vi.fn(async () => new Response('{}', { status: 401 })) as unknown as typeof fetch
    await expect(loadPromos(expired)).rejects.toMatchObject({ status: 401 })
  })
})
