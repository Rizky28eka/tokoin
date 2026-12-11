import { describe, expect, it } from 'vitest'
import { countByTab, deltaText, deltaTone, filterOrders, STATUS_LABEL, STATUS_TONE } from './dashboard'
import type { InboxOrder } from './orders-inbox'

const o = (id: number, status: string, name: string, code = `PSN-${id}`): InboxOrder => ({ id, code, status, customer_name: name, customer_phone: '628', total: 1000, lines: 1, created_at: '2026-12-09T03:00:00Z' })
const orders = [o(1, 'new', 'Bu Sari'), o(2, 'confirmed', 'Pak Budi'), o(3, 'ready', 'Bu Sari'), o(4, 'done', 'Mas Joko'), o(5, 'cancelled', 'Bu Tini'), o(6, 'expired', 'Bu Ani')]

describe('tab dan pencarian pesanan', () => {
  it('tab menyaring menurut status; Selesai/Batal memuat done, cancelled, expired', () => {
    expect(filterOrders(orders, 'all', '').length).toBe(6)
    expect(filterOrders(orders, 'new', '').map((x) => x.id)).toEqual([1])
    expect(filterOrders(orders, 'active', '').map((x) => x.id)).toEqual([2, 3])
    expect(filterOrders(orders, 'closed', '').map((x) => x.id)).toEqual([4, 5, 6])
  })
  it('jumlah tiap tab dan penjumlahan semua tab = semua pesanan', () => {
    expect(['new', 'active', 'closed'].reduce((s, t) => s + countByTab(orders, t as 'new'), 0)).toBe(countByTab(orders, 'all'))
  })
  it('cari menurut nama atau kode tanpa membedakan huruf besar/kecil, dan digabung dengan tab', () => {
    expect(filterOrders(orders, 'all', 'sari').map((x) => x.id)).toEqual([1, 3])
    expect(filterOrders(orders, 'active', ' SARI ').map((x) => x.id)).toEqual([3])
    expect(filterOrders(orders, 'all', 'psn-5').map((x) => x.id)).toEqual([5])
    expect(filterOrders(orders, 'all', 'tidak ada')).toEqual([])
  })
  it('setiap status yang dikenal server punya label dan warna', () => {
    for (const s of ['new', 'confirmed', 'ready', 'done', 'cancelled', 'expired']) {
      expect(STATUS_LABEL[s]).toBeTruthy()
      expect(STATUS_TONE[s]).toBeTruthy()
    }
  })
})

describe('chip delta', () => {
  it('teks dan nada', () => {
    expect(deltaText(8.4)).toBe('+8,4%')
    expect(deltaText(-30)).toBe('-30%')
    expect(deltaText(0)).toBe('sama')
    expect(deltaText(null)).toBe('')
    expect([deltaTone(1), deltaTone(-1), deltaTone(0), deltaTone(null)]).toEqual(['up', 'down', 'flat', 'flat'])
  })
})
