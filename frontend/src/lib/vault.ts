/**
 * Brankas kunci untuk data lokal. Kunci data (DEK, 32 byte acak) dibungkus dengan kunci yang diturunkan dari PIN pengguna (PBKDF2-SHA256);
 * tanpa PIN yang benar data di perangkat tidak bisa dibuka. Lupa atau berubahnya PIN = data lokal yang belum terkirim tidak bisa dipulihkan
 * (keputusan README / pertanyaan terbuka 5).
 *
 * Enkripsi data memakai XChaCha20-Poly1305 SINKRON (@noble/ciphers), bukan WebCrypto: transaksi IndexedDB menutup sendiri bila ada jeda
 * asinkron di tengahnya, dan WebCrypto selalu asinkron. WebCrypto hanya dipakai untuk PBKDF2, yang terjadi sekali saat membuka kunci.
 */
import { xchacha20poly1305 } from '@noble/ciphers/chacha.js'

export const PBKDF2_ITERATIONS = 310_000

export interface VaultRecord {
  v: 1
  iter: number
  salt: string
  /** nonce (24 byte) + DEK terenkripsi, base64 */
  wrapped: string
}

const enc = new TextEncoder()
const dec = new TextDecoder()

export function toB64(b: Uint8Array): string {
  let s = ''
  for (let i = 0; i < b.length; i += 0x8000) s += String.fromCharCode(...b.subarray(i, i + 0x8000))
  return btoa(s)
}
export const fromB64 = (s: string): Uint8Array => Uint8Array.from(atob(s), (c) => c.charCodeAt(0))
const rand = (n: number) => crypto.getRandomValues(new Uint8Array(n))

async function kekFrom(pin: string, salt: Uint8Array, iter: number): Promise<Uint8Array> {
  const base = await crypto.subtle.importKey('raw', enc.encode(pin), 'PBKDF2', false, ['deriveBits'])
  return new Uint8Array(await crypto.subtle.deriveBits({ name: 'PBKDF2', hash: 'SHA-256', salt: salt as BufferSource, iterations: iter }, base, 256))
}

function box(key: Uint8Array, plain: Uint8Array): string {
  const nonce = rand(24)
  const ct = xchacha20poly1305(key, nonce).encrypt(plain)
  const out = new Uint8Array(24 + ct.length)
  out.set(nonce)
  out.set(ct, 24)
  return toB64(out)
}
function unbox(key: Uint8Array, sealed: string): Uint8Array {
  const raw = fromB64(sealed)
  return xchacha20poly1305(key, raw.subarray(0, 24)).decrypt(raw.subarray(24)) // melempar bila kunci salah atau data diubah
}

export async function createVault(pin: string, iter = PBKDF2_ITERATIONS): Promise<{ record: VaultRecord; dek: Uint8Array }> {
  const salt = rand(16)
  const dek = rand(32)
  const kek = await kekFrom(pin, salt, iter)
  return { record: { v: 1, iter, salt: toB64(salt), wrapped: box(kek, dek) }, dek }
}

/** DEK bila PIN benar; null bila salah atau catatan rusak. */
export async function unlockVault(pin: string, record: VaultRecord): Promise<Uint8Array | null> {
  try {
    return unbox(await kekFrom(pin, fromB64(record.salt), record.iter), record.wrapped)
  } catch {
    return null
  }
}

export const seal = (dek: Uint8Array, value: unknown): string => box(dek, enc.encode(JSON.stringify(value)))
export const unseal = <T = unknown>(dek: Uint8Array, sealed: string): T => JSON.parse(dec.decode(unbox(dek, sealed))) as T
