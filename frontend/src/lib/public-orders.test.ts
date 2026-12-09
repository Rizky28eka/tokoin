import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from './api'
import { OrderError, placeOrder, validateContact, type OrderContact } from './public-orders'

const contact = (over: Partial<OrderContact> = {}): OrderContact => ({ name: 'Bu Sari', phone: '081234567890', note: '', consent: true, website: '', ...over })
const lines = [{ public_id: 'pub000000001', unit: 'pcs', qty: 2 }]
const respond = (status: number, body: unknown = {}) => vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch

describe('validateContact', () => {
  it('menerima isian yang benar', () => expect(validateContact(contact())).toBeNull())

  it.each([
    ['nama kosong', { name: '   ' }, 'nama'],
    ['nama terlalu panjang', { name: 'x'.repeat(101) }, 'panjang'],
    ['nomor kosong', { phone: '' }, 'nomor'],
    ['nomor terlalu pendek', { phone: '12345' }, 'nomor'],
    ['nomor terlalu panjang', { phone: '1'.repeat(16) }, 'nomor'],
    ['catatan terlalu panjang', { note: 'x'.repeat(201) }, 'Catatan'],
    ['tanpa persetujuan', { consent: false }, 'persetujuan'],
  ])('menolak %s', (_n, over, text) => {
    expect(validateContact(contact(over as Partial<OrderContact>))).toContain(text)
  })

  it('nomor dengan tanda baca tetap sah', () => expect(validateContact(contact({ phone: '+62 812-3456-7890' }))).toBeNull())
})

describe('placeOrder', () => {
  beforeEach(() => setSession({ token: 'rahasia-token', deviceKey: 'rahasia-kunci' }))

  it('mengirim isian dan id percobaan, tanpa kredensial walau perangkat sedang masuk sebagai kasir, dan tanpa harga', async () => {
    const f = respond(201, { code: 'PSN-261209-ABCD', total: 7000, lines: [], whatsapp_url: null, duplicate: false })
    const r = await placeOrder({ clientId: 'cid-1', contact: contact({ name: '  Bu Sari  ', note: ' sore ' }), lines }, f)

    expect(r.code).toBe('PSN-261209-ABCD')
    const [url, init] = (f as unknown as ReturnType<typeof vi.fn>).mock.calls[0]
    expect(url).toBe('/api/public/orders')
    expect((init as RequestInit).credentials).toBe('omit')
    expect(JSON.stringify(init)).not.toContain('rahasia')
    expect(Object.keys((init as RequestInit).headers as Record<string, string>).map((h) => h.toLowerCase()).sort()).toEqual(['accept', 'content-type'])
    const body = JSON.parse((init as RequestInit).body as string)
    expect(body).toEqual({ client_id: 'cid-1', name: 'Bu Sari', phone: '081234567890', note: 'sore', consent: true, website: '', lines })
    expect(JSON.stringify(body)).not.toContain('price')
  })

  it('membawa isi honeypot apa adanya (server yang menolak robot)', async () => {
    const f = respond(201, { code: 'X', total: 0, lines: [], whatsapp_url: null, duplicate: false })
    await placeOrder({ clientId: 'c', contact: contact({ website: 'http://spam.example' }), lines }, f)
    expect(JSON.parse(((f as unknown as ReturnType<typeof vi.fn>).mock.calls[0][1] as RequestInit).body as string).website).toBe('http://spam.example')
  })

  it.each([
    [404, 'closed', 'tidak dibuka'],
    [422, 'invalid', 'Pesanan tidak bisa diproses'],
    [429, 'rate_limited', 'Terlalu banyak'],
    [503, 'busy', 'tidak menerima'],
    [500, 'server', 'belum bisa dikirim'],
  ])('galat %i menjadi pesan yang aman', async (status, kind, text) => {
    const err = await placeOrder({ clientId: 'c', contact: contact(), lines }, respond(status)).catch((e) => e as OrderError)
    expect(err).toBeInstanceOf(OrderError)
    expect((err as OrderError).kind).toBe(kind)
    expect((err as OrderError).message).toContain(text)
  })

  it('pesan 422 dari server (mis. barang habis) dipakai apa adanya', async () => {
    const err = await placeOrder({ clientId: 'c', contact: contact(), lines }, respond(422, { message: 'Teh Botol: sedang habis.' })).catch((e) => e as OrderError)
    expect((err as OrderError).message).toBe('Teh Botol: sedang habis.')
  })

  it('tanpa jaringan: pesan jelas bahwa pesanan belum terkirim', async () => {
    const f = vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch
    const err = await placeOrder({ clientId: 'c', contact: contact(), lines }, f).catch((e) => e as OrderError)
    expect((err as OrderError).kind).toBe('network')
    expect((err as OrderError).message).toContain('belum terkirim')
  })
})
