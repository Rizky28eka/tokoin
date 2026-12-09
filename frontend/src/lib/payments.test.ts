import { describe, expect, it } from 'vitest'
import { qrisAvailable, quickCash, recordsAreConsistent, settle } from './payments'

describe('settle: tunai', () => {
  it('uang pas: lunas tanpa kembalian', () => {
    const r = settle(17500, [{ method: 'cash', amount: 17500 }])
    expect(r).toMatchObject({ valid: true, paid: 17500, remaining: 0, change: 0 })
    expect(r.payments).toEqual([{ method: 'cash', amount: 17500, tendered: 17500, change: 0 }])
  })
  it('uang lebih: yang dihitung sebesar tagihan, sisanya kembalian', () => {
    const r = settle(17500, [{ method: 'cash', amount: 20000 }])
    expect(r.valid).toBe(true)
    expect(r.change).toBe(2500)
    expect(r.payments[0]).toEqual({ method: 'cash', amount: 17500, tendered: 20000, change: 2500 })
  })
  it('uang kurang: belum lunas, sisa dihitung, tidak boleh disimpan', () => {
    const r = settle(17500, [{ method: 'cash', amount: 10000 }])
    expect(r).toMatchObject({ valid: false, remaining: 7500, paid: 10000, change: 0 })
  })
  it('tanpa pembayaran: belum lunas', () => {
    expect(settle(5000, []).valid).toBe(false)
  })
})

describe('settle: QRIS dan pembayaran terpisah', () => {
  it('QRIS pas melunasi', () => {
    expect(settle(8000, [{ method: 'qris', amount: 8000 }])).toMatchObject({ valid: true, change: 0 })
  })
  it('QRIS tidak boleh melebihi sisa (tidak ada kembalian di QRIS)', () => {
    const r = settle(8000, [{ method: 'qris', amount: 9000 }])
    expect(r.valid).toBe(false)
    expect(r.errors[0]).toContain('QRIS tidak boleh melebihi')
    expect(r.payments).toHaveLength(0)
  })
  it('terpisah: QRIS sebagian lalu tunai menutup sisanya, kembalian hanya dari tunai', () => {
    const r = settle(50000, [{ method: 'qris', amount: 30000 }, { method: 'cash', amount: 50000 }])
    expect(r.valid).toBe(true)
    expect(r.payments).toEqual([
      { method: 'qris', amount: 30000 },
      { method: 'cash', amount: 20000, tendered: 50000, change: 30000 },
    ])
    expect(r.change).toBe(30000)
  })
  it('tunai dulu lalu QRIS untuk sisanya', () => {
    const r = settle(50000, [{ method: 'cash', amount: 20000 }, { method: 'qris', amount: 30000 }])
    expect(r.valid).toBe(true)
    expect(r.change).toBe(0)
  })
  it('jumlah yang dihitung selalu persis sama dengan total saat lunas', () => {
    for (const total of [1, 999, 17500, 123456]) {
      const r = settle(total, [{ method: 'qris', amount: Math.floor(total / 3) || 1 }, { method: 'cash', amount: total * 2 }])
      if (r.valid) expect(r.payments.reduce((s, p) => s + p.amount, 0)).toBe(total)
    }
  })
  it('pembayaran setelah lunas ditolak', () => {
    const r = settle(5000, [{ method: 'cash', amount: 5000 }, { method: 'qris', amount: 1000 }])
    expect(r.valid).toBe(false)
    expect(r.errors[0]).toContain('sudah lunas')
  })
})

describe('settle: masukan tidak sah', () => {
  it('menolak nol, negatif, dan pecahan', () => {
    for (const amount of [0, -1000, 1500.5]) {
      const r = settle(5000, [{ method: 'cash', amount }])
      expect(r.valid).toBe(false)
      expect(r.errors).toHaveLength(1)
    }
  })
  it('total tidak sah dilempar', () => {
    expect(() => settle(-1, [])).toThrow(RangeError)
    expect(() => settle(10.5, [])).toThrow(RangeError)
  })
  it('total nol (barang gratis) sah tanpa pembayaran', () => {
    expect(settle(0, [])).toMatchObject({ valid: true, remaining: 0 })
  })
})

describe('recordsAreConsistent', () => {
  it('menerima catatan yang dibuat settle', () => {
    const r = settle(50000, [{ method: 'qris', amount: 30000 }, { method: 'cash', amount: 50000 }])
    expect(recordsAreConsistent(50000, r.payments)).toBe(true)
  })
  it('menolak jumlah tidak sama dengan total', () => {
    expect(recordsAreConsistent(5000, [{ method: 'qris', amount: 4000 }])).toBe(false)
    expect(recordsAreConsistent(5000, [{ method: 'qris', amount: 6000 }])).toBe(false)
  })
  it('menolak tunai dengan kembalian yang tidak cocok atau diterima < dihitung', () => {
    expect(recordsAreConsistent(5000, [{ method: 'cash', amount: 5000, tendered: 10000, change: 4000 }])).toBe(false)
    expect(recordsAreConsistent(5000, [{ method: 'cash', amount: 5000, tendered: 4000, change: -1000 }])).toBe(false)
    expect(recordsAreConsistent(5000, [{ method: 'cash', amount: 5000 }])).toBe(false)
  })
  it('menolak QRIS dengan kembalian dan metode asing', () => {
    expect(recordsAreConsistent(5000, [{ method: 'qris', amount: 5000, tendered: 6000, change: 1000 }])).toBe(false)
    expect(recordsAreConsistent(5000, [{ method: 'transfer' as never, amount: 5000 }])).toBe(false)
  })
  it('kosong hanya sah untuk total nol', () => {
    expect(recordsAreConsistent(0, [])).toBe(true)
    expect(recordsAreConsistent(1, [])).toBe(false)
  })
})

describe('quickCash', () => {
  it('pas dulu, lalu pecahan umum yang naik, tanpa kembar', () => {
    expect(quickCash(17500)).toEqual([17500, 20000, 50000, 100000])
    expect(quickCash(23000)).toEqual([23000, 25000, 30000, 40000, 50000])
    expect(quickCash(20000)).toEqual([20000, 50000, 100000])
  })
  it('selalu paling banyak 5 dan semuanya ≥ tagihan', () => {
    for (const due of [1, 999, 4999, 17500, 99999, 250000]) {
      const q = quickCash(due)
      expect(q.length).toBeLessThanOrEqual(5)
      expect(q.every((v) => v >= due)).toBe(true)
      expect(q[0]).toBe(due)
    }
  })
  it('tagihan nol tidak menawarkan apa pun', () => {
    expect(quickCash(0)).toEqual([])
  })
})

describe('qrisAvailable', () => {
  it('butuh dihidupkan dan gambar tersedia', () => {
    expect(qrisAvailable({ qris_enabled: true, qris_image_url: 'https://x/qris.png' })).toBe(true)
    expect(qrisAvailable({ qris_enabled: true, qris_image_url: null })).toBe(false)
    expect(qrisAvailable({ qris_enabled: false, qris_image_url: 'https://x/qris.png' })).toBe(false)
    expect(qrisAvailable({})).toBe(false)
  })
})

describe('settle: kasbon', () => {
  it('kasbon pas sebesar sisa, tanpa kembalian, boleh dicampur tunai', () => {
    const r = settle(30000, [{ method: 'cash', amount: 5000 }, { method: 'kasbon', amount: 25000 }])
    expect(r.valid).toBe(true)
    expect(r.payments).toEqual([
      { method: 'cash', amount: 5000, tendered: 5000, change: 0 },
      { method: 'kasbon', amount: 25000 },
    ])
    expect(r.change).toBe(0)
  })

  it('kasbon tidak boleh melebihi sisa tagihan dan hanya sekali per penjualan', () => {
    expect(settle(30000, [{ method: 'kasbon', amount: 30001 }]).errors[0]).toContain('Kasbon tidak boleh melebihi')
    const two = settle(30000, [{ method: 'kasbon', amount: 10000 }, { method: 'kasbon', amount: 20000 }])
    expect(two.valid).toBe(false)
    expect(two.errors[0]).toContain('satu kali')
  })

  it('kasbon sebagian belum lunas sampai sisanya dibayar', () => {
    const r = settle(30000, [{ method: 'kasbon', amount: 10000 }])
    expect(r.valid).toBe(false)
    expect(r.remaining).toBe(20000)
  })
})

describe('recordsAreConsistent: kasbon', () => {
  it('menerima kasbon tanpa uang diterima, menolak kasbon dengan kembalian atau dua baris kasbon', () => {
    expect(recordsAreConsistent(30000, [{ method: 'kasbon', amount: 30000 }])).toBe(true)
    expect(recordsAreConsistent(30000, [{ method: 'kasbon', amount: 30000, tendered: 30000, change: 0 }])).toBe(false)
    expect(recordsAreConsistent(30000, [{ method: 'kasbon', amount: 10000 }, { method: 'kasbon', amount: 20000 }])).toBe(false)
  })
})
