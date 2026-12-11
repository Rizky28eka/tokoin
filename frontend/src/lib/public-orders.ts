/**
 * Kirim pesanan pelanggan dari katalog publik. Tanpa login: tidak pernah mengirim token atau kunci perangkat. Hanya barang, satuan,
 * dan jumlah yang dikirim (harga dihitung ulang server). `clientId` HARUS dipakai ulang saat mengulang percobaan yang sama sehingga
 * pesanan tidak tercatat dua kali.
 */

export interface OrderContact {
  name: string
  phone: string
  note: string
  consent: boolean
  /** honeypot: harus kosong; manusia tidak melihat kolomnya */
  website: string
}

export interface Fulfillment {
  mode: 'pickup' | 'delivery'
  /** `YYYY-MM-DD` */
  date: string
  slot: string
  zoneId: number | null
  address: string
}

export interface PlacedOrder {
  code: string
  total: number
  fulfillment?: 'pickup' | 'delivery'
  pickup_date?: string | null
  pickup_slot?: string | null
  delivery_zone?: string | null
  delivery_fee?: number
  address?: string | null
  lines: { name: string; unit: string; qty: number; unit_price: number; line_total: number }[]
  whatsapp_url: string | null
  duplicate: boolean
}

export class OrderError extends Error {
  kind: 'closed' | 'invalid' | 'rate_limited' | 'busy' | 'network' | 'server'

  constructor(kind: OrderError['kind'], message: string) {
    super(message)
    this.kind = kind
  }
}

/** Pemeriksaan di perangkat sebelum mengirim (server tetap memeriksa ulang). Mengembalikan pesan, atau null bila sah. */
export function validateContact(c: OrderContact): string | null {
  if (!c.name.trim()) return 'Isi nama Anda.'
  if (c.name.trim().length > 100) return 'Nama terlalu panjang.'
  const digits = c.phone.replace(/\D/g, '')
  if (digits.length < 9 || digits.length > 15) return 'Isi nomor WhatsApp yang benar, mis. 0812xxxxxxx.'
  if (c.note.length > 200) return 'Catatan terlalu panjang (maksimal 200 huruf).'
  if (!c.consent) return 'Centang persetujuan agar toko boleh memakai nama dan nomor Anda untuk memproses pesanan.'
  return null
}

const ymd = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

/** Tanggal ambil yang boleh dipilih: hari ini sampai 7 hari ke depan (server memeriksa ulang menurut jam toko). */
export function pickupDates(now: Date = new Date()): string[] {
  return Array.from({ length: 8 }, (_, i) => ymd(new Date(now.getFullYear(), now.getMonth(), now.getDate() + i)))
}

/** Jendela yang masih bisa dipilih pada tanggal itu: hari ini hanya yang belum berakhir. */
export function slotsFor(date: string, slots: string[], now: Date = new Date()): string[] {
  if (date !== ymd(now)) return slots
  const hhmm = `${String(now.getHours()).padStart(2, '0')}:${String(now.getMinutes()).padStart(2, '0')}`
  return slots.filter((s) => s.split('-')[1] > hhmm)
}

/** Ongkos untuk ditampilkan; hitungan resmi tetap di server. */
export function deliveryFee(f: Fulfillment, zones: { id: number; fee: number }[]): number {
  return f.mode === 'delivery' ? (zones.find((z) => z.id === f.zoneId)?.fee ?? 0) : 0
}

/** Pemeriksaan cara pengambilan di perangkat (server tetap memeriksa ulang). Pesan, atau null bila sah. */
export function validateFulfillment(f: Fulfillment, shop: { pickup_slots?: string[]; zones?: { id: number }[] }, now: Date = new Date()): string | null {
  if (f.mode === 'delivery') {
    if (!f.zoneId || !(shop.zones ?? []).some((z) => z.id === f.zoneId)) return 'Pilih zona antar.'
    if (f.address.trim().length < 5) return 'Isi alamat antar dengan lengkap.'
    return null
  }
  const slots = shop.pickup_slots ?? []
  if (!slots.length) return null
  if (!f.date || !pickupDates(now).includes(f.date)) return 'Pilih tanggal ambil.'
  if (!slotsFor(f.date, slots, now).includes(f.slot)) return 'Pilih jam ambil yang masih tersedia.'
  return null
}

export async function placeOrder(
  input: { clientId: string; contact: OrderContact; lines: { public_id: string; unit: string; qty: number }[]; fulfillment?: Fulfillment },
  fetchImpl: typeof fetch = fetch,
): Promise<PlacedOrder> {
  let res: Response
  try {
    res = await fetchImpl('/api/public/orders', {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
      credentials: 'omit',
      body: JSON.stringify({
        client_id: input.clientId, name: input.contact.name.trim(), phone: input.contact.phone.trim(), note: input.contact.note.trim(),
        consent: input.contact.consent, website: input.contact.website, lines: input.lines,
        // hanya pilihan pelanggan; ongkos dan total TIDAK dikirim karena dihitung server
        ...(input.fulfillment?.mode === 'delivery'
          ? { fulfillment: 'delivery', zone_id: input.fulfillment.zoneId, address: input.fulfillment.address.trim() }
          : input.fulfillment
            ? { fulfillment: 'pickup', pickup_date: input.fulfillment.date || null, pickup_slot: input.fulfillment.slot || null }
            : {}),
      }),
    })
  } catch {
    throw new OrderError('network', 'Tidak ada koneksi internet. Pesanan belum terkirim; coba lagi.')
  }

  const body = (await res.json().catch(() => null)) as { message?: unknown } | null
  const serverMessage = typeof body?.message === 'string' ? body.message : null
  if (res.status === 404) throw new OrderError('closed', 'Pemesanan online sedang tidak dibuka. Silakan hubungi toko langsung.')
  if (res.status === 422) throw new OrderError('invalid', serverMessage ?? 'Pesanan tidak bisa diproses. Periksa isian dan keranjang Anda.')
  if (res.status === 429) throw new OrderError('rate_limited', 'Terlalu banyak pesanan dari perangkat atau nomor ini. Coba lagi nanti.')
  if (res.status === 503) throw new OrderError('busy', serverMessage ?? 'Toko sedang tidak menerima pesanan baru.')
  if (!res.ok) throw new OrderError('server', 'Pesanan belum bisa dikirim sekarang. Coba lagi nanti.')
  return body as unknown as PlacedOrder
}
