import { ApiError, apiGet } from './api'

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
  lines: { name: string; unit: string; qty: number; unit_price: number; line_total: number }[]
  customer_whatsapp_url: string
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
