import { apiGet } from './api'
import { db, type LocalCustomer } from './db'

interface ApiCustomer {
  id: number
  name: string
  phone: string | null
  is_active: boolean
  balance: number
  credit_limit: number
  overdue: number
  oldest_due: string | null
}

interface CustomersResponse {
  server_time: string
  data: ApiCustomer[]
}

/** Tumpang tindih agar perubahan pada detik yang sama dengan server_time tidak terlewat; upsert idempoten (sama seperti barang). */
export const CUSTOMER_CURSOR_OVERLAP_MS = 5000
const CURSOR_KEY = 'customers_cursor'

export function toLocalCustomer(c: ApiCustomer): LocalCustomer {
  return {
    id: c.id,
    name: c.name,
    nameLower: c.name.toLowerCase(),
    phone: c.phone,
    isActive: c.is_active,
    balance: c.balance,
    creditLimit: c.credit_limit,
    overdue: c.overdue,
    oldestDue: c.oldest_due ?? null,
  }
}

/** Unduh pelanggan yang berubah sejak sinkron terakhir. Jaringan gagal = data lokal tetap utuh. Saldo berubah = pelanggan ikut terunduh. */
export async function pullCustomers(fetchImpl?: typeof fetch): Promise<{ received: number }> {
  const cursor = (await db.meta.get(CURSOR_KEY))?.value
  const query = cursor ? `?updated_since=${encodeURIComponent(cursor)}` : ''
  const res = await apiGet<CustomersResponse>(`/customers${query}`, fetchImpl)

  await db.transaction('rw', db.customers, db.meta, async () => {
    await db.customers.bulkPut((res.data ?? []).map(toLocalCustomer))
    const next = new Date(new Date(res.server_time).getTime() - CUSTOMER_CURSOR_OVERLAP_MS).toISOString()
    await db.meta.put({ key: CURSOR_KEY, value: next })
  })
  return { received: res.data?.length ?? 0 }
}
