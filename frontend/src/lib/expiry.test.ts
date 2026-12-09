import { describe, expect, it } from 'vitest'
import { expiryState, localDate } from './expiry'

const item = (batches: { expiryDate: string; qty: number }[], tracksExpiry = true) => ({ tracksExpiry, batches })

describe('expiryState', () => {
  it('barang yang tidak dilacak atau belum punya batch tidak pernah diblokir', () => {
    expect(expiryState(item([{ expiryDate: '2020-01-01', qty: 3 }], false), '2026-12-09').state).toBe('none')
    expect(expiryState(item([]), '2026-12-09').state).toBe('none')
    expect(expiryState({ tracksExpiry: true }, '2026-12-09').state).toBe('none') // baris lama tanpa field batches
  })

  it('diblokir bila semua batch tercatat sudah lewat tanggalnya', () => {
    expect(expiryState(item([{ expiryDate: '2026-12-08', qty: 3 }, { expiryDate: '2026-11-01', qty: 1 }]), '2026-12-09').state).toBe('blocked')
  })

  it('hari kedaluwarsa sendiri masih boleh dijual, besoknya tidak', () => {
    const b = [{ expiryDate: '2026-12-09', qty: 3 }]
    expect(expiryState(item(b), '2026-12-09').state).toBe('ok')
    expect(expiryState(item(b), '2026-12-10').state).toBe('blocked')
  })

  it('satu batch layak cukup untuk membuka penjualan, dan tanggal terdekat yang layak dilaporkan', () => {
    const r = expiryState(item([{ expiryDate: '2026-12-01', qty: 5 }, { expiryDate: '2027-03-01', qty: 5 }, { expiryDate: '2026-12-20', qty: 1 }]), '2026-12-09')
    expect(r).toEqual({ state: 'ok', nextExpiry: '2026-12-20' })
  })
})

describe('localDate', () => {
  it('memakai tanggal lokal perangkat, bukan UTC', () => {
    expect(localDate(new Date(2026, 11, 9, 23, 59))).toBe('2026-12-09')
    expect(localDate(new Date(2026, 0, 5, 0, 1))).toBe('2026-01-05')
  })
})
