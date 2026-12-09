import type { LocalItem } from './db'

/** Jarak edit (Damerau-Levenshtein terbatas), berhenti lebih awal bila melewati batas. */
export function editDistance(a: string, b: string, max: number): number {
  if (Math.abs(a.length - b.length) > max) return max + 1
  const prev2: number[] = []
  let prev: number[] = Array.from({ length: b.length + 1 }, (_, j) => j)
  for (let i = 1; i <= a.length; i++) {
    const cur: number[] = [i]
    let rowMin = i
    for (let j = 1; j <= b.length; j++) {
      const cost = a[i - 1] === b[j - 1] ? 0 : 1
      let v = Math.min(prev[j] + 1, cur[j - 1] + 1, prev[j - 1] + cost)
      if (i > 1 && j > 1 && a[i - 1] === b[j - 2] && a[i - 2] === b[j - 1]) v = Math.min(v, prev2[j - 2] + 1)
      cur[j] = v
      rowMin = Math.min(rowMin, v)
    }
    if (rowMin > max) return max + 1
    prev2.splice(0, prev2.length, ...prev)
    prev = cur
  }
  return prev[b.length]
}

const words = (s: string) => s.toLowerCase().split(/[^a-z0-9]+/).filter(Boolean)

/** Skor satu kata kueri terhadap kata-kata nama barang; 0 = tidak cocok. */
function tokenScore(q: string, nameWords: string[]): number {
  let best = 0
  const tolerance = q.length >= 7 ? 2 : q.length >= 4 ? 1 : 0
  for (const w of nameWords) {
    if (w === q) best = Math.max(best, 100)
    else if (w.startsWith(q)) best = Math.max(best, 80)
    else if (q.length >= 3 && w.includes(q)) best = Math.max(best, 50)
    else if (tolerance > 0) {
      // salah ketik: bandingkan dengan awalan kata sepanjang kueri, atau seluruh kata
      const d = Math.min(editDistance(q, w, tolerance), editDistance(q, w.slice(0, q.length), tolerance))
      if (d <= tolerance) best = Math.max(best, 40 - d * 10)
    }
  }
  return best
}

/**
 * Cari barang menurut nama, kode, atau barcode, toleran salah ketik. Semua kata kueri harus cocok.
 * Barcode/kode persis selalu di atas; barang favorit unggul bila skor sama.
 */
export function rankItems(items: LocalItem[], query: string, limit = 30): LocalItem[] {
  const q = query.trim().toLowerCase()
  if (!q) return items.filter((i) => i.isActive && i.isFavorite).slice(0, limit)

  const qWords = words(q)
  const scored: { item: LocalItem; score: number }[] = []

  for (const item of items) {
    if (!item.isActive) continue
    if (item.barcodeIndex.includes(q) || item.code?.toLowerCase() === q) {
      scored.push({ item, score: 1000 })
      continue
    }
    const nameWords = words(item.name)
    const scores = qWords.map((w) => tokenScore(w, nameWords))
    if (scores.length === 0 || scores.some((s) => s === 0)) {
      if (item.code?.toLowerCase().startsWith(q)) scored.push({ item, score: 60 })
      continue
    }
    const total = scores.reduce((a, b) => a + b, 0) / scores.length
    scored.push({ item, score: total + (item.isFavorite ? 1 : 0) })
  }

  return scored
    .sort((a, b) => b.score - a.score || a.item.name.localeCompare(b.item.name))
    .slice(0, limit)
    .map((s) => s.item)
}
