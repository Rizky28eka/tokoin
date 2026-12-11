import { apiGet } from './api'
import type { InboxOrder } from './orders-inbox'

export interface Card {
  key: string
  label: string
  value: number
  fmt: 'rupiah' | 'int'
  /** persen dibanding kemarin; kosong bila tidak ada pembanding */
  delta: number | null
  caption: string
}

export interface Overview {
  date: string
  cards: Card[]
  top_items: { name: string; qty_sold: number; revenue: number }[]
  payments: Record<string, number>
  new_orders: number
}

export interface DaySummary {
  text: string
  whatsapp_url: string | null
}

export const fetchOverview = (fetchImpl?: typeof fetch) => apiGet<Overview>('/reports/overview', fetchImpl)
export const fetchDaySummary = (fetchImpl?: typeof fetch) => apiGet<DaySummary>('/reports/day-summary', fetchImpl)

export const ORDER_TABS = [
  { key: 'all', label: 'Semua', statuses: null },
  { key: 'new', label: 'Baru', statuses: ['new'] },
  { key: 'active', label: 'Diproses', statuses: ['confirmed', 'ready'] },
  { key: 'closed', label: 'Selesai/Batal', statuses: ['done', 'cancelled', 'expired'] },
] as const
export type OrderTab = (typeof ORDER_TABS)[number]['key']

export const STATUS_LABEL: Record<string, string> = { new: 'Baru', confirmed: 'Dikonfirmasi', ready: 'Siap diambil', done: 'Selesai', cancelled: 'Dibatalkan', expired: 'Kedaluwarsa' }
/** Warna chip status (kelas CSS), mengikuti referensi: hijau = lancar, kuning = perlu tindakan, merah = batal. */
export const STATUS_TONE: Record<string, 'ok' | 'wait' | 'bad'> = { new: 'wait', confirmed: 'ok', ready: 'ok', done: 'ok', cancelled: 'bad', expired: 'bad' }

/** Saring menurut tab dan kata kunci (nama atau kode pesanan), tanpa membedakan huruf besar/kecil. */
export function filterOrders(orders: InboxOrder[], tab: OrderTab, query: string): InboxOrder[] {
  const statuses = ORDER_TABS.find((t) => t.key === tab)?.statuses ?? null
  const q = query.trim().toLowerCase()
  return orders.filter((o) => (!statuses || (statuses as readonly string[]).includes(o.status)) && (!q || o.customer_name.toLowerCase().includes(q) || o.code.toLowerCase().includes(q)))
}

export const countByTab = (orders: InboxOrder[], tab: OrderTab) => filterOrders(orders, tab, '').length

/** Teks delta untuk chip: "+8,4%" / "-3%" / "sama"; kosong bila tidak ada pembanding. */
export function deltaText(d: number | null): string {
  if (d === null) return ''
  if (d === 0) return 'sama'
  return `${d > 0 ? '+' : ''}${String(d).replace('.', ',')}%`
}
export const deltaTone = (d: number | null): 'up' | 'down' | 'flat' => (d === null || d === 0 ? 'flat' : d > 0 ? 'up' : 'down')
