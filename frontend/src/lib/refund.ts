/**
 * Hitungan nilai refund. HARUS identik dengan backend/app/Support/Refund.php; keduanya diuji dengan berkas vektor
 * yang sama (docs/contract/refund-vectors.json). BigInt dipakai agar perkalian besar tidak kehilangan ketelitian.
 *
 * Total struk (sudah termasuk diskon keranjang dan pembulatan) dibagi ke baris menurut nilai barisnya
 * (metode sisa terbesar). Refund per jumlah memakai pembulatan KUMULATIF, sehingga retur satu-satu maupun sekaligus
 * selalu berjumlah tepat sama dengan alokasi barisnya, tanpa selisih rupiah yang menggantung.
 */

export function allocate(lineTotals: number[], saleTotal: number): number[] {
  const sum = lineTotals.reduce((s, n) => s + n, 0)
  if (sum === 0) return lineTotals.map(() => 0)

  const S = BigInt(sum)
  const T = BigInt(saleTotal)
  const parts = lineTotals.map((l) => {
    const num = T * BigInt(l)
    return { floor: num / S, frac: num % S }
  })
  const out = parts.map((p) => p.floor)
  let remainder = Number(T - out.reduce((s, n) => s + n, 0n))

  const order = parts.map((p, i) => ({ i, frac: p.frac })).sort((a, b) => (a.frac === b.frac ? a.i - b.i : a.frac > b.frac ? -1 : 1))
  for (const { i } of order) {
    if (remainder-- <= 0) break
    out[i] += 1n
  }
  return out.map(Number)
}

/** Refund untuk `qty` unit sebuah baris, setelah `before` unit sebelumnya sudah diretur. */
export function refundAmount(alloc: number, lineQty: number, before: number, qty: number): number {
  const A = BigInt(alloc)
  const Q = BigInt(lineQty)
  return Number((A * BigInt(before + qty)) / Q - (A * BigInt(before)) / Q)
}
