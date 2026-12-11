import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { calculateCart, type CartResult, type Discount } from '../lib/cart'
import { localTimeOf, type Promo } from '../lib/promo'
import { db, type LocalItem, type SaleRecord, type StoredCart } from '../lib/db'
import type { PaymentRecord } from '../lib/payments'
import { finalizeSale } from '../lib/sales'

export interface CartLineDoc {
  item: LocalItem
  unitId: number
  qty: number
  discount?: Discount
}

export interface CartDoc {
  id: string
  status: 'active' | 'held'
  label: string
  customerGroupId: number | null
  lines: CartLineDoc[]
  updatedAt: number
}

const newId = () => `c-${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 7)}`

export const useCartsStore = defineStore('carts', () => {
  // Selalu ada satu keranjang aktif, bahkan sebelum init() selesai, agar layar tidak error saat dibuka.
  const first = blank()
  const carts = ref<CartDoc[]>([first])
  const activeId = ref<string>(first.id)
  const rounding = ref<0 | 100 | 500>(0)
  /** promo yang diunduh perangkat; jendela hari/jam diperiksa terhadap `clock` */
  const promos = ref<Promo[]>([])
  const clock = ref(Date.now())

  const active = computed(() => carts.value.find((c) => c.id === activeId.value)!)
  const held = computed(() => carts.value.filter((c) => c.status === 'held'))
  const result = computed<CartResult>(() =>
    calculateCart({
      lines: active.value.lines.map((l) => ({ item: l.item, unitId: l.unitId, qty: l.qty, discount: l.discount })),
      customerGroupId: active.value.customerGroupId,
      rounding: rounding.value,
      promos: promos.value,
      at: localTimeOf(new Date(clock.value)),
    }),
  )

  function blank(): CartDoc {
    return { id: newId(), status: 'active', label: '', customerGroupId: null, lines: [], updatedAt: Date.now() }
  }

  function toStored(c: CartDoc): StoredCart {
    return {
      id: c.id,
      status: c.status,
      label: c.label,
      customerGroupId: c.customerGroupId,
      lines: c.lines.map((l) => ({ itemId: l.item.id, unitId: l.unitId, qty: l.qty, discount: l.discount })),
      updatedAt: c.updatedAt,
    }
  }

  /** Simpan atau hapus dari penyimpanan lokal; keranjang kosong tidak disimpan. */
  async function persist(c: CartDoc): Promise<void> {
    c.updatedAt = Date.now()
    if (c.lines.length === 0) await db.carts.delete(c.id)
    else await db.carts.put(toStored(c))
  }

  /** Muat keranjang dari perangkat (setelah aplikasi dibuka ulang). Baris dengan barang yang hilang dibuang. */
  async function init(): Promise<void> {
    const stored = await db.carts.toArray()
    const docs: CartDoc[] = []
    for (const s of stored) {
      const lines: CartLineDoc[] = []
      for (const l of s.lines) {
        const item = await db.items.get(l.itemId)
        if (item) lines.push({ item, unitId: l.unitId, qty: l.qty, discount: l.discount })
      }
      if (lines.length) docs.push({ id: s.id, status: s.status, label: s.label, customerGroupId: s.customerGroupId, lines, updatedAt: s.updatedAt })
    }
    const act = docs.find((d) => d.status === 'active') ?? blank()
    carts.value = docs.some((d) => d.id === act.id) ? docs : [...docs, act]
    activeId.value = act.id
  }

  async function addItem(item: LocalItem, unitId?: number | null): Promise<void> {
    const unit = unitId ?? item.baseUnitId
    const cart = active.value
    const existing = cart.lines.find((l) => l.item.id === item.id && l.unitId === unit)
    if (existing) existing.qty += 1
    else cart.lines.push({ item, unitId: unit, qty: 1 })
    await persist(cart)
  }

  async function setQty(index: number, qty: number): Promise<void> {
    if (!Number.isInteger(qty)) throw new RangeError('Jumlah harus bilangan bulat')
    const cart = active.value
    if (qty <= 0) cart.lines.splice(index, 1)
    else cart.lines[index].qty = qty
    await persist(cart)
  }

  async function setUnit(index: number, unitId: number): Promise<void> {
    const cart = active.value
    const line = cart.lines[index]
    const twin = cart.lines.findIndex((l, i) => i !== index && l.item.id === line.item.id && l.unitId === unitId)
    if (twin >= 0) {
      cart.lines[twin].qty += line.qty
      cart.lines.splice(index, 1)
    } else line.unitId = unitId
    await persist(cart)
  }

  async function removeLine(index: number): Promise<void> {
    await setQty(index, 0)
  }

  /** Tahan keranjang aktif dan mulai yang baru, supaya pelanggan berikutnya bisa dilayani. */
  async function hold(label = ''): Promise<boolean> {
    const cart = active.value
    if (cart.lines.length === 0) return false
    cart.label = label || `Tahan ${held.value.length + 1}`
    cart.status = 'held'
    await persist(cart)
    const next = blank()
    carts.value.push(next)
    activeId.value = next.id
    return true
  }

  /** Lanjutkan keranjang yang ditahan; keranjang aktif yang berisi otomatis ditahan, yang kosong dibuang. */
  async function resume(id: string): Promise<void> {
    const target = carts.value.find((c) => c.id === id && c.status === 'held')
    if (!target) throw new RangeError('Keranjang tidak ditemukan')
    const current = active.value
    if (current.lines.length > 0) await hold()
    else carts.value = carts.value.filter((c) => c.id !== current.id)
    target.status = 'active'
    activeId.value = target.id
    await persist(target)
  }

  async function discard(): Promise<void> {
    const cart = active.value
    cart.lines = []
    await persist(cart)
  }

  /** Maju­kan jam yang dipakai promo (dipanggil berkala oleh layar kasir dan saat bayar). */
  function refreshClock(at: number = Date.now()): void {
    clock.value = at
  }

  let checkingOut = false

  /**
   * Selesaikan penjualan: simpan, beri nomor struk, antre sinkron, lalu mulai keranjang baru.
   * Ketukan ganda saat proses berjalan diabaikan; hasilnya satu penjualan.
   */
  async function checkout(ctx: {
    deviceCode: string
    cashierId: number
    cashierName: string
    payments: PaymentRecord[]
    customerId?: number | null
    customerName?: string | null
    creditApprovalToken?: string | null
    now?: Date
  }): Promise<SaleRecord | null> {
    if (checkingOut) return null
    checkingOut = true
    try {
      const old = active.value
      if (old.lines.length === 0) return null
      refreshClock(ctx.now?.getTime()) // promo dinilai pada saat penjualan, bukan saat layar terakhir diperbarui
      await persist(old) // pastikan baris keranjang terbaru ada di basis data lokal
      const sale = await finalizeSale({
        cartId: old.id,
        result: result.value,
        payments: ctx.payments,
        lineNames: Object.fromEntries(old.lines.map((l) => [l.item.id, l.item.name])),
        customerGroupId: old.customerGroupId,
        deviceCode: ctx.deviceCode,
        cashierId: ctx.cashierId,
        cashierName: ctx.cashierName,
        customerId: ctx.customerId,
        customerName: ctx.customerName,
        creditApprovalToken: ctx.creditApprovalToken,
        now: ctx.now,
      })
      const next = blank()
      carts.value = carts.value.filter((c) => c.id !== old.id).concat(next)
      activeId.value = next.id
      return sale
    } finally {
      checkingOut = false
    }
  }

  return { carts, active, held, result, rounding, promos, refreshClock, init, addItem, setQty, setUnit, removeLine, hold, resume, discard, checkout }
})
