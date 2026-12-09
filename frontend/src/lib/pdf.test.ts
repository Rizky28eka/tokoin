import { describe, expect, it } from 'vitest'
import { receiptPdf } from './pdf'

const asText = (b: Uint8Array) => Array.from(b, (c) => String.fromCharCode(c)).join('')

describe('receiptPdf', () => {
  const pdf = asText(receiptPdf('Toko Bu Tini\nTOTAL     7.000', 58))

  it('berstruktur PDF: header, trailer, dan startxref', () => {
    expect(pdf.startsWith('%PDF-1.4\n')).toBe(true)
    expect(pdf.trimEnd().endsWith('%%EOF')).toBe(true)
    expect(pdf).toContain('/Type /Catalog')
  })
  it('offset xref menunjuk tepat ke tiap objek', () => {
    const table = pdf.split('xref\n')[1].split('\n').slice(2, 7)
    expect(table).toHaveLength(5)
    table.forEach((row, i) => {
      const off = Number(row.slice(0, 10))
      expect(pdf.slice(off, off + `${i + 1} 0 obj`.length)).toBe(`${i + 1} 0 obj`)
    })
    const start = Number(pdf.match(/startxref\n(\d+)/)![1])
    expect(pdf.slice(start, start + 4)).toBe('xref')
  })
  it('panjang stream sesuai isi', () => {
    const len = Number(pdf.match(/\/Length (\d+)/)![1])
    const body = pdf.match(/>>\nstream\n([\s\S]*?)\nendstream/)![1]
    expect(body.length).toBe(len)
  })
  it('lebar halaman mengikuti kertas 58 mm dan 80 mm', () => {
    const w = (mm: 58 | 80) => Number(asText(receiptPdf('x', mm)).match(/MediaBox \[0 0 (\d+)/)![1])
    expect(w(58)).toBe(164)
    expect(w(80)).toBe(227)
  })
  it('memuat teks struk dan meloloskan tanda kurung/backslash', () => {
    expect(pdf).toContain('(Toko Bu Tini) Tj')
    const tricky = asText(receiptPdf('Diskon (10%) \\ promo', 58))
    expect(tricky).toContain('(Diskon \\(10%\\) \\\\ promo) Tj')
  })
  it('tinggi halaman tumbuh mengikuti jumlah baris', () => {
    const h = (n: number) => Number(asText(receiptPdf(Array(n).fill('x').join('\n'), 58)).match(/MediaBox \[0 0 \d+ (\d+)/)![1])
    expect(h(60)).toBeGreaterThan(h(10))
  })
})
