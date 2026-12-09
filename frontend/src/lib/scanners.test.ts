import { describe, expect, it } from 'vitest'
import { Debouncer, pickEngine } from './camera-scanner'
import { ScanBuffer } from './scan-buffer'

const type = (buf: ScanBuffer, text: string, start: number, gap: number) => {
  let t = start
  for (const ch of text) {
    buf.push(ch, t)
    t += gap
  }
  return buf.push('Enter', t)
}

describe('ScanBuffer (pemindai USB)', () => {
  it('mengenali rangkaian cepat yang diakhiri Enter', () => {
    expect(type(new ScanBuffer(), '8998866200318', 1000, 8)).toBe('8998866200318')
  })
  it('mengabaikan ketikan manusia yang lambat', () => {
    expect(type(new ScanBuffer(), '8998866200318', 1000, 200)).toBeNull()
  })
  it('mengabaikan rangkaian terlalu pendek', () => {
    expect(type(new ScanBuffer(), '12', 1000, 8)).toBeNull()
  })
  it('sisa ketikan lambat sebelum pemindaian tidak ikut terbawa', () => {
    const b = new ScanBuffer()
    b.push('x', 100)
    b.push('y', 900)
    expect(type(b, '8991234567', 2000, 8)).toBe('8991234567')
  })
  it('dua pemindaian berturutan dikenali terpisah', () => {
    const b = new ScanBuffer()
    expect(type(b, '1111111', 1000, 8)).toBe('1111111')
    expect(type(b, '2222222', 1100, 8)).toBe('2222222')
  })
  it('tombol non-karakter tidak mengacaukan buffer', () => {
    const b = new ScanBuffer()
    b.push('1', 0)
    b.push('Shift', 5)
    b.push('2', 10)
    b.push('3', 15)
    b.push('4', 20)
    expect(b.push('Enter', 25)).toBe('1234')
  })
})

describe('kamera', () => {
  it('memilih mesin asli bila BarcodeDetector ada, ZXing bila tidak', () => {
    expect(pickEngine({ BarcodeDetector: function () {} })).toBe('native')
    expect(pickEngine({})).toBe('zxing')
  })
  it('Debouncer menolak kode sama dalam jendela waktu, menerima kode lain atau setelahnya', () => {
    const d = new Debouncer(1500)
    expect(d.accept('A', 0)).toBe(true)
    expect(d.accept('A', 500)).toBe(false)
    expect(d.accept('B', 600)).toBe(true)
    expect(d.accept('B', 2200)).toBe(true)
  })
})
