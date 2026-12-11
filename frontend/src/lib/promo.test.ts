import { describe, expect, it } from 'vitest'
import fixture from '../../../docs/contract/promo-vectors.json'
import { evaluatePromos, isActiveAt, localTimeOf, type Promo, type PromoLine } from './promo'

describe('vektor bersama dengan server (docs/contract/promo-vectors.json)', () => {
  for (const c of fixture.cases) {
    it(c.name, () => {
      const got = evaluatePromos(c.lines as PromoLine[], c.promos as Promo[], c.at)
      expect(got.lineAmounts).toEqual(c.expect.lineAmounts)
      expect(got.cartAmount).toBe(c.expect.cartAmount)
      expect(got.applied).toEqual(c.expect.applied)
    })
  }
})

describe('waktu lokal', () => {
  it('menurunkan tanggal, hari, dan menit dari jam perangkat', () => {
    const t = localTimeOf(new Date(2026, 11, 9, 15, 30))
    expect(t).toEqual({ date: '2026-12-09', dow: 3, minutes: 930 })
  })
  it('promo tanpa batas waktu selalu berlaku', () => {
    const p = fixture.cases[0].promos[0] as Promo
    expect(isActiveAt(p, { date: '2030-01-01', dow: 0, minutes: 0 })).toBe(true)
  })
})
