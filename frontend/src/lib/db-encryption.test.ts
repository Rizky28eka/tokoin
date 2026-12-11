import 'fake-indexeddb/auto'
import Dexie from 'dexie'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { TokoinDB, type OutboxRow, type SaleRecord } from './db'
import { createVault } from './vault'

let n = 0
let name = ''
let dek: Uint8Array
let enc: TokoinDB

const sale = (i: number, over: Partial<SaleRecord> = {}): SaleRecord => ({
  id: `s${i}`, receiptNo: `TKN-A1-20261209-${String(i).padStart(4, '0')}`, shiftId: 'sh1', createdAt: `2026-12-09T0${i}:00:00.000Z`,
  cashierId: 5, cashierName: 'Sari Rahasia', deviceCode: 'A1', customerGroupId: null, customerName: 'Bu Pelanggan Rahasia',
  lines: [{ itemId: 1, name: 'Mie', unitId: 1, qty: 2, baseQty: 2, unitPrice: 3500, listPrice: 3500, subtotal: 7000, discount: 0, total: 7000 }],
  subtotal: 7000, lineDiscounts: 0, cartDiscount: 0, rounding: 0, total: 7000, payments: [{ method: 'cash', amount: 7000, tendered: 10000, change: 3000 }], status: 'completed', ...over,
})

/** Isi mentah di IndexedDB, dibaca tanpa middleware (apa yang akan dilihat orang yang menyalin penyimpanan peramban). */
async function raw(table: string): Promise<Record<string, unknown>[]> {
  const d = new Dexie(name)
  await d.open()
  const rows = await d.table(table).toArray()
  d.close()
  return rows
}

beforeEach(async () => {
  name = `enc-test-${++n}`
  dek = (await createVault('123456', 1000)).dek
  enc = new TokoinDB(name, dek)
  await enc.open()
})
afterEach(async () => {
  enc.close()
  await Dexie.delete(name)
})

describe('enkripsi data lokal', () => {
  it('data tersimpan terenkripsi di disk, tetapi terbaca normal lewat aplikasi', async () => {
    await enc.sales.add(sale(1))

    const stored = JSON.stringify(await raw('sales'))
    for (const secret of ['Rahasia', 'Sari', 'Mie', '3500', '10000']) expect(stored).not.toContain(secret)
    expect(stored).toContain('__e')
    expect(await enc.sales.get('s1')).toEqual(sale(1))
  })

  it('kolom berindeks tetap bisa dicari, diurutkan, dan dihitung', async () => {
    await enc.sales.bulkAdd([sale(1), sale(2), sale(3, { shiftId: 'sh2' })])

    expect((await enc.sales.where('shiftId').equals('sh1').toArray()).map((s) => s.id)).toEqual(['s1', 's2'])
    expect((await enc.sales.orderBy('createdAt').reverse().toArray()).map((s) => s.id)).toEqual(['s3', 's2', 's1'])
    expect((await enc.sales.where('receiptNo').equals('TKN-A1-20261209-0002').first())?.cashierName).toBe('Sari Rahasia')
    expect(await enc.sales.count()).toBe(3)
    expect((await enc.sales.filter((s) => s.total === 7000).toArray()).length).toBe(3)
    const seen: string[] = []
    await enc.sales.each((s) => seen.push(s.customerName ?? ''))
    expect(seen).toEqual(['Bu Pelanggan Rahasia', 'Bu Pelanggan Rahasia', 'Bu Pelanggan Rahasia'])
  })

  it('nomor struk unik tetap ditegakkan basis data lokal', async () => {
    await enc.sales.add(sale(1))
    await expect(enc.sales.add(sale(2, { receiptNo: sale(1).receiptNo }))).rejects.toThrow()
  })

  it('update, put, delete, dan bulkGet bekerja pada data terenkripsi', async () => {
    await enc.sales.add(sale(1))
    await enc.sales.update('s1', { status: 'void' })
    expect((await enc.sales.get('s1'))?.status).toBe('void')
    expect((await enc.sales.get('s1'))?.customerName).toBe('Bu Pelanggan Rahasia')
    await enc.sales.put(sale(1, { total: 9999 }))
    expect((await enc.sales.bulkGet(['s1', 'x']))[0]?.total).toBe(9999)
    expect((await enc.sales.bulkGet(['s1', 'x']))[1]).toBeUndefined()
    await enc.sales.delete('s1')
    expect(await enc.sales.count()).toBe(0)
  })

  it('transaksi beberapa tabel (seperti finalizeSale) tidak terputus oleh enkripsi', async () => {
    const row: OutboxRow = { id: 's1', type: 'sale', status: 'queued', attempts: 0, lastError: null, createdAt: sale(1).createdAt, payload: sale(1) }
    await enc.transaction('rw', enc.sales, enc.outbox, enc.meta, async () => {
      await enc.sales.add(sale(1))
      await enc.outbox.add(row)
      await enc.meta.put({ key: 'seq:A1:20261209', value: '1' })
      await enc.sales.update('s1', { status: 'void' })
    })
    expect(((await enc.outbox.get('s1'))?.payload as SaleRecord).customerName).toBe('Bu Pelanggan Rahasia')
    expect(JSON.stringify(await raw('outbox'))).not.toContain('Rahasia')
    expect(await enc.outbox.where('status').equals('queued').count()).toBe(1)
  })

  it('transaksi yang gagal membatalkan semuanya', async () => {
    await expect(enc.transaction('rw', enc.sales, async () => {
      await enc.sales.add(sale(1))
      throw new Error('batal')
    })).rejects.toThrow('batal')
    expect(await enc.sales.count()).toBe(0)
  })

  it('nama pelanggan tidak bocor lewat indeks, tetapi daftar tetap terbaca', async () => {
    await enc.customers.add({ id: 1, name: 'Bu Sari Pelanggan', nameLower: 'bu sari pelanggan', phone: '628123456789', isActive: true, balance: 20000, creditLimit: 100000, overdue: 0, oldestDue: null })

    const stored = JSON.stringify(await raw('customers'))
    for (const secret of ['Sari', 'sari', '628123456789', '20000']) expect(stored).not.toContain(secret)
    expect((await enc.customers.toArray())[0].nameLower).toBe('bu sari pelanggan')
  })

  it('daftar barang dan catatan sinkron memang tidak dienkripsi (bukan data pribadi)', async () => {
    await enc.meta.put({ key: 'items_cursor', value: '2026-12-09T00:00:00.000Z' })
    expect(JSON.stringify(await raw('meta'))).toContain('items_cursor')
  })

  it('kunci yang salah tidak bisa membaca; data tetap utuh untuk kunci yang benar', async () => {
    await enc.sales.add(sale(1))
    enc.close()

    const wrong = new TokoinDB(name, (await createVault('123456', 1000)).dek)
    await wrong.open()
    await expect(wrong.sales.get('s1')).rejects.toThrow()
    await expect(wrong.sales.toArray()).rejects.toThrow()
    wrong.close()

    const right = new TokoinDB(name, dek)
    await right.open()
    expect((await right.sales.get('s1'))?.cashierName).toBe('Sari Rahasia')
    right.close()
  })

  it('catatan diubah di disk terdeteksi (autentikasi), bukan dibaca sebagai data palsu', async () => {
    await enc.sales.add(sale(1))
    enc.close()
    const d = new Dexie(name)
    await d.open()
    const [row] = (await d.table('sales').toArray()) as { id: string; __e: string }[]
    const flipped = row.__e.slice(0, -4) + (row.__e.endsWith('AAAA') ? 'BBBB' : 'AAAA')
    await d.table('sales').put({ ...row, __e: flipped })
    d.close()

    enc = new TokoinDB(name, dek)
    await enc.open()
    await expect(enc.sales.get('s1')).rejects.toThrow()
  })
})
