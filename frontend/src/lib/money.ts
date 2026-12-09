/** Format an integer amount of rupiah, e.g. 12500 -> "Rp 12.500". Amounts are stored as integers, never floats. */
export function formatRupiah(amount: number): string {
  if (!Number.isInteger(amount)) throw new RangeError('Rupiah amounts must be integers')
  const sign = amount < 0 ? '-' : ''
  return `${sign}Rp ${Math.abs(amount).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.')}`
}
