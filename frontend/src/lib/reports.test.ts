import { beforeEach, describe, expect, it, vi } from 'vitest'
import { setSession } from './api'
import { textPdf } from './pdf'
import { fetchCsv, fetchReport, formatCell, queryFor, rangePreset, reportPdf, reportText, REPORTS, visibleColumns, type ReportData } from './reports'

const asText = (b: Uint8Array) => Array.from(b, (c) => String.fromCharCode(c)).join('')

beforeEach(() => setSession({ token: 't', deviceKey: 'k' }))

describe('rentang tanggal siap pakai', () => {
  const now = new Date(2026, 11, 9, 15, 0) // Rabu 9 Des 2026
  it('hari ini, 7 hari terakhir (termasuk hari ini), dan bulan berjalan', () => {
    expect(rangePreset('today', now)).toEqual({ from: '2026-12-09', to: '2026-12-09' })
    expect(rangePreset('week', now)).toEqual({ from: '2026-12-03', to: '2026-12-09' })
    expect(rangePreset('month', now)).toEqual({ from: '2026-12-01', to: '2026-12-09' })
  })
  it('7 hari terakhir melewati pergantian bulan dan tahun', () => {
    expect(rangePreset('week', new Date(2027, 0, 3))).toEqual({ from: '2026-12-28', to: '2027-01-03' })
  })
})

describe('query', () => {
  it('laporan berentang membawa from/to dan group; stok mati membawa days; nilai stok tanpa parameter', () => {
    expect(queryFor('sales', { from: '2026-12-01', to: '2026-12-09', group: 'month' })).toBe('?from=2026-12-01&to=2026-12-09&group=month')
    expect(queryFor('items', { from: '2026-12-01', to: '2026-12-09', group: 'month' })).toBe('?from=2026-12-01&to=2026-12-09')
    expect(queryFor('dead-stock', { from: '', to: '', days: 90 })).toBe('?days=90')
    expect(queryFor('stock-value', { from: '', to: '' })).toBe('')
    expect(queryFor('cashiers', { from: 'a', to: 'b' }, 'csv')).toBe('?from=a&to=b&format=csv')
  })
})

describe('format sel', () => {
  it('rupiah, bilangan, ya/tidak, tanggal, dan kosong', () => {
    expect(formatCell(12500, 'rupiah')).toBe('Rp 12.500')
    expect(formatCell(-3500, 'rupiah')).toBe('-Rp 3.500')
    expect(formatCell(1234, 'int')).toBe('1.234')
    expect(formatCell(true, 'bool')).toBe('ya')
    expect(formatCell('2026-12-09 10:00:00', 'date')).toBe('2026-12-09')
    expect(formatCell(null, 'rupiah')).toBe('-')
  })
})

const data: ReportData = {
  rows: [
    { name: 'Mie Goreng', category: 'Makanan', qty_sold: 2, revenue: 7000, stock_qty: 10 },
    { name: 'Teh Botol', category: 'Minuman', qty_sold: 12, revenue: 60000, stock_qty: 3 },
  ],
  totals: { qty_sold: 14, revenue: 67000 },
}

describe('kolom dan teks laporan', () => {
  it('kolom biaya dan margin tidak tampil bila server tidak mengirimnya (Manager)', () => {
    expect(visibleColumns('items', data).map((c) => c.key)).toEqual(['name', 'category', 'qty_sold', 'revenue', 'stock_qty'])
    const owner = { ...data, rows: data.rows.map((r) => ({ ...r, cost: 1, margin: 2, cost_incomplete: false })) }
    expect(visibleColumns('items', owner).map((c) => c.key)).toContain('margin')
  })

  it('tabel teks: judul, header, baris, dan total rata kanan untuk angka', () => {
    const t = reportText('items', data, 'Barang 2026-12-01 s/d 2026-12-09').split('\n')
    expect(t[0]).toBe('Barang 2026-12-01 s/d 2026-12-09')
    expect(t[2]).toContain('Barang')
    expect(t.some((l) => l.startsWith('Mie Goreng') && l.includes('Rp 7.000'))).toBe(true)
    const total = t.find((l) => l.startsWith('TOTAL'))!
    expect(total).toContain('Rp 67.000')
    expect(total.trimEnd().endsWith('3')).toBe(false) // stok tidak punya total
  })

  it('laporan tanpa baris tetap menghasilkan tabel yang sah', () => {
    expect(reportText('sales', { rows: [] }, 'Kosong')).toContain('Tidak ada data')
  })
})

describe('PDF laporan', () => {
  it('berstruktur PDF dengan offset xref yang benar', () => {
    const pdf = asText(reportPdf('items', data, 'Barang'))
    expect(pdf.startsWith('%PDF-1.4\n')).toBe(true)
    const n = Number(pdf.match(/\/Size (\d+)/)![1])
    const table = pdf.split('xref\n')[1].split('\n').slice(2, 1 + n)
    table.forEach((row, i) => {
      const off = Number(row.slice(0, 10))
      expect(pdf.slice(off, off + `${i + 1} 0 obj`.length)).toBe(`${i + 1} 0 obj`)
    })
    expect(pdf).toContain('(Mie Goreng')
  })

  it('banyak baris menjadi beberapa halaman dan jumlahnya sesuai', () => {
    const pdf = asText(textPdf(Array.from({ length: 200 }, (_, i) => `baris ${i}`).join('\n')))
    const pages = Number(pdf.match(/\/Count (\d+)/)![1])
    expect(pages).toBe(Math.ceil(200 / Math.floor((842 - 72) / 10)))
    expect((pdf.match(/\/Type \/Page /g) ?? []).length).toBe(pages)
  })

  it('tabel lebar memakai kertas lanskap, tabel sempit potret', () => {
    const big = 12_345_678
    const wide = { rows: [{ period: '2026-12-09', sales_count: 10, gross: big, discounts: big, promo: big, net: big, returns: big, net_after_returns: big, voids_count: 0 }] }
    expect(asText(reportPdf('sales', wide, 'Penjualan'))).toContain('MediaBox [0 0 842 595]')
    expect(asText(textPdf('pendek'))).toContain('MediaBox [0 0 595 842]')
  })

  it('meloloskan tanda kurung dan karakter non-ASCII', () => {
    expect(asText(textPdf('Diskon (10%) – “promo”'))).toContain('(Diskon \\(10%\\)')
  })
})

describe('akses ke server', () => {
  it('fetchReport memanggil jalur dan query yang benar', async () => {
    const f = vi.fn(async () => new Response(JSON.stringify(data), { status: 200 })) as unknown as typeof fetch
    await fetchReport('items', { from: '2026-12-01', to: '2026-12-09' }, f)
    expect((f as unknown as ReturnType<typeof vi.fn>).mock.calls[0][0]).toBe('/api/reports/items?from=2026-12-01&to=2026-12-09')
  })

  it('fetchCsv mengirim token dan meminta format csv; galat server dilempar', async () => {
    const f = vi.fn(async () => new Response('a,b\n1,2', { status: 200, headers: { 'Content-Type': 'text/csv' } })) as unknown as typeof fetch
    const blob = await fetchCsv('sales', { from: '2026-12-01', to: '2026-12-09' }, f)
    const [url, init] = (f as unknown as ReturnType<typeof vi.fn>).mock.calls[0]
    expect(url).toBe('/api/reports/sales?from=2026-12-01&to=2026-12-09&format=csv')
    expect((init as RequestInit).headers).toMatchObject({ Authorization: 'Bearer t', 'X-Device-Key': 'k' })
    expect(await blob.text()).toBe('a,b\n1,2')
    const bad = vi.fn(async () => new Response('', { status: 403 })) as unknown as typeof fetch
    await expect(fetchCsv('sales', { from: 'a', to: 'b' }, bad)).rejects.toMatchObject({ status: 403 })
  })

  it('hanya laporan nilai stok yang khusus Owner', () => {
    expect(Object.entries(REPORTS).filter(([, d]) => d.ownerOnly).map(([k]) => k)).toEqual(['stock-value'])
  })
})
