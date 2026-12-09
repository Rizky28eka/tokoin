import 'fake-indexeddb/auto'
import { beforeEach, describe, expect, it } from 'vitest'
import { db } from './db'
import { issueCount, markIssued, nextIssueNo } from './receipt-log'

beforeEach(async () => {
  await db.receiptLog.clear()
})

describe('receipt-log', () => {
  it('belum pernah diberikan: berikutnya adalah asli (1)', async () => {
    expect(await issueCount('s1')).toBe(0)
    expect(await nextIssueNo('s1')).toBe(1)
  })
  it('setelah berhasil diberikan, berikutnya ditandai salinan (2, 3, ...)', async () => {
    expect(await markIssued('s1')).toBe(1)
    expect(await nextIssueNo('s1')).toBe(2)
    expect(await markIssued('s1')).toBe(2)
    expect(await nextIssueNo('s1')).toBe(3)
  })
  it('penjualan berbeda dihitung terpisah', async () => {
    await markIssued('s1')
    expect(await nextIssueNo('s2')).toBe(1)
  })
  it('pemberian serentak tidak menghasilkan nomor kembar', async () => {
    const r = await Promise.all(Array.from({ length: 10 }, () => markIssued('s1')))
    expect(new Set(r).size).toBe(10)
    expect(Math.max(...r)).toBe(10)
  })
})
