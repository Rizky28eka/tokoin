import Dexie from 'dexie'
import { activeDb, TokoinDB, useDb } from './db'
import { createVault, unlockVault, type VaultRecord } from './vault'

const vaultKey = (userId: number) => `tokoin.vault.${userId}`
const dbName = (userId: number) => `tokoin-u${userId}`
const VAULT_PREFIX = 'tokoin.vault.'

export type EnterResult = 'created' | 'unlocked' | 'wrong-pin'

export const hasVault = (userId: number, storage: Storage = localStorage): boolean => storage.getItem(vaultKey(userId)) !== null

async function activate(userId: number, dek: Uint8Array): Promise<void> {
  const next = new TokoinDB(dbName(userId), dek)
  await next.open()
  useDb(next)
}

/**
 * Buka (atau buat, pada masuk pertama) basis data terenkripsi milik pengguna ini dengan PINnya, lalu jadikan aktif.
 * Satu basis data per pengguna: server menolak penjualan yang `cashier_id`-nya bukan pengguna yang masuk, jadi data kasir lain memang
 * tidak boleh tercampur. 'wrong-pin' berarti PIN tidak membuka data lokal yang ada (salah ketik, atau PIN sudah diganti).
 */
export async function enterWithPin(userId: number, pin: string, opts: { iter?: number; storage?: Storage } = {}): Promise<EnterResult> {
  const storage = opts.storage ?? localStorage
  const raw = storage.getItem(vaultKey(userId))
  if (raw) {
    const dek = await unlockVault(pin, JSON.parse(raw) as VaultRecord)
    if (!dek) return 'wrong-pin'
    await activate(userId, dek)
    return 'unlocked'
  }
  const { record, dek } = await createVault(pin, opts.iter)
  await activate(userId, dek)
  storage.setItem(vaultKey(userId), JSON.stringify(record))
  // Basis data bawaan (`tokoin`) dulu menyimpan data TANPA enkripsi. Belum ada perangkat produksi, jadi dibuang agar tidak ada data lama berupa teks biasa
  // yang tertinggal; pada perangkat yang sudah dipakai sungguhan, penjualan yang belum terkirim di sana ikut hilang (lihat catatan U118 di implementasi.md).
  await Dexie.delete('tokoin')
  return 'created'
}

/** Tutup kunci: kembali ke basis data bawaan yang kosong dan tidak terenkripsi. Data pengguna tetap tersimpan terenkripsi di perangkat. */
export function lock(): void {
  useDb(new TokoinDB())
}

/** Lupa PIN / PIN diganti: buang data lokal pengguna ini (yang belum terkirim ikut hilang) dan catatan kuncinya. */
export async function resetLocal(userId: number, storage: Storage = localStorage): Promise<void> {
  lock()
  await Dexie.delete(dbName(userId))
  storage.removeItem(vaultKey(userId))
}

/** Perangkat dicabut: hapus SEMUA data lokal, semua catatan kunci, dan sesi. */
export async function wipeAll(storage: Storage = localStorage): Promise<void> {
  lock()
  const ids = Object.keys(storage).filter((k) => k.startsWith(VAULT_PREFIX)).map((k) => k.slice(VAULT_PREFIX.length))
  for (const id of ids) {
    await Dexie.delete(dbName(Number(id)))
    storage.removeItem(VAULT_PREFIX + id)
  }
  await activeDb().delete()
  useDb(new TokoinDB())
  for (const k of ['tokoin.session', 'tokoin.deviceKey']) storage.removeItem(k)
}
