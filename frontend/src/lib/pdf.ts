/**
 * PDF struk satu halaman berisi teks monospace (Courier), lebar mengikuti kertas termal.
 * Ditulis tangan agar tidak menambah dependensi; hanya ASCII.
 */
import { toAscii } from './escpos'

const MM = 72 / 25.4

const esc = (s: string) => s.replace(/\\/g, '\\\\').replace(/\(/g, '\\(').replace(/\)/g, '\\)')

export function receiptPdf(text: string, paperMm: 58 | 80): Uint8Array {
  const lines = text.split('\n').map(toAscii)
  const fontSize = 8
  const lead = 10
  const margin = 8
  const width = Math.round(paperMm * MM)
  const height = Math.max(80, Math.ceil(lines.length * lead + margin * 2))

  const content =
    `BT\n/F1 ${fontSize} Tf\n${lead} TL\n${margin} ${height - margin - fontSize} Td\n` +
    lines.map((l) => `(${esc(l)}) Tj T*`).join('\n') +
    '\nET'

  const objects = [
    '<< /Type /Catalog /Pages 2 0 R >>',
    '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
    `<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ${width} ${height}] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>`,
    `<< /Length ${content.length} >>\nstream\n${content}\nendstream`,
    '<< /Type /Font /Subtype /Type1 /BaseFont /Courier >>',
  ]

  let pdf = '%PDF-1.4\n'
  const offsets: number[] = []
  objects.forEach((o, i) => {
    offsets.push(pdf.length)
    pdf += `${i + 1} 0 obj\n${o}\nendobj\n`
  })
  const xref = pdf.length
  pdf += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n`
  for (const off of offsets) pdf += `${String(off).padStart(10, '0')} 00000 n \n`
  pdf += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R >>\nstartxref\n${xref}\n%%EOF\n`

  // semua karakter ASCII, jadi 1 karakter = 1 byte dan offset di atas benar
  return Uint8Array.from(pdf, (c) => c.charCodeAt(0))
}
