import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from './api'
import { changeOrder } from './orders-inbox'

const respond = (status: number, body: unknown = {}) => vi.fn(async () => new Response(JSON.stringify(body), { status })) as unknown as typeof fetch

beforeEach(() => setSession({ token: 't', deviceKey: 'k' }))

describe('changeOrder', () => {
  it('konfirmasi dan siap dikirim tanpa isi; batal membawa alasan', async () => {
    const f = respond(200, { id: 4, status: 'confirmed' })
    await changeOrder(4, 'confirm', undefined, f)
    await changeOrder(4, 'ready', undefined, f)
    await changeOrder(4, 'cancel', 'stok rusak', f)

    const calls = (f as unknown as ReturnType<typeof vi.fn>).mock.calls
    expect(calls.map((c) => c[0])).toEqual(['/api/orders/4/confirm', '/api/orders/4/ready', '/api/orders/4/cancel'])
    expect(calls.map((c) => JSON.parse((c[1] as RequestInit).body as string))).toEqual([{}, {}, { reason: 'stok rusak' }])
    expect(calls.every((c) => (c[1] as RequestInit).method === 'POST')).toBe(true)
  })

  it('pesan server dipakai apa adanya; 403 dan galat server punya penjelasan; tanpa jaringan jelas; 401 dilempar ulang', async () => {
    await expect(changeOrder(4, 'confirm', undefined, respond(422, { message: 'Stok tidak cukup untuk dikonfirmasi.' }))).rejects.toThrow('Stok tidak cukup')
    await expect(changeOrder(4, 'confirm', undefined, respond(403))).rejects.toThrow('tidak boleh')
    await expect(changeOrder(4, 'confirm', undefined, respond(500))).rejects.toThrow('Coba lagi')
    await expect(changeOrder(4, 'confirm', undefined, vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch)).rejects.toThrow('Tidak ada sinyal')
    await expect(changeOrder(4, 'confirm', undefined, respond(401))).rejects.toMatchObject({ status: 401 })
  })
})
