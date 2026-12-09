import { ApiError, apiGet, apiPost } from './api'

export type Bucket = 'current' | 'd1_7' | 'd8_30' | 'd31_plus'

export const BUCKET_LABEL: Record<Bucket, string> = {
  current: 'Lancar',
  d1_7: 'Telat 1-7 hari',
  d8_30: 'Telat 8-30 hari',
  d31_plus: 'Telat lebih dari 30 hari',
}

export const BUCKETS: Bucket[] = ['current', 'd1_7', 'd8_30', 'd31_plus']

export interface ReceivableRow {
  customer_id: number
  name: string
  phone: string | null
  balance: number
  buckets: Record<Bucket, number>
  overdue: number
  days_overdue: number
  last_reminded_at: string | null
  message: string | null
  phone_missing: boolean
  whatsapp_url: string | null
}

export interface ReceivablesReport {
  as_of: string
  totals: {
    buckets: Record<Bucket, number>
    receivable: number
    overdue: number
    customers: number
    overdue_without_phone: number
    store_credit: number
  }
  customers: ReceivableRow[]
}

export function fetchReceivables(fetchImpl?: typeof fetch): Promise<ReceivablesReport> {
  return apiGet<ReceivablesReport>('/receivables', fetchImpl)
}

/** Tandai pengingat sudah dikirim (server tidak bisa melihat WhatsApp; ini hanya penanda agar tidak menagih dua kali). */
export async function markReminded(customerId: number, fetchImpl?: typeof fetch): Promise<void> {
  try {
    await apiPost(`/customers/${customerId}/reminders`, {}, fetchImpl)
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) throw e
    throw new Error(e instanceof ApiError && e.detail ? e.detail : 'Tidak bisa menandai pengingat. Periksa sinyal.')
  }
}

/**
 * Hanya tautan WhatsApp wa.me yang dibuka dari data server. Apa pun yang lain (mis. skema lain atau domain lain) ditolak,
 * sehingga data pelanggan atau pesan yang aneh tidak bisa membuat kasir membuka alamat sembarangan.
 */
export function safeWhatsappUrl(url: string | null): string | null {
  if (!url) return null
  try {
    const u = new URL(url)
    return u.protocol === 'https:' && u.hostname === 'wa.me' && /^\/62\d{8,13}$/.test(u.pathname) ? u.toString() : null
  } catch {
    return null
  }
}
