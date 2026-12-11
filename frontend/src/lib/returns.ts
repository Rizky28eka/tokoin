import { ApiError, apiGet } from './api'
import { db, type ReturnLineRecord, type ReturnRecord } from './db'
import { counterFloor, rememberCounter } from './device-counter'
import { allocate, refundAmount } from './refund'
import { currentShift } from './shifts'

export type Condition = 'resellable' | 'damaged'
export type Method = 'cash' | 'qris' | 'kasbon'

export const METHOD_LABEL: Record<Method, string> = { cash: 'Tunai', qris: 'QRIS', kasbon: 'Potong utang kasbon' }

export interface SaleViewLine {
  index: number
  itemId: number
  name: string
  unitId: number
  qty: number
  /** satuan dasar total baris ini (qty × faktor) */
  baseQty: number
  unitPrice: number
  total: number
  /** sudah diretur (server + retur lokal yang belum terkirim) */
  returnedQty: number
}

/** Struk asli yang akan diretur, dari server atau dari perangkat ini. */
export interface SaleView {
  deliveryFee?: number
  id: string
  receiptNo: string
  soldAt: string
  total: number
  windowDays: number
  lines: SaleViewLine[]
  paid: Record<Method, number>
  refunded: Record<Method, number>
  source: 'server' | 'local'
  /** `void`: struk sudah dibatalkan dan tidak bisa diretur */
  status: 'completed' | 'void'
  /** id retur lokal yang sudah diperhitungkan; dipakai mendeteksi retur baru saat menyimpan */
  localReturnIds: string[]
}

interface ServerSale {
  delivery_fee?: number
  id: string
  receipt_no: string
  sold_at: string
  total: number
  status?: 'completed' | 'void'
  window_days: number
  lines: { index: number; item_id: number; name: string; unit_id: number; qty: number; base_qty: number; unit_price: number; total: number; returned_qty: number }[]
  /** server lama belum mengirim `kasbon`: dianggap 0 */
  paid: Partial<Record<Method, number>>
  refunded: Partial<Record<Method, number>>
}

/** Retur lokal yang masih dihitung: yang belum ditolak server. Yang sudah acknowledged ikut server, bukan dihitung dua kali. */
async function localReturns(saleId: string, includeAcknowledged: boolean): Promise<ReturnRecord[]> {
  const all = await db.returns.where('saleId').equals(saleId).toArray()
  const out: ReturnRecord[] = []
  for (const r of all) {
    const st = (await db.outbox.get(r.id))?.status
    if (st === 'rejected') continue
    if (st === 'acknowledged' && !includeAcknowledged) continue
    out.push(r)
  }
  return out
}

function addLocal(view: SaleView, returns: ReturnRecord[]): SaleView {
  for (const r of returns) {
    for (const l of r.lines) view.lines[l.lineIndex].returnedQty += l.qty
    for (const f of r.refunds) view.refunded[f.method] += f.amount
  }
  view.localReturnIds = returns.map((r) => r.id)
  return view
}

async function findLocal(receiptNo: string): Promise<SaleView | null> {
  const sale = await db.sales.where('receiptNo').equals(receiptNo).first()
  if (!sale) return null
  const paid: Record<Method, number> = { cash: 0, qris: 0, kasbon: 0 }
  for (const p of sale.payments) paid[p.method] += p.amount
  const view: SaleView = {
    id: sale.id, receiptNo: sale.receiptNo, soldAt: sale.createdAt, total: sale.total, deliveryFee: sale.deliveryFee ?? 0, windowDays: 7,
    lines: sale.lines.map((l, i) => ({ index: i, itemId: l.itemId, name: l.name, unitId: l.unitId, qty: l.qty, baseQty: l.baseQty, unitPrice: l.unitPrice, total: l.total, returnedQty: 0 })),
    paid, refunded: { cash: 0, qris: 0, kasbon: 0 }, source: 'local', status: sale.status, localReturnIds: [],
  }
  return addLocal(view, await localReturns(sale.id, true))
}

/**
 * Cari struk asli. Server lebih dulu bila bisa (struk dari perangkat lain dan retur di perangkat lain ikut terhitung);
 * tidak ada sinyal atau belum tersinkron: pakai data di perangkat ini. Retur lokal yang belum terkirim selalu ikut dihitung.
 */
export async function findSale(receiptNo: string, windowDays: number, fetchImpl?: typeof fetch): Promise<SaleView | null> {
  const no = receiptNo.trim()
  if (!no) return null
  try {
    const s = await apiGet<ServerSale>(`/sales/lookup?receipt_no=${encodeURIComponent(no)}`, fetchImpl)
    const view: SaleView = {
      id: s.id, receiptNo: s.receipt_no, soldAt: s.sold_at, total: s.total, deliveryFee: s.delivery_fee ?? 0, windowDays: s.window_days,
      lines: s.lines.map((l) => ({ index: l.index, itemId: l.item_id, name: l.name, unitId: l.unit_id, qty: l.qty, baseQty: l.base_qty, unitPrice: l.unit_price, total: l.total, returnedQty: l.returned_qty })),
      paid: { cash: 0, qris: 0, kasbon: 0, ...s.paid }, refunded: { cash: 0, qris: 0, kasbon: 0, ...s.refunded }, source: 'server', status: s.status ?? 'completed', localReturnIds: [],
    }
    return addLocal(view, await localReturns(s.id, false))
  } catch (e) {
    if (e instanceof ApiError && e.status === 401) throw e
    // 404 (belum tersinkron) atau tidak ada jaringan: coba di perangkat ini
  }
  const local = await findLocal(no)
  if (local) local.windowDays = windowDays
  return local
}

export interface Pick {
  index: number
  qty: number
  condition: Condition
}

export interface ReturnPlan {
  lines: ReturnLineRecord[]
  total: number
  /** sisa yang boleh dikembalikan lewat tiap metode (dibayar − sudah dikembalikan) */
  caps: Record<Method, number>
  errors: string[]
}

export function windowOk(view: SaleView, now: Date): string | null {
  const age = now.getTime() - new Date(view.soldAt).getTime()
  if (age < 0) return 'Tanggal perangkat lebih awal dari penjualan. Periksa jam perangkat.'
  if (age > view.windowDays * 24 * 3600 * 1000) return `Melewati batas retur ${view.windowDays} hari sejak penjualan.`
  return null
}

/** Rencana retur: nilai dihitung dengan rumus yang sama dengan server. Fungsi murni. */
export function planReturn(view: SaleView, picks: Pick[], now: Date): ReturnPlan {
  const errors: string[] = []
  if (view.status === 'void') errors.push('Struk ini sudah di-void dan tidak bisa diretur')
  const w = windowOk(view, now)
  if (w) errors.push(w)

  const alloc = allocate(view.lines.map((l) => l.total), view.total - (view.deliveryFee ?? 0)) // ongkos antar tidak dikembalikan
  const lines: ReturnLineRecord[] = []
  const seen = new Set<number>()

  for (const p of picks) {
    if (p.qty === 0) continue
    const line = view.lines[p.index]
    if (!line) {
      errors.push(`Baris ${p.index + 1} tidak ada pada struk`)
      continue
    }
    if (seen.has(p.index)) {
      errors.push(`Baris ${p.index + 1} dipilih dua kali`)
      continue
    }
    seen.add(p.index)
    if (!Number.isInteger(p.qty) || p.qty < 0) {
      errors.push(`${line.name}: jumlah harus bilangan bulat`)
      continue
    }
    const left = line.qty - line.returnedQty
    if (p.qty > left) {
      errors.push(`${line.name}: hanya bisa diretur ${left} lagi`)
      continue
    }
    lines.push({
      lineIndex: line.index, itemId: line.itemId, name: line.name, unitId: line.unitId, qty: p.qty, condition: p.condition,
      baseQty: (line.baseQty / line.qty) * p.qty,
      amount: refundAmount(alloc[p.index], line.qty, line.returnedQty, p.qty),
    })
  }

  const total = lines.reduce((s, l) => s + l.amount, 0)
  const caps = Object.fromEntries((['cash', 'qris', 'kasbon'] as const).map((m) => [m, Math.max(0, (view.paid[m] ?? 0) - (view.refunded[m] ?? 0))])) as Record<Method, number>
  if (lines.length === 0 && errors.length === 0) errors.push('Pilih barang yang diretur')
  return { lines, total, caps, errors }
}

/**
 * Bagi pengembalian dana: `cash` tunai dulu, sisanya QRIS sampai batasnya, lalu potong utang kasbon sampai batasnya.
 * Bila masih tersisa (melebihi semua batas), sisanya ditaruh di QRIS agar pemeriksaan `refundErrors` memperlihatkan galatnya.
 */
export function splitRefunds(total: number, cash: number, caps: Record<Method, number>): { method: Method; amount: number }[] {
  const c = Math.min(Math.max(0, cash), total)
  const rest = total - c
  const qris = Math.min(rest, caps.qris)
  const kasbon = Math.min(rest - qris, caps.kasbon)
  const leftover = rest - qris - kasbon
  return (
    [
      { method: 'cash' as const, amount: c },
      { method: 'qris' as const, amount: qris + leftover },
      { method: 'kasbon' as const, amount: kasbon },
    ] satisfies { method: Method; amount: number }[]
  ).filter((r) => r.amount > 0)
}

/** Pembagian pengembalian dana bawaan: tunai dulu sampai batasnya, lalu QRIS, lalu potong utang kasbon. */
export function defaultRefunds(total: number, caps: Record<Method, number>): { method: Method; amount: number }[] {
  return splitRefunds(total, Math.min(total, caps.cash), caps)
}

export function refundErrors(total: number, refunds: { method: Method; amount: number }[], caps: Record<Method, number>): string[] {
  const errors: string[] = []
  const sum = refunds.reduce((s, r) => s + r.amount, 0)
  if (refunds.some((r) => !Number.isInteger(r.amount) || r.amount <= 0)) errors.push('Jumlah pengembalian harus bilangan bulat lebih dari nol')
  if (sum !== total) errors.push('Jumlah pengembalian dana harus sama dengan total retur')
  for (const m of ['cash', 'qris', 'kasbon'] as const) {
    const amt = refunds.filter((r) => r.method === m).reduce((s, r) => s + r.amount, 0)
    if (amt > caps[m]) errors.push(`Pengembalian lewat ${METHOD_LABEL[m].toLowerCase()} melebihi yang dibayarkan (sisa Rp ${caps[m]})`)
  }
  return errors
}

const pad = (n: number) => String(n).padStart(2, '0')

export function formatReturnNo(deviceCode: string, date: Date, seq: number): string {
  if (!/^[A-Z0-9]{1,8}$/.test(deviceCode)) throw new RangeError(`Kode perangkat tidak valid: ${deviceCode}`)
  return `RTN-${deviceCode}-${date.getFullYear()}${pad(date.getMonth() + 1)}${pad(date.getDate())}-${String(seq).padStart(4, '0')}`
}

export interface SaveReturnInput {
  view: SaleView
  picks: Pick[]
  refunds: { method: Method; amount: number }[]
  cashierId: number
  cashierName: string
  deviceCode: string
  now?: Date
}

/**
 * Simpan retur dan antre sinkron dalam SATU transaksi bersama nomor retur. Syarat: shift terbuka (retur tunai
 * mengurangi laci shift ini), dalam batas hari, jumlah tidak melebihi sisa, dan pengembalian dana lunas persis
 * dalam batas per metode. Bila ada retur lain pada struk ini sejak dimuat: ditolak agar tidak meretur dua kali.
 */
export async function saveReturn(input: SaveReturnInput): Promise<ReturnRecord> {
  const now = input.now ?? new Date()
  const plan = planReturn(input.view, input.picks, now)
  const errors = [...plan.errors, ...(plan.errors.length ? [] : refundErrors(plan.total, input.refunds, plan.caps))]
  if (errors.length) throw new RangeError(errors[0])

  let used: { key: string; seq: number } | null = null
  const saved = await db.transaction('rw', db.returns, db.outbox, db.meta, db.shifts, async () => {
    const shift = await currentShift(input.cashierId)
    if (!shift) throw new RangeError('Shift belum dibuka. Buka shift sebelum memproses retur.')

    const current = (await localReturns(input.view.id, input.view.source === 'local')).map((r) => r.id)
    if (current.some((id) => !input.view.localReturnIds.includes(id))) {
      throw new RangeError('Ada retur lain pada struk ini. Muat ulang struk lalu coba lagi.')
    }

    const ymd = formatReturnNo(input.deviceCode, now, 0).split('-')[2]
    const key = `rseq:${input.deviceCode}:${ymd}`
    const seq = Math.max(Number((await db.meta.get(key))?.value ?? 0), counterFloor(key)) + 1
    await db.meta.put({ key, value: String(seq) })
    used = { key, seq }

    const record: ReturnRecord = {
      id: crypto.randomUUID(), returnNo: formatReturnNo(input.deviceCode, now, seq), saleId: input.view.id, shiftId: shift.id,
      cashierId: input.cashierId, cashierName: input.cashierName, deviceCode: input.deviceCode, createdAt: now.toISOString(),
      lines: plan.lines, refunds: input.refunds, total: plan.total,
    }
    await db.returns.add(record)
    await db.outbox.add({ id: record.id, type: 'return', status: 'queued', attempts: 0, lastError: null, createdAt: record.createdAt, payload: record })
    return record
  })
  const done = used as { key: string; seq: number } | null
  if (done) rememberCounter(done.key, done.seq)
  return saved
}
