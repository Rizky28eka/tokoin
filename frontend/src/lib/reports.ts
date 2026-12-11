import { ApiError, apiGet, getSession } from './api'
import { formatRupiah } from './money'
import { textPdf } from './pdf'

export type ReportKind = 'sales' | 'items' | 'cashiers' | 'dead-stock' | 'stock-value'
type Fmt = 'text' | 'int' | 'rupiah' | 'bool' | 'date'
export interface Column {
  key: string
  label: string
  fmt: Fmt
}

export interface ReportData {
  rows: Record<string, unknown>[]
  totals?: Record<string, unknown>
  payments?: Record<string, number>
  by_category?: Record<string, unknown>[]
}

export interface ReportDef {
  title: string
  path: string
  /** hanya Owner: biaya dan nilai stok tidak boleh dilihat peran lain */
  ownerOnly: boolean
  /** butuh rentang tanggal (selain stok mati dan nilai stok) */
  ranged: boolean
  columns: Column[]
}

const C = (key: string, label: string, fmt: Fmt = 'text'): Column => ({ key, label, fmt })

/** Kolom yang tidak ada di jawaban server (mis. biaya untuk Manager) otomatis tidak tampil. */
export const REPORTS: Record<ReportKind, ReportDef> = {
  sales: {
    title: 'Penjualan', path: '/reports/sales', ownerOnly: false, ranged: true,
    columns: [C('period', 'Periode'), C('sales_count', 'Struk', 'int'), C('gross', 'Kotor', 'rupiah'), C('discounts', 'Diskon', 'rupiah'), C('promo', 'Promo', 'rupiah'),
      C('net', 'Bersih', 'rupiah'), C('returns', 'Retur', 'rupiah'), C('net_after_returns', 'Setelah retur', 'rupiah'), C('voids_count', 'Batal', 'int')],
  },
  items: {
    title: 'Barang', path: '/reports/items', ownerOnly: false, ranged: true,
    columns: [C('name', 'Barang'), C('category', 'Kategori'), C('qty_sold', 'Terjual', 'int'), C('revenue', 'Omzet', 'rupiah'), C('cost', 'Biaya', 'rupiah'),
      C('margin', 'Margin', 'rupiah'), C('stock_qty', 'Stok', 'int'), C('cost_incomplete', 'Biaya tak lengkap', 'bool')],
  },
  cashiers: {
    title: 'Kasir', path: '/reports/cashiers', ownerOnly: false, ranged: true,
    columns: [C('cashier', 'Kasir'), C('sales_count', 'Struk', 'int'), C('net', 'Bersih', 'rupiah'), C('voids_count', 'Batal', 'int'), C('returns_count', 'Retur', 'int'),
      C('shifts_closed', 'Shift', 'int'), C('variance', 'Selisih kas', 'rupiah'), C('shifts_with_variance', 'Shift selisih', 'int')],
  },
  'dead-stock': {
    title: 'Stok mati', path: '/reports/dead-stock', ownerOnly: false, ranged: false,
    columns: [C('name', 'Barang'), C('stock_qty', 'Stok', 'int'), C('value', 'Nilai', 'rupiah'), C('last_sold_at', 'Terakhir terjual', 'date')],
  },
  'stock-value': {
    title: 'Nilai stok', path: '/reports/stock-value', ownerOnly: true, ranged: false,
    columns: [C('category', 'Kategori'), C('items', 'Barang', 'int'), C('qty', 'Stok', 'int'), C('value', 'Nilai', 'rupiah')],
  },
}

export interface RangeParams {
  from: string
  to: string
  group?: 'day' | 'month'
  days?: number
}

const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

/** Rentang siap pakai menurut jam perangkat. */
export function rangePreset(kind: 'today' | 'week' | 'month', now: Date = new Date()): { from: string; to: string } {
  const to = ymd(now)
  if (kind === 'today') return { from: to, to }
  if (kind === 'week') return { from: ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 6)), to }
  return { from: ymd(new Date(now.getFullYear(), now.getMonth(), 1)), to }
}

export function queryFor(kind: ReportKind, p: RangeParams, format?: 'csv'): string {
  const q = new URLSearchParams()
  if (REPORTS[kind].ranged) {
    q.set('from', p.from)
    q.set('to', p.to)
    if (kind === 'sales' && p.group) q.set('group', p.group)
  } else if (kind === 'dead-stock' && p.days) q.set('days', String(p.days))
  if (format) q.set('format', format)
  const s = q.toString()
  return s ? `?${s}` : ''
}

export function fetchReport(kind: ReportKind, p: RangeParams, fetchImpl?: typeof fetch): Promise<ReportData> {
  return apiGet<ReportData>(`${REPORTS[kind].path}${queryFor(kind, p)}`, fetchImpl)
}

/** Unduh CSV dari server (butuh header autentikasi, jadi tidak bisa berupa tautan biasa). */
export async function fetchCsv(kind: ReportKind, p: RangeParams, fetchImpl: typeof fetch = fetch): Promise<Blob> {
  const s = getSession()
  if (!s) throw new ApiError(401, 'Belum masuk')
  const res = await fetchImpl(`/api${REPORTS[kind].path}${queryFor(kind, p, 'csv')}`, {
    headers: { Accept: 'text/csv', Authorization: `Bearer ${s.token}`, 'X-Device-Key': s.deviceKey },
  })
  if (!res.ok) throw new ApiError(res.status, `Permintaan gagal (${res.status})`)
  return await res.blob()
}

export function formatCell(v: unknown, fmt: Fmt): string {
  if (v === null || v === undefined || v === '') return '-'
  switch (fmt) {
    case 'rupiah': return formatRupiah(Number(v))
    case 'int': return Number(v).toLocaleString('id-ID')
    case 'bool': return v ? 'ya' : 'tidak'
    case 'date': return String(v).slice(0, 10)
    default: return String(v)
  }
}

/** Kolom yang benar-benar ada di data (server menghilangkan kolom biaya untuk peran tanpa hak). */
export function visibleColumns(kind: ReportKind, data: ReportData): Column[] {
  const first = data.rows[0] ?? data.totals ?? {}
  return REPORTS[kind].columns.filter((c) => c.key in first)
}

/** Tabel teks monospace untuk PDF: kolom kiri untuk teks, rata kanan untuk angka. */
export function reportText(kind: ReportKind, data: ReportData, title: string): string {
  if (data.rows.length === 0) return `${title}\n${'-'.repeat(Math.max(10, title.length))}\nTidak ada data pada rentang ini.`
  const cols = visibleColumns(kind, data)
  const body = data.rows.map((r) => cols.map((c) => formatCell(r[c.key], c.fmt)))
  const totals = data.totals && cols.some((c) => c.key in data.totals!) ? [cols.map((c, i) => (i === 0 ? 'TOTAL' : c.key in data.totals! ? formatCell(data.totals![c.key], c.fmt) : ''))] : []
  const all = [cols.map((c) => c.label), ...body, ...totals]
  const widths = cols.map((_, i) => Math.min(30, Math.max(...all.map((r) => r[i].length))))
  const line = (r: string[]) =>
    r.map((cell, i) => (cols[i].fmt === 'text' || cols[i].fmt === 'date' ? cell.slice(0, widths[i]).padEnd(widths[i]) : cell.slice(0, widths[i]).padStart(widths[i]))).join('  ').trimEnd()
  const rule = '-'.repeat(widths.reduce((s, w) => s + w, 0) + 2 * (cols.length - 1))
  return [title, rule, line(all[0]), rule, ...body.map(line), ...(totals.length ? [rule, line(totals[0])] : []), rule].join('\n')
}

export function reportPdf(kind: ReportKind, data: ReportData, title: string): Uint8Array {
  const text = reportText(kind, data, title)
  const width = Math.max(...text.split('\n').map((l) => l.length))
  return textPdf(text, width > 95) // A4 potret memuat ~95 kolom Courier 8pt; lebih lebar pakai lanskap
}
