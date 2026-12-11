import { ApiError, apiGet, apiPost } from './api'

export interface InboxOrder {
  id: number
  code: string
  status: string
  customer_name: string
  customer_phone: string
  total: number
  lines: number
  created_at: string
}

export interface OrderDetail {
  id: number
  code: string
  status: string
  customer_name: string
  customer_phone: string
  note: string | null
  total: number
  created_at: string
  fulfillment?: 'pickup' | 'delivery'
  pickup_date?: string | null
  pickup_slot?: string | null
  delivery_zone?: string | null
  delivery_fee?: number
  address?: string | null
  lines: { item_id: number; base_qty: number; name: string; unit: string; qty: number; unit_price: number; line_total: number; short_by: number }[]
  customer_whatsapp_url: string
  /** batas waktu pesanan (menunggu dijawab, atau masa tahan stok) */
  expires_at: string | null
  cancel_reason: string | null
  /** menahan stok saat ini (dikonfirmasi/siap dan belum lewat batas) */
  reserved: boolean
  /** stok fisik kini kurang dari yang dijanjikan (mis. terjual di kasir) */
  has_shortfall: boolean
  duplicate?: boolean
}

export interface Inbox {
  data: InboxOrder[]
  summary: Record<string, number>
}

export function fetchInbox(fetchImpl?: typeof fetch): Promise<Inbox> {
  return apiGet<Inbox>('/orders', fetchImpl)
}

export function fetchOrder(id: number, fetchImpl?: typeof fetch): Promise<OrderDetail> {
  return apiGet<OrderDetail>(`/orders/${id}`, fetchImpl)
}

export const isUnauthorized = (e: unknown): boolean => e instanceof ApiError && e.status === 401

export type OrderAction = 'confirm' | 'ready' | 'cancel'

/** Pesan yang aman untuk Owner: pesan server dipakai (mis. "Stok tidak cukup..."), selain itu penjelasan umum. 401 dilempar ulang. */
function explain(e: unknown): Error {
  if (e instanceof ApiError) {
    if (e.status === 401) return e
    if (e.detail) return new Error(e.detail)
    if (e.status === 403) return new Error('Peran ini tidak boleh mengubah pesanan.')
    return new Error('Server tidak bisa memproses perubahan ini. Coba lagi.')
  }
  return new Error('Tidak ada sinyal. Perubahan status pesanan dicatat langsung di server.')
}

/** Ubah status pesanan. Mengulang aksi yang sama tidak berbahaya (server menjawab `duplicate`). */
export async function changeOrder(id: number, action: OrderAction, reason?: string, fetchImpl?: typeof fetch): Promise<OrderDetail> {
  try {
    return await apiPost<OrderDetail>(`/orders/${id}/${action}`, action === 'cancel' ? { reason } : {}, fetchImpl)
  } catch (e) {
    throw explain(e)
  }
}
