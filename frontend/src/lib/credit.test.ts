import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { requestCreditApproval } from './approvals'
import { creditCheck, isOverdue, pendingCustomerDelta, viewCustomer } from './credit'
import { db, type LocalCustomer, type OutboxRow, type SaleRecord } from './db'
import { formatRupiah } from './money'
import { setSession } from './api'

const cust = (over: Partial<LocalCustomer> = {}): LocalCustomer => ({
  id: 1, name: 'Bu Sari', nameLower: 'bu sari', phone: null, isActive: true, balance: 20000, creditLimit: 100000, overdue: 0, oldestDue: null, ...over,
})

const sale = (id: string, customerId: number | null, payments: SaleRecord['payments']): SaleRecord => ({
  id, receiptNo: `TKN-K1-20261209-${id}`, shiftId: 'sh', createdAt: '2026-12-09T03:00:00.000Z', cashierId: 5, cashierName: 'S', deviceCode: 'K1', customerGroupId: null,
  customerId, lines: [], subtotal: 0, lineDiscounts: 0, cartDiscount: 0, rounding: 0, total: 0, payments, status: 'completed',
})
const ob = (id: string, status: OutboxRow['status'], op: Pick<OutboxRow, 'type' | 'payload'>): OutboxRow =>
  ({ id, status, attempts: 0, lastError: null, createdAt: '2026-12-09T03:00:00.000Z', ...op }) as OutboxRow

beforeEach(async () => {
  await db.outbox.clear()
  await db.sales.clear()
})

describe('pendingCustomerDelta', () => {
  it('kasbon yang belum dikonfirmasi menambah saldo; yang sudah acknowledged tidak dihitung dua kali', async () => {
    await db.outbox.put(ob('a', 'queued', { type: 'sale', payload: sale('a', 1, [{ method: 'cash', amount: 5000, tendered: 5000, change: 0 }, { method: 'kasbon', amount: 20000 }]) }))
    await db.outbox.put(ob('b', 'sent', { type: 'sale', payload: sale('b', 1, [{ method: 'kasbon', amount: 7000 }]) }))
    await db.outbox.put(ob('c', 'acknowledged', { type: 'sale', payload: sale('c', 1, [{ method: 'kasbon', amount: 99999 }]) }))
    await db.outbox.put(ob('d', 'rejected', { type: 'sale', payload: sale('d', 1, [{ method: 'kasbon', amount: 88888 }]) }))
    await db.outbox.put(ob('e', 'queued', { type: 'sale', payload: sale('e', 2, [{ method: 'kasbon', amount: 1000 }]) }))
    await db.outbox.put(ob('f', 'queued', { type: 'sale', payload: sale('f', null, [{ method: 'cash', amount: 5000, tendered: 5000, change: 0 }]) }))

    const d = await pendingCustomerDelta()

    expect(d.get(1)).toBe(27000)
    expect(d.get(2)).toBe(1000)
    expect(d.size).toBe(2)
  })

  it('void dan retur lewat kasbon yang belum terkirim mengurangi saldo', async () => {
    const s = sale('s1', 1, [{ method: 'cash', amount: 10000, tendered: 10000, change: 0 }, { method: 'kasbon', amount: 20000 }])
    await db.sales.put(s)
    await db.outbox.put(ob('v', 'queued', { type: 'sale_void', payload: { id: 'v', saleId: 's1', shiftId: 'sh', createdAt: '2026-12-09T04:00:00.000Z', cashierId: 5, deviceCode: 'K1', reason: 'x', approvalToken: 't' } as never }))
    const s2 = sale('s2', 1, [{ method: 'kasbon', amount: 15000 }])
    await db.sales.put(s2)
    await db.outbox.put(ob('r', 'sent', { type: 'return', payload: { id: 'r', saleId: 's2', refunds: [{ method: 'kasbon', amount: 6000 }, { method: 'cash', amount: 100 }] } as never }))

    const d = await pendingCustomerDelta()

    expect(d.get(1)).toBe(-20000 - 6000)
  })
})

describe('viewCustomer', () => {
  it('saldo = saldo server + operasi lokal; sisa batas tidak pernah negatif', () => {
    expect(viewCustomer(cust(), new Map([[1, 30000]]))).toEqual({ balance: 50000, available: 50000 })
    expect(viewCustomer(cust({ balance: 90000 }), new Map([[1, 30000]]))).toEqual({ balance: 120000, available: 0 })
  })
})

describe('creditCheck', () => {
  const rp = formatRupiah
  const check = (c: LocalCustomer, amount: number, delta = new Map<number, number>(), today = '2026-12-09') => creditCheck(c, amount, delta, rp, today)

  it('persis di batas boleh, lebih satu rupiah butuh persetujuan', () => {
    expect(check(cust(), 80000).ok).toBe(true)
    const over = check(cust(), 80001)
    expect(over.ok).toBe(false)
    expect(over.problems).toEqual(['over_limit'])
    expect(over.approvable).toBe(true)
  })

  it('operasi lokal yang belum terkirim ikut dihitung terhadap batas', () => {
    expect(check(cust(), 50000, new Map([[1, 40000]])).problems).toEqual(['over_limit']) // 20000 + 40000 + 50000 > 100000
    expect(check(cust(), 50000, new Map([[1, 30000]])).ok).toBe(true)
  })

  it('pelanggan tanpa batas selalu butuh persetujuan dan pesannya jelas', () => {
    const r = check(cust({ creditLimit: 0, balance: 0 }), 1000)
    expect(r.ok).toBe(false)
    expect(r.messages[0]).toContain('belum diberi batas')
  })

  it('menunggak dinilai dari jatuh tempo terdekat dan jam perangkat: hari jatuh tempo itu sendiri belum menunggak', () => {
    const c = cust({ oldestDue: '2026-12-09' })
    expect(check(c, 1000, new Map(), '2026-12-09').ok).toBe(true)
    const next = check(c, 1000, new Map(), '2026-12-10')
    expect(next.problems).toEqual(['overdue'])
    expect(next.messages[0]).toContain('2026-12-09')
    expect(isOverdue({ oldestDue: null }, '2030-01-01')).toBe(false)
  })

  it('batas dan tunggakan dilaporkan bersama; pelanggan tidak aktif tidak bisa disetujui', () => {
    const both = check(cust({ oldestDue: '2026-11-01', overdue: 5000 }), 90000)
    expect(both.problems).toEqual(['over_limit', 'overdue'])
    const off = check(cust({ isActive: false }), 1000)
    expect(off.approvable).toBe(false)
    expect(off.problems).toEqual(['inactive'])
  })
})

describe('requestCreditApproval', () => {
  beforeEach(() => setSession({ token: 't', deviceKey: 'k' }))

  it('mengirim tujuan credit dengan pelanggan dan jumlah, dan hanya token yang kembali', async () => {
    const calls: unknown[] = []
    const f = vi.fn(async (_u: string, init?: RequestInit) => {
      calls.push(JSON.parse(init!.body as string))
      return new Response(JSON.stringify({ token: 'tok', expires_in: 300, approver: { id: 9, name: 'Bu Tini' } }), { status: 200 })
    }) as unknown as typeof fetch

    const a = await requestCreditApproval({ username: ' manajer ', pin: '654321', customerId: 7, amount: 120000 }, f)

    expect(a).toEqual({ token: 'tok', approverName: 'Bu Tini' })
    expect(calls[0]).toEqual({ username: 'manajer', pin: '654321', purpose: 'credit', customer_id: 7, amount: 120000 })
  })

  it('gagal dengan pesan yang jelas: PIN salah, tanpa sinyal', async () => {
    const deny = vi.fn(async () => new Response(JSON.stringify({ message: 'x' }), { status: 422 })) as unknown as typeof fetch
    await expect(requestCreditApproval({ username: 'm', pin: '1', customerId: 1, amount: 1 }, deny)).rejects.toThrow(/PIN penyetuju/)
    const offline = vi.fn(async () => { throw new TypeError('offline') }) as unknown as typeof fetch
    await expect(requestCreditApproval({ username: 'm', pin: '1', customerId: 1, amount: 1 }, offline)).rejects.toThrow(/online/)
  })
})
