import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from './api'
import { buildQuery, CatalogueError, fetchCatalogue, safeColor, safeImageUrl } from './catalogue'

const respond = (status: number, body: unknown = {}) => vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch

describe('buildQuery', () => {
  it('hanya memuat parameter yang terisi, dipangkas, dan di-encode', () => {
    expect(buildQuery({})).toBe('')
    expect(buildQuery({ q: '  mie goreng ', category: 3, page: 2 })).toBe('?q=mie+goreng&category=3&page=2')
    expect(buildQuery({ q: '', category: null, page: 1 })).toBe('')
    expect(buildQuery({ q: 'a&b=c' })).toBe('?q=a%26b%3Dc')
    expect(buildQuery({ q: 'x'.repeat(80) })).toBe(`?q=${'x'.repeat(50)}`)
  })
})

describe('fetchCatalogue', () => {
  beforeEach(() => setSession({ token: 'rahasia-token', deviceKey: 'rahasia-kunci' }))

  it('tidak pernah mengirim token atau kunci perangkat, walau perangkat sedang masuk sebagai kasir', async () => {
    const f = respond(200, { items: [] })
    await fetchCatalogue({ q: 'mie' }, f)

    const [url, init] = (f as unknown as ReturnType<typeof vi.fn>).mock.calls[0]
    expect(url).toBe('/api/public/catalogue?q=mie')
    const headers = (init as RequestInit).headers as Record<string, string>
    expect(Object.keys(headers).map((h) => h.toLowerCase())).toEqual(['accept'])
    expect(JSON.stringify(init)).not.toContain('rahasia')
    expect((init as RequestInit).credentials).toBe('omit')
  })

  it('memetakan galat menjadi pesan yang aman untuk pelanggan', async () => {
    await expect(fetchCatalogue({}, respond(404))).rejects.toMatchObject({ kind: 'unavailable', message: 'Katalog sedang tidak tersedia.' })
    await expect(fetchCatalogue({}, respond(429))).rejects.toMatchObject({ kind: 'rate_limited' })
    await expect(fetchCatalogue({}, respond(500))).rejects.toMatchObject({ kind: 'server' })
    await expect(fetchCatalogue({}, vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch)).rejects.toMatchObject({ kind: 'network' })
    await expect(fetchCatalogue({}, respond(404))).rejects.toBeInstanceOf(CatalogueError)
  })
})

describe('safeImageUrl dan safeColor', () => {
  it.each([
    ['https biasa', 'https://example.com/a.jpg', 'https://example.com/a.jpg'],
    ['http', 'http://example.com/a.jpg', null],
    ['javascript', 'javascript:alert(1)', null],
    ['data', 'data:image/png;base64,AAAA', null],
    ['bukan url', 'bukan url', null],
    ['kosong', null, null],
  ])('foto: %s', (_n, url, expected) => {
    expect(safeImageUrl(url as string | null)).toBe(expected)
  })

  it('warna hanya #rrggbb', () => {
    expect(safeColor('#1f2937')).toBe('#1f2937')
    for (const bad of ['red', '#fff', '#1f2937; background:url(x)', 'url(javascript:x)', '', null]) expect(safeColor(bad as string | null)).toBeNull()
  })
})
