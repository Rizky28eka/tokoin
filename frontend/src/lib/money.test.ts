import { describe, expect, it } from 'vitest'
import { formatRupiah } from './money'

describe('formatRupiah', () => {
  it('groups thousands with dots', () => {
    expect(formatRupiah(12500)).toBe('Rp 12.500')
    expect(formatRupiah(0)).toBe('Rp 0')
    expect(formatRupiah(1234567)).toBe('Rp 1.234.567')
  })
  it('keeps the sign for negative amounts', () => {
    expect(formatRupiah(-5000)).toBe('-Rp 5.000')
  })
  it('rejects non-integer amounts', () => {
    expect(() => formatRupiah(10.5)).toThrow(RangeError)
  })
})
