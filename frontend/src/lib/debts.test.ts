import { beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, setSession } from './api'
import { fetchOpenItems, payDebt } from './debts'

const json = (status: number, body: unknown) => vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch

beforeEach(() => setSession({ token: 't', deviceKey: 'k' }))

describe('ApiError.detail', () => {
  it('membawa pesan server tanpa mengubah pesan umum', async () => {
    const { apiPost } = await import('./api')
    const err = await apiPost<never>('/x', {}, json(422, { message: 'Buka shift dulu' })).catch((e) => e as ApiError)
    expect(err.message).toBe('Permintaan gagal (422)')
    expect(err.detail).toBe('Buka shift dulu')
    const none = await apiPost<never>('/x', {}, vi.fn(async () => new Response('bukan json', { status: 500 })) as unknown as typeof fetch).catch((e) => e as ApiError)
    expect(none.detail).toBeUndefined()
  })
})

describe('payDebt', () => {
  const base = { clientId: 'cid-1', customerId: 4, amount: 20000, method: 'cash' as const }

  it('mengirim client_id, jumlah, metode, dan keep_credit eksplisit; hasilnya dipetakan', async () => {
    const f = json(201, { balance: 10000, applied: 20000, store_credit_added: 0, duplicate: false })
    const r = await payDebt(base, f)

    expect(r).toEqual({ balance: 10000, applied: 20000, storeCreditAdded: 0, duplicate: false })
    const [url, init] = (f as unknown as ReturnType<typeof vi.fn>).mock.calls[0]
    expect(url).toBe('/api/customers/4/payments')
    expect(JSON.parse((init as RequestInit).body as string)).toEqual({ client_id: 'cid-1', amount: 20000, method: 'cash', keep_credit: false })
  })

  it('kirim ulang yang dijawab duplikat tidak dianggap gagal', async () => {
    const r = await payDebt({ ...base, keepCredit: true }, json(200, { balance: 1, applied: null, store_credit_added: null, duplicate: true }))
    expect(r.duplicate).toBe(true)
    expect(r.applied).toBe(0)
  })

  it('jumlah tidak sah ditolak sebelum menghubungi jaringan', async () => {
    const f = json(201, {})
    for (const amount of [0, -1, 10.5]) await expect(payDebt({ ...base, amount }, f)).rejects.toThrow('bilangan bulat')
    expect(f).not.toHaveBeenCalled()
  })

  it('pesan server dipakai; 403 dan galat server punya penjelasan; tanpa jaringan jelas; 401 dilempar ulang', async () => {
    await expect(payDebt(base, json(422, { message: 'Buka shift dulu: ...' }))).rejects.toThrow('Buka shift dulu')
    await expect(payDebt(base, json(403, {}))).rejects.toThrow('tidak boleh')
    await expect(payDebt(base, json(500, {}))).rejects.toThrow('Coba lagi')
    await expect(payDebt(base, vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch)).rejects.toThrow('Tidak ada sinyal')
    await expect(payDebt(base, json(401, {}))).rejects.toMatchObject({ status: 401 })
  })
})

describe('fetchOpenItems', () => {
  it('membaca utang terbuka pelanggan', async () => {
    const r = await fetchOpenItems(4, json(200, { balance: 5000, store_credit: 0, items: [{ ref: 's', type: 'charge', due_date: '2026-12-16', open: 5000 }] }))
    expect(r.items[0].open).toBe(5000)
  })
})
