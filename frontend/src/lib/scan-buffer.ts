/**
 * Pemindai USB bekerja seperti papan ketik yang mengetik sangat cepat lalu menekan Enter.
 * Buffer ini membedakannya dari ketikan manusia lewat jeda antar-tombol.
 */
export class ScanBuffer {
  private buf = ''
  private last = 0
  private maxGapMs: number
  private minLength: number

  constructor(maxGapMs = 50, minLength = 4) {
    this.maxGapMs = maxGapMs
    this.minLength = minLength
  }

  /** Beri satu tombol; mengembalikan kode bila Enter menutup rangkaian cepat yang cukup panjang. */
  push(key: string, timeMs: number): string | null {
    if (key === 'Enter') {
      const code = this.buf
      this.buf = ''
      return code.length >= this.minLength ? code : null
    }
    if (key.length !== 1) return null
    if (timeMs - this.last > this.maxGapMs) this.buf = ''
    this.buf += key
    this.last = timeMs
    return null
  }
}

/** Pasang di window; abaikan tombol yang diketik ke kolom isian (kolom pencarian menangani Enter sendiri). */
export function attachKeyboardScanner(onScan: (code: string) => void, target: Window = window): () => void {
  const buffer = new ScanBuffer()
  const handler = (e: KeyboardEvent) => {
    const el = e.target as HTMLElement | null
    if (el && (el.tagName === 'INPUT' || el.tagName === 'TEXTAREA' || el.tagName === 'SELECT')) return
    const code = buffer.push(e.key, e.timeStamp)
    if (code) onScan(code)
  }
  target.addEventListener('keydown', handler)
  return () => target.removeEventListener('keydown', handler)
}
