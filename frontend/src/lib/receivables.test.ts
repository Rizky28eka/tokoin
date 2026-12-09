import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from './api'
import { BUCKET_LABEL, BUCKETS, fetchReceivables, markReminded, safeWhatsappUrl } from './receivables'

const json = (status: number, body: unknown) => vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch

beforeEach(() => setSession({ token: 't', deviceKey: 'k' }))

describe('safeWhatsappUrl', () => {
  it('hanya menerima tautan https wa.me dengan nomor Indonesia', () => {
    const ok = 'https://wa.me/628123456789?text=Halo%20Bu%20Sari'
    expect(safeWhatsappUrl(ok)).toBe(ok)
  })

  it.each([
    ['skema lain', 'javascript:alert(1)'],
    ['http biasa', 'http://wa.me/628123456789?text=x'],
    ['domain lain', 'https://wa.me.evil.example/628123456789'],
    ['domain serupa', 'https://evil.example/628123456789?u=wa.me'],
    ['nomor bukan 62', 'https://wa.me/15551234567?text=x'],
    ['nomor terlalu pendek', 'https://wa.me/62123?text=x'],
    ['bukan url', 'bukan tautan'],
    ['kosong', ''],
  ])('menolak %s', (_n, url) => {
    expect(safeWhatsappUrl(url)).toBeNull()
  })

  it('null tetap null', () => expect(safeWhatsappUrl(null)).toBeNull())
})

describe('fetchReceivables dan markReminded', () => {
  it('membaca laporan dari server', async () => {
    const f = json(200, { as_of: '2026-12-31', totals: { buckets: { current: 1, d1_7: 2, d8_30: 3, d31_plus: 4 }, receivable: 10 }, customers: [] })
    const r = await fetchReceivables(f)
    expect(r.totals.receivable).toBe(10)
    expect((f as unknown as ReturnType<typeof vi.fn>).mock.calls[0][0]).toBe('/api/receivables')
  })

  it('menandai terkirim lewat POST; pesan server dipakai bila gagal; 401 dilempar ulang', async () => {
    const f = json(200, { customer_id: 4 })
    await markReminded(4, f)
    const [url, init] = (f as unknown as ReturnType<typeof vi.fn>).mock.calls[0]
    expect(url).toBe('/api/customers/4/reminders')
    expect((init as RequestInit).method).toBe('POST')

    await expect(markReminded(4, json(422, { message: 'Pelanggan ini tidak punya utang yang lewat jatuh tempo.' }))).rejects.toThrow('tidak punya utang')
    await expect(markReminded(4, vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch)).rejects.toThrow('Periksa sinyal')
    await expect(markReminded(4, json(401, {}))).rejects.toMatchObject({ status: 401 })
  })
})

describe('label bucket', () => {
  it('urut dari lancar sampai paling lama, tiap bucket punya label', () => {
    expect(BUCKETS).toEqual(['current', 'd1_7', 'd8_30', 'd31_plus'])
    for (const b of BUCKETS) expect(BUCKET_LABEL[b]).toBeTruthy()
  })
})
