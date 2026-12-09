/** Encoder ESC/POS untuk printer termal 58/80 mm. Teks diubah ke ASCII agar aman di code page bawaan printer. */

const ESC = 0x1b
const GS = 0x1d
const LF = 0x0a

/** Buang aksen dan ganti karakter non-ASCII yang tidak bisa dicetak dengan '?'. */
export function toAscii(s: string): string {
  return s
    .normalize('NFD')
    .replace(/[̀-ͯ]/g, '')
    .replace(/[‘’]/g, "'")
    .replace(/[“”]/g, '"')
    .replace(/[–—]/g, '-')
    .replace(/[^\x20-\x7e]/gu, '?') // /u: emoji (dua unit UTF-16) menjadi satu '?'
}

export interface EscPosOptions {
  /** jumlah baris pertama yang dicetak tebal (nama toko) */
  boldFirstLines?: number
  /** baris kosong sebelum potong */
  feed?: number
  cut?: boolean
}

export function encodeEscPos(text: string, { boldFirstLines = 1, feed = 3, cut = true }: EscPosOptions = {}): Uint8Array {
  const bytes: number[] = [ESC, 0x40] // inisialisasi printer
  text.split('\n').forEach((line, i) => {
    if (i === 0 && boldFirstLines > 0) bytes.push(ESC, 0x45, 1)
    if (boldFirstLines > 0 && i === boldFirstLines) bytes.push(ESC, 0x45, 0)
    for (const ch of toAscii(line)) bytes.push(ch.charCodeAt(0))
    bytes.push(LF)
  })
  bytes.push(ESC, 0x45, 0) // pastikan tebal mati
  bytes.push(ESC, 0x64, feed) // umpan kertas
  if (cut) bytes.push(GS, 0x56, 0x42, 0x00) // potong sebagian
  return Uint8Array.from(bytes)
}
