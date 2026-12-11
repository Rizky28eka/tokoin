// Video Y4M berisi satu barcode EAN-13, dipakai Chrome sebagai kamera palsu (--use-file-for-fake-video-capture).
import { writeFileSync } from 'node:fs'

const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011']
const R = L.map((p) => [...p].map((b) => (b === '1' ? '0' : '1')).join(''))
const G = R.map((p) => [...p].reverse().join(''))
const PARITY = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL']

export function ean13Bits(code: string): string {
  const d = [...code].map(Number)
  const check = (10 - (d.slice(0, 12).reduce((s, n, i) => s + n * (i % 2 ? 3 : 1), 0) % 10)) % 10
  if (d.length !== 13 || check !== d[12]) throw new Error(`EAN-13 tidak sah: ${code}`)
  const left = d.slice(1, 7).map((n, i) => (PARITY[d[0]][i] === 'L' ? L[n] : G[n])).join('')
  return `101${left}01010${d.slice(7).map((n) => R[n]).join('')}101`
}

export function writeBarcodeVideo(path: string, code: string): void {
  const w = 640
  const h = 480
  const bits = ean13Bits(code)
  const module = 4
  const x0 = Math.floor((w - bits.length * module) / 2)
  const y = Buffer.alloc(w * h, 235)
  for (let row = 140; row < 340; row++) for (let i = 0; i < bits.length; i++) if (bits[i] === '1') y.fill(16, row * w + x0 + i * module, row * w + x0 + (i + 1) * module)
  const frame = Buffer.concat([Buffer.from('FRAME\n'), y, Buffer.alloc((w * h) / 2, 128)])
  writeFileSync(path, Buffer.concat([Buffer.from(`YUV4MPEG2 W${w} H${h} F10:1 Ip A1:1 C420jpeg\n`), ...Array<Buffer>(10).fill(frame)]))
}
