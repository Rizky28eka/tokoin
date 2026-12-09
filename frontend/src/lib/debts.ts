import { ApiError, apiGet, apiPost } from './api'

export interface OpenItem {
  ref: string
  type: string
  /** `YYYY-MM-DD` */
  due_date: string
  open: number
}

export interface OpenItems {
  balance: number
  store_credit: number
  items: OpenItem[]
}

export interface DebtPayment {
  clientId: string
  customerId: number
  amount: number
  method: 'cash' | 'qris'
  /** kelebihan di atas utang disimpan sebagai kredit toko (harus eksplisit) */
  keepCredit?: boolean
}

export interface DebtPaymentResult {
  balance: number
  applied: number
  storeCreditAdded: number
  duplicate: boolean
}

export function fetchOpenItems(customerId: number, fetchImpl?: typeof fetch): Promise<OpenItems> {
  return apiGet<OpenItems>(`/customers/${customerId}/open-items`, fetchImpl)
}

/** Pesan untuk kasir: pesan server bila ada (mis. "Buka shift dulu"), selain itu penjelasan umum. 401 dilempar ulang (perangkat dicabut). */
function explain(e: unknown): Error {
  if (e instanceof ApiError) {
    if (e.status === 401) return e
    if (e.detail) return new Error(e.detail)
    if (e.status === 403) return new Error('Peran ini tidak boleh mencatat pembayaran utang.')
    return new Error('Server tidak bisa menyelesaikan pembayaran. Coba lagi.')
  }
  return new Error('Tidak ada sinyal. Pembayaran utang dicatat langsung di server, jadi butuh internet.')
}

/**
 * Catat pembayaran utang di server (online saja: tunai masuk laci shift yang sudah dikenal server). `clientId` HARUS dipakai ulang
 * saat mengulang percobaan yang sama sehingga pembayaran tidak tercatat dua kali.
 */
export async function payDebt(p: DebtPayment, fetchImpl?: typeof fetch): Promise<DebtPaymentResult> {
  if (!Number.isInteger(p.amount) || p.amount <= 0) throw new Error('Jumlah harus bilangan bulat lebih dari nol.')
  try {
    const r = await apiPost<{ balance: number; applied: number | null; store_credit_added: number | null; duplicate: boolean }>(
      `/customers/${p.customerId}/payments`,
      { client_id: p.clientId, amount: p.amount, method: p.method, keep_credit: p.keepCredit === true },
      fetchImpl,
    )
    return { balance: r.balance, applied: r.applied ?? 0, storeCreditAdded: r.store_credit_added ?? 0, duplicate: r.duplicate }
  } catch (e) {
    throw explain(e)
  }
}
