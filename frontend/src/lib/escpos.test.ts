import { describe, expect, it } from 'vitest'
import { encodeEscPos, toAscii } from './escpos'

const hex = (b: Uint8Array) => [...b].map((x) => x.toString(16).padStart(2, '0')).join(' ')

describe('toAscii', () => {
  it('membuang aksen dan mengganti yang tak bisa dicetak', () => {
    expect(toAscii('Café Crème')).toBe('Cafe Creme')
    expect(toAscii('Rp 5.000 – “promo”')).toBe('Rp 5.000 - "promo"')
    expect(toAscii('Mie 🍜')).toBe('Mie ?')
    expect(toAscii('tab\there')).toBe('tab?here')
  })
})

describe('encodeEscPos', () => {
  it('byte persis: init, tebal baris pertama, teks, LF, umpan, potong', () => {
    const out = encodeEscPos('AB\nC', { boldFirstLines: 1, feed: 3, cut: true })
    expect(hex(out)).toBe(
      ['1b 40', '1b 45 01', '41 42', '0a', '1b 45 00', '43', '0a', '1b 45 00', '1b 64 03', '1d 56 42 00'].join(' '),
    )
  })
  it('tanpa tebal dan tanpa potong', () => {
    const out = encodeEscPos('X', { boldFirstLines: 0, feed: 0, cut: false })
    expect(hex(out)).toBe('1b 40 58 0a 1b 45 00 1b 64 00')
  })
  it('semua byte teks adalah ASCII cetak atau LF (tidak ada byte >127 yang merusak code page)', () => {
    const out = encodeEscPos('Kopi “Kapal Api” – 1.500\nTotal 🍜', { cut: false })
    const body = [...out].slice(2)
    expect(body.every((b) => b < 0x80)).toBe(true)
  })
  it('struk lengkap diawali init dan diakhiri perintah potong', () => {
    const out = encodeEscPos('Toko\nTotal 7.000')
    expect([...out.slice(0, 2)]).toEqual([0x1b, 0x40])
    expect([...out.slice(-4)]).toEqual([0x1d, 0x56, 0x42, 0x00])
  })
})
