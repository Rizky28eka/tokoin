import { describe, expect, it } from 'vitest'
import fixture from '../../../docs/contract/refund-vectors.json'
import { allocate, refundAmount } from './refund'

describe('vektor bersama dengan server (docs/contract/refund-vectors.json)', () => {
  for (const c of fixture.cases) {
    it(c.name, () => {
      const alloc = allocate(c.lineTotals, c.saleTotal)
      expect(alloc).toEqual(c.allocations)
      const returned = c.lineTotals.map(() => 0)
      const got = c.steps.map((s) => {
        const a = refundAmount(alloc[s.line], c.qtys[s.line], returned[s.line], s.qty)
        returned[s.line] += s.qty
        return a
      })
      expect(got).toEqual(c.amounts)
    })
  }
})

describe('sifat yang harus selalu benar', () => {
  const rnd = (seed: number) => () => (seed = (seed * 1664525 + 1013904223) % 4294967296) / 4294967296

  it('alokasi selalu berjumlah tepat total struk dan tidak negatif', () => {
    const r = rnd(7)
    for (let n = 0; n < 300; n++) {
      const lines = Array.from({ length: 1 + Math.floor(r() * 5) }, () => Math.floor(r() * 50000))
      const total = Math.max(0, lines.reduce((s, x) => s + x, 0) + Math.floor(r() * 400) - 200)
      const a = allocate(lines, total)
      if (lines.some((x) => x > 0)) expect(a.reduce((s, x) => s + x, 0)).toBe(total)
      expect(a.every((x) => x >= 0)).toBe(true)
    }
  })

  it('retur sampai habis, dengan pecahan jumlah apa pun, berjumlah tepat alokasi baris', () => {
    const r = rnd(11)
    for (let n = 0; n < 300; n++) {
      const qty = 1 + Math.floor(r() * 12)
      const alloc = Math.floor(r() * 100000)
      let before = 0
      let sum = 0
      while (before < qty) {
        const q = 1 + Math.floor(r() * (qty - before))
        const a = refundAmount(alloc, qty, before, q)
        expect(a).toBeGreaterThanOrEqual(0)
        sum += a
        before += q
      }
      expect(sum).toBe(alloc)
    }
  })

  it('hasil retur sekaligus sama dengan retur bertahap', () => {
    for (const [alloc, qty] of [[10000, 3], [999, 7], [1, 5], [123457, 11]] as const) {
      const once = refundAmount(alloc, qty, 0, qty)
      let step = 0
      for (let i = 0; i < qty; i++) step += refundAmount(alloc, qty, i, 1)
      expect(step).toBe(once)
    }
  })
})
