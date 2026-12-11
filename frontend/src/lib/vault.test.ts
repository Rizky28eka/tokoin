import { describe, expect, it } from 'vitest'
import { createVault, fromB64, seal, toB64, unlockVault, unseal } from './vault'

const ITER = 1000 // hanya agar tes cepat; produksi memakai PBKDF2_ITERATIONS

describe('brankas kunci', () => {
  it('PIN yang benar membuka kunci data yang sama dengan yang dibuat', async () => {
    const { record, dek } = await createVault('123456', ITER)
    expect(dek).toHaveLength(32)
    expect(await unlockVault('123456', record)).toEqual(dek)
  })

  it('PIN salah, catatan diubah, dan catatan rusak ditolak (null, bukan sampah)', async () => {
    const { record } = await createVault('123456', ITER)
    expect(await unlockVault('654321', record)).toBeNull()
    expect(await unlockVault('', record)).toBeNull()
    const raw = fromB64(record.wrapped)
    raw[30] ^= 1
    expect(await unlockVault('123456', { ...record, wrapped: toB64(raw) })).toBeNull()
    expect(await unlockVault('123456', { ...record, salt: toB64(new Uint8Array(16)) })).toBeNull()
    expect(await unlockVault('123456', { ...record, wrapped: 'bukan-base64!!' })).toBeNull()
  })

  it('setiap brankas punya kunci data dan garam sendiri; catatan tidak memuat PIN maupun kunci', async () => {
    const a = await createVault('123456', ITER)
    const b = await createVault('123456', ITER)
    expect(a.dek).not.toEqual(b.dek)
    expect(a.record.salt).not.toBe(b.record.salt)
    expect(JSON.stringify(a.record)).not.toContain('123456')
    expect(JSON.stringify(a.record)).not.toContain(toB64(a.dek))
  })

  it('seal/unseal bolak-balik untuk struktur apa pun, dengan nonce acak', async () => {
    const { dek } = await createVault('123456', ITER)
    const v = { nama: 'Bu Sari', total: 12500, baris: [{ a: 1 }], kosong: null }
    const s1 = seal(dek, v)
    expect(unseal(dek, s1)).toEqual(v)
    expect(seal(dek, v)).not.toBe(s1)
    expect(s1).not.toContain('Sari')
  })

  it('data yang diubah atau kunci yang salah membuat unseal gagal, bukan mengembalikan data palsu', async () => {
    const { dek } = await createVault('123456', ITER)
    const other = (await createVault('123456', ITER)).dek
    const s = seal(dek, { a: 1 })
    expect(() => unseal(other, s)).toThrow()
    const raw = fromB64(s)
    raw[raw.length - 1] ^= 1
    expect(() => unseal(dek, toB64(raw))).toThrow()
  })
})
