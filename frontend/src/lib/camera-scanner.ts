const FORMATS = ['ean_13', 'ean_8', 'upc_a', 'upc_e', 'code_128', 'code_39']

export type Engine = 'native' | 'zxing'

export function pickEngine(win: { BarcodeDetector?: unknown } = window as never): Engine {
  return typeof win.BarcodeDetector === 'function' ? 'native' : 'zxing'
}

/** Abaikan kode yang sama bila terbaca berulang dalam waktu singkat (kamera membaca banyak kali per detik). */
export class Debouncer {
  private lastCode = ''
  private lastAt = -Infinity
  private windowMs: number

  constructor(windowMs = 1500) {
    this.windowMs = windowMs
  }

  accept(code: string, nowMs: number): boolean {
    if (code === this.lastCode && nowMs - this.lastAt < this.windowMs) return false
    this.lastCode = code
    this.lastAt = nowMs
    return true
  }
}

interface DetectorLike {
  detect(source: HTMLVideoElement): Promise<{ rawValue: string }[]>
}

/** Mulai memindai dari kamera belakang ke elemen video. Mengembalikan fungsi berhenti. */
export async function startCameraScan(video: HTMLVideoElement, onCode: (code: string) => void): Promise<() => void> {
  const debounce = new Debouncer()
  const emit = (code: string) => {
    if (debounce.accept(code, Date.now())) onCode(code)
  }

  if (pickEngine() === 'native') {
    const Detector = (window as unknown as { BarcodeDetector: new (o: { formats: string[] }) => DetectorLike }).BarcodeDetector
    const detector = new Detector({ formats: FORMATS })
    const stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' }, audio: false })
    video.srcObject = stream
    await video.play()
    let running = true
    const tick = async () => {
      if (!running) return
      try {
        for (const c of await detector.detect(video)) emit(c.rawValue)
      } catch {
        /* bingkai yang belum siap: coba lagi */
      }
      setTimeout(tick, 150)
    }
    void tick()
    return () => {
      running = false
      stream.getTracks().forEach((t) => t.stop())
      video.srcObject = null
    }
  }

  const { BrowserMultiFormatReader } = await import('@zxing/browser')
  const reader = new BrowserMultiFormatReader()
  const controls = await reader.decodeFromVideoDevice(undefined, video, (result) => {
    if (result) emit(result.getText())
  })
  return () => controls.stop()
}
