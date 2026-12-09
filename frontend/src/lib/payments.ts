/**
 * Penyelesaian pembayaran: fungsi murni, uang bilangan bulat rupiah.
 *
 * Tunai: `amount` yang dimasukkan kasir adalah uang yang DITERIMA; yang dihitung untuk penjualan
 * hanya sebesar sisa tagihan, selebihnya menjadi kembalian. QRIS dan kasbon: jumlahnya pas dan tidak boleh
 * melebihi sisa tagihan (tidak ada kembalian). Kasbon hanya satu baris per penjualan dan butuh pelanggan (diperiksa penyimpan penjualan
 * dan server); batas dan persetujuannya ada di lib/credit.ts.
 */

export type PayMethod = 'cash' | 'qris' | 'kasbon'

export interface PaymentInput {
  method: PayMethod
  amount: number
}

export interface PaymentRecord {
  method: PayMethod
  /** yang dihitung untuk penjualan ini */
  amount: number
  /** tunai: uang yang diterima */
  tendered?: number
  /** tunai: kembalian = diterima − dihitung */
  change?: number
}

export interface Settlement {
  payments: PaymentRecord[]
  paid: number
  remaining: number
  change: number
  errors: string[]
  /** lunas dan tanpa galat: boleh disimpan */
  valid: boolean
}

export function settle(total: number, inputs: PaymentInput[]): Settlement {
  if (!Number.isInteger(total) || total < 0) throw new RangeError(`Total harus bilangan bulat ≥ 0, dapat ${total}`)

  const errors: string[] = []
  const payments: PaymentRecord[] = []
  let remaining = total

  inputs.forEach((p, i) => {
    const n = i + 1
    if (!Number.isInteger(p.amount) || p.amount <= 0) {
      errors.push(`Pembayaran ${n}: jumlah harus bilangan bulat lebih dari nol`)
      return
    }
    if (remaining === 0) {
      errors.push(`Pembayaran ${n}: tagihan sudah lunas`)
      return
    }
    if (p.method === 'qris' || p.method === 'kasbon') {
      const name = p.method === 'qris' ? 'QRIS' : 'Kasbon'
      if (p.method === 'kasbon' && payments.some((x) => x.method === 'kasbon')) {
        errors.push(`Pembayaran ${n}: kasbon hanya boleh satu kali per penjualan`)
        return
      }
      if (p.amount > remaining) {
        errors.push(`Pembayaran ${n}: ${name} tidak boleh melebihi sisa tagihan`)
        return
      }
      payments.push({ method: p.method, amount: p.amount })
      remaining -= p.amount
    } else {
      const applied = Math.min(p.amount, remaining)
      payments.push({ method: 'cash', amount: applied, tendered: p.amount, change: p.amount - applied })
      remaining -= applied
    }
  })

  const change = payments.reduce((s, p) => s + (p.change ?? 0), 0)
  return {
    payments,
    paid: total - remaining,
    remaining,
    change,
    errors,
    valid: errors.length === 0 && remaining === 0 && (payments.length > 0 || total === 0),
  }
}

/** Pemeriksaan ulang catatan pembayaran yang akan disimpan (dipakai penyimpan penjualan dan server). */
export function recordsAreConsistent(total: number, payments: PaymentRecord[]): boolean {
  if (payments.length === 0) return total === 0
  let sum = 0
  if (payments.filter((p) => p.method === 'kasbon').length > 1) return false
  for (const p of payments) {
    if (!Number.isInteger(p.amount) || p.amount <= 0) return false
    if (p.method === 'qris' || p.method === 'kasbon') {
      if (p.tendered !== undefined || p.change !== undefined) return false
    } else if (p.method === 'cash') {
      if (p.tendered === undefined || p.change === undefined) return false
      if (!Number.isInteger(p.tendered) || p.tendered < p.amount || p.change !== p.tendered - p.amount) return false
    } else return false
    sum += p.amount
  }
  return sum === total
}

const STEPS = [5000, 10000, 20000, 50000, 100000]

/** Tombol uang tunai cepat: pas, lalu pembulatan ke atas ke pecahan umum (naik, tanpa kembar). */
export function quickCash(due: number): number[] {
  if (due <= 0) return []
  const out = new Set<number>([due])
  for (const step of STEPS) out.add(Math.ceil(due / step) * step)
  return [...out].sort((a, b) => a - b).slice(0, 5)
}

export interface QrisSettings {
  qris_enabled?: boolean
  qris_image_url?: string | null
}

/** Adaptor QRIS statis: dimatikan lewat pengaturan, dan hanya ditawarkan bila gambar QRIS toko tersedia. */
export function qrisAvailable(s: QrisSettings): boolean {
  return s.qris_enabled === true && !!s.qris_image_url
}
