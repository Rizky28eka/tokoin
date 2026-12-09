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

export interface PlacedOrder {
  code: string
  total: number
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

export async function placeOrder(
  input: { clientId: string; contact: OrderContact; lines: { public_id: string; unit: string; qty: number }[] },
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
