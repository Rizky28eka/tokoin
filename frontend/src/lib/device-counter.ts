/**
 * Nomor urut struk dan retur harus unik per PERANGKAT, sedangkan basis data lokal ada per PENGGUNA (terenkripsi). Tanpa catatan tingkat
 * perangkat ini, dua kasir di satu ponsel (atau pengguna yang baru "Lupa PIN") mulai lagi dari 0001 dan penjualannya ditolak server.
 * Hanya berisi angka urut, bukan data penjualan, jadi tidak perlu dienkripsi.
 */
const prefix = 'tokoin.counter.'

export const counterFloor = (key: string, storage: Storage = localStorage): number => Number(storage.getItem(prefix + key) ?? 0) || 0

/** Naikkan catatan dari nomor yang sudah dipakai menurut server (`TKN-K1-20261209-0007`, `RTN-...`). */
export function learnNumbers(numbers: string[], storage: Storage = localStorage): void {
  for (const n of numbers) {
    const m = /^(TKN|RTN)-([A-Z0-9]{1,8})-(\d{8})-(\d+)$/.exec(n)
    if (m) rememberCounter(`${m[1] === 'TKN' ? 'seq' : 'rseq'}:${m[2]}:${m[3]}`, Number(m[4]), storage)
  }
}

/** Panggil SETELAH transaksi tersimpan, agar transaksi yang gagal tidak memakai nomor. */
export function rememberCounter(key: string, seq: number, storage: Storage = localStorage): void {
  if (seq > counterFloor(key, storage)) storage.setItem(prefix + key, String(seq))
}
