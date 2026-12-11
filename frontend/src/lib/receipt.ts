import type { SaleRecord } from './db'
import { formatRupiah } from './money'

export interface ReceiptShop {
  name: string
  /** alamat/telepon, satu baris per \n */
  header: string
  footer: string
  /** karakter per baris: 58 mm = 32, 80 mm = 48 */
  width: 32 | 48
}

export const widthFor = (mm: number): 32 | 48 => (mm === 80 ? 48 : 32)

const pad = (n: number) => String(n).padStart(2, '0')

export function formatDateTime(iso: string): string {
  const d = new Date(iso)
  return `${pad(d.getDate())}/${pad(d.getMonth() + 1)}/${d.getFullYear()} ${pad(d.getHours())}:${pad(d.getMinutes())}`
}

const num = (n: number) => formatRupiah(n).replace('Rp ', '')

export function wrap(text: string, width: number): string[] {
  const out: string[] = []
  for (const para of text.split('\n')) {
    let line = ''
    for (const word of para.split(/\s+/).filter(Boolean)) {
      let w = word
      while (w.length > width) {
        if (line) {
          out.push(line)
          line = ''
        }
        out.push(w.slice(0, width))
        w = w.slice(width)
      }
      if (!line) line = w
      else if (line.length + 1 + w.length <= width) line += ` ${w}`
      else {
        out.push(line)
        line = w
      }
    }
    out.push(line)
  }
  return out
}

export const center = (text: string, width: number) =>
  wrap(text, width).map((l) => ' '.repeat(Math.max(0, Math.floor((width - l.length) / 2))) + l)

/** Kiri dan kanan dalam satu baris; bila kiri terlalu panjang, kiri dilipat dan kanan ada di baris terakhir. */
export function pair(left: string, right: string, width: number): string[] {
  const room = width - right.length - 1
  if (left.length <= room) return [left + ' '.repeat(width - left.length - right.length) + right]
  const lines = wrap(left, Math.max(8, room))
  const last = lines.pop() ?? ''
  const tail = last.length <= room ? last + ' '.repeat(width - last.length - right.length) + right : null
  return tail ? [...lines, tail] : [...lines, last, ' '.repeat(width - right.length) + right]
}

export interface ReceiptInput {
  sale: SaleRecord
  cashierName: string
  units: Record<number, string>
  shop: ReceiptShop
  /** cetakan ke berapa; > 1 ditandai SALINAN */
  issueNo: number
}

/** Teks struk monospace; dipakai untuk pratinjau, pesan WhatsApp, dan ESC/POS. */
export function renderReceipt({ sale, cashierName, units, shop, issueNo }: ReceiptInput): string {
  const w = shop.width
  const rule = '-'.repeat(w)
  const out: string[] = []

  out.push(...center(shop.name, w))
  if (shop.header.trim()) out.push(...center(shop.header, w))
  if (sale.status === 'void') out.push('', ...center('*** BATAL (VOID) ***', w))
  if (issueNo > 1) out.push('', ...center(`*** SALINAN (cetak ke-${issueNo}) ***`, w))
  out.push(rule)
  out.push(...pair('No', sale.receiptNo, w))
  out.push(...pair('Tanggal', formatDateTime(sale.createdAt), w))
  out.push(...pair('Kasir', cashierName, w))
  // struk kasbon memuat nama pelanggan: ia yang berutang dan perlu bukti
  if (sale.customerName && sale.payments.some((p) => p.method === 'kasbon')) out.push(...pair('Pelanggan', sale.customerName, w))
  out.push(rule)

  for (const l of sale.lines) {
    out.push(...wrap(l.name || `Barang ${l.itemId}`, w))
    out.push(...pair(`  ${l.qty} ${units[l.unitId] ?? 'pcs'} x ${num(l.unitPrice)}`, num(l.subtotal), w))
    if (l.discount > 0) out.push(...pair('  Diskon', `-${num(l.discount)}`, w))
    if ((l.promoDiscount ?? 0) > 0) out.push(...pair('  Promo', `-${num(l.promoDiscount!)}`, w))
  }
  out.push(rule)

  out.push(...pair('Subtotal', num(sale.subtotal), w))
  const disc = sale.lineDiscounts + sale.cartDiscount
  if (disc > 0) out.push(...pair('Diskon', `-${num(disc)}`, w))
  // nama tiap promo ikut tercetak agar pelanggan tahu potongan itu dari mana
  for (const pr of sale.promos ?? []) out.push(...pair(`Promo ${pr.name}`.slice(0, Math.max(8, w - 12)), `-${num(pr.amount)}`, w))
  if ((sale.deliveryFee ?? 0) > 0) out.push(...pair('Ongkos antar', num(sale.deliveryFee!), w))
  // selisih pembulatan selalu baris tersendiri, bukan disembunyikan di total
  if (sale.rounding !== 0) out.push(...pair('Pembulatan', `${sale.rounding < 0 ? '-' : '+'}${num(Math.abs(sale.rounding))}`, w))
  out.push(...pair('TOTAL', num(sale.total), w))
  out.push(rule)

  let change = 0
  for (const p of sale.payments) {
    if (p.method === 'qris') out.push(...pair('QRIS', num(p.amount), w))
    else if (p.method === 'kasbon') out.push(...pair('Kasbon', num(p.amount), w))
    else {
      out.push(...pair('Tunai', num(p.tendered ?? p.amount), w))
      change += p.change ?? 0
    }
  }
  if (change > 0) out.push(...pair('Kembali', num(change), w))

  if (shop.footer.trim()) out.push(rule, ...center(shop.footer, w))
  return out.join('\n')
}

/** Nomor telepon Indonesia → format wa.me (62...). Null bila tidak masuk akal. */
export function normalizePhone(input: string): string | null {
  const digits = input.replace(/[\s\-().+]/g, '')
  if (!/^\d+$/.test(digits)) return null
  let n = digits
  if (n.startsWith('0')) n = `62${n.slice(1)}`
  else if (n.startsWith('8')) n = `62${n}`
  return /^62\d{8,13}$/.test(n) ? n : null
}

/** Tautan WhatsApp dengan pesan sudah tersusun. Pemilik/kasir yang menekan kirim; tidak ada API berbayar. */
export function whatsappLink(phone: string, receiptText: string): string | null {
  const n = normalizePhone(phone)
  return n ? `https://wa.me/${n}?text=${encodeURIComponent(`\`\`\`\n${receiptText}\n\`\`\``)}` : null
}
