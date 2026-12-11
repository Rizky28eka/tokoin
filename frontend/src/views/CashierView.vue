<script setup lang="ts">
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import CartPanel from '../components/CartPanel.vue'
import DebtSheet from '../components/DebtSheet.vue'
import HistorySheet from '../components/HistorySheet.vue'
import OrdersSheet from '../components/OrdersSheet.vue'
import type { OrderDetail } from '../lib/orders-inbox'
import PaymentSheet, { type PaymentContext } from '../components/PaymentSheet.vue'
import ReceivablesSheet from '../components/ReceivablesSheet.vue'
import DashboardSheet from '../components/DashboardSheet.vue'
import ReportsSheet from '../components/ReportsSheet.vue'
import ReceiptSheet from '../components/ReceiptSheet.vue'
import ReturnSheet from '../components/ReturnSheet.vue'
import ScanModal from '../components/ScanModal.vue'
import ShiftSheet from '../components/ShiftSheet.vue'
import VoidSheet from '../components/VoidSheet.vue'
import { db, type LocalCustomer, type LocalItem, type ReturnRecord, type SaleRecord, type ShiftRow, type VoidRecord } from '../lib/db'
import { pendingCustomerDelta } from '../lib/credit'
import { currentShift } from '../lib/shifts'
import { findByBarcode } from '../lib/item-lookup'
import { formatRupiah } from '../lib/money'
import { qrisAvailable, type PaymentRecord } from '../lib/payments'
import { pendingCount, rejectedCount } from '../lib/sales'
import { expiryState } from '../lib/expiry'
import { displayStock, pendingStockDelta, stockLabel } from '../lib/stock'
import { pushOutbox } from '../lib/sync-push'
import { attachKeyboardScanner } from '../lib/scan-buffer'
import { rankItems } from '../lib/search'
import type { StoredSession } from '../lib/session'
import { loadLookups, loadPromos, DEFAULT_SETTINGS, type Settings } from '../lib/sync-lookups'
import { pullCustomers } from '../lib/sync-customers'
import { pullItems } from '../lib/sync-items'
import { useCartsStore } from '../stores/carts'

const props = defineProps<{ session: StoredSession }>()
const emit = defineEmits<{ logout: [] }>()

const cart = useCartsStore()
const items = ref<LocalItem[]>([])
const stockDelta = ref<Map<number, number>>(new Map())
const customers = ref<LocalCustomer[]>([])
const customerDelta = ref<Map<number, number>>(new Map())
const units = ref<Record<number, string>>({})
const settings = ref<Settings>(DEFAULT_SETTINGS)
const query = ref('')
const tab = ref<'all' | 'fav'>('all')
const scanning = ref(false)
const showHeld = ref(false)
const showCart = ref(false)
const toast = ref('')
const online = ref(navigator.onLine)
const syncing = ref(false)
const pending = ref(0)
const rejected = ref(0)
const saving = ref(false)
const paying = ref(false)
const receipt = ref<SaleRecord | null>(null)
const showHistory = ref(false)
const showShift = ref(false)
const showReturn = ref(false)
const showDebt = ref(false)
const showReceivables = ref(false)
const showReports = ref(false)
const showDashboard = ref(false)
const showOrders = ref(false)
// piutang seluruh toko hanya untuk Owner/Manager (server juga menolak peran lain)
const canSeeReceivables = computed(() => ['owner', 'manager'].includes(props.session.user.role))
const voiding = ref<SaleRecord | null>(null)
const shift = ref<ShiftRow | undefined>(undefined)
let toastTimer: number | undefined
let detach: (() => void) | undefined

const shown = computed(() => {
  if (query.value.trim()) return rankItems(items.value, query.value, 60)
  const active = items.value.filter((i) => i.isActive)
  return (tab.value === 'fav' ? active.filter((i) => i.isFavorite) : active).slice(0, 60)
})
const cartCount = computed(() => cart.active.lines.reduce((n, l) => n + l.qty, 0))

function say(msg: string) {
  toast.value = msg
  clearTimeout(toastTimer)
  toastTimer = window.setTimeout(() => (toast.value = ''), 2500)
}

/** @returns false bila barang ditolak (semua batch kedaluwarsa) */
async function add(item: LocalItem, unitId?: number | null): Promise<boolean> {
  if (expiryState(item).state === 'blocked') {
    say(`${item.name} kedaluwarsa, tidak boleh dijual`)
    return false
  }
  await cart.addItem(item, unitId)
  return true
}

async function onScan(code: string) {
  const hit = await findByBarcode(code)
  if (!hit) return say(`Barcode ${code} tidak dikenal`)
  if (await add(hit.item, hit.unitId)) say(`${hit.item.name} masuk keranjang`)
}

async function onEnter() {
  const q = query.value.trim()
  if (!q) return
  const hit = await findByBarcode(q)
  const only = shown.value.length === 1 ? shown.value[0] : null
  let added: boolean
  if (hit) added = await add(hit.item, hit.unitId)
  else if (only) added = await add(only)
  else return say(shown.value.length ? 'Pilih salah satu barang di bawah' : 'Barang tidak ditemukan')
  if (added) query.value = ''
}

async function reload() {
  items.value = await db.items.toArray()
  customers.value = await db.customers.toArray()
  await refreshCounts()
}

async function loadShift() {
  shift.value = await currentShift(props.session.user.id)
}

/** Penjualan hanya bisa dimulai saat shift terbuka. */
function startPay() {
  if (!shift.value) {
    say('Buka shift dulu sebelum berjualan.')
    showShift.value = true
    return
  }
  paying.value = true
}

async function voidSaved(v: VoidRecord) {
  receipt.value = (await db.sales.get(v.saleId)) ?? null // tampilkan struk dengan tanda VOID
  say(`Penjualan dibatalkan, disetujui ${v.approverName}. Kembalikan uang ke pelanggan.`)
  await refreshCounts()
  if (online.value) void push()
}

async function returnSaved(r: ReturnRecord) {
  const parts = r.refunds.map((f) => `${f.method === 'cash' ? 'tunai' : f.method === 'qris' ? 'QRIS' : 'potong utang'} ${formatRupiah(f.amount)}`).join(', ')
  say(`Retur ${r.returnNo} tersimpan · kembalikan ${formatRupiah(r.total)} (${parts})`)
  await refreshCounts()
  if (online.value) void push()
}

async function debtPaid(p: { name: string; amount: number; applied: number; storeCreditAdded: number }) {
  say(`Pembayaran ${formatRupiah(p.amount)} dari ${p.name} tercatat${p.storeCreditAdded ? ` · ${formatRupiah(p.storeCreditAdded)} jadi kredit toko` : ''}`)
  await pullCustomers().catch(() => undefined) // saldo baru dari server; gagal tidak mengganggu
  await reload()
}

async function refreshCounts() {
  pending.value = await pendingCount()
  rejected.value = await rejectedCount()
  stockDelta.value = await pendingStockDelta()
  customerDelta.value = await pendingCustomerDelta()
}

/** Kirim antrean penjualan; 401 berarti perangkat dicabut. Gagal jaringan tidak mengganggu kasir. */
async function push() {
  try {
    const r = await pushOutbox()
    if (r.rejected) say(`${r.rejected} penjualan ditolak server. Hubungi pemilik.`)
  } catch (e) {
    if ((e as { status?: number }).status === 401) emit('logout')
  } finally {
    await refreshCounts()
  }
}

async function checkout(payments: PaymentRecord[], ctx: PaymentContext = { customer: null, approvalToken: null }) {
  if (saving.value) return
  saving.value = true
  try {
    const sale = await cart.checkout({ deviceCode: props.session.device.code, cashierId: props.session.user.id, cashierName: props.session.user.name, payments, customerId: ctx.customer?.id, customerName: ctx.customer?.name, creditApprovalToken: ctx.approvalToken })
    if (sale) {
      const change = sale.payments.reduce((n, p) => n + (p.change ?? 0), 0)
      say(`Tersimpan ${sale.receiptNo} · ${formatRupiah(sale.total)}${change ? ` · Kembalian ${formatRupiah(change)}` : ''}`)
      paying.value = false
      showCart.value = false
      receipt.value = sale
      await refreshCounts()
      if (online.value) void push()
    }
  } catch (e) {
    console.error("DBGSAVE", (e as Error)?.name, (e as Error)?.message, (e as Error)?.stack)
    say('Penjualan gagal disimpan. Keranjang masih utuh, coba lagi.')
  } finally {
    saving.value = false
  }
}

/** Buka/tutup shift dan kas laci langsung dikirim: setelah tutup shift biasanya tidak ada penjualan lagi yang akan memicu pengiriman. */
async function shiftChanged() {
  await loadShift()
  await refreshCounts()
  if (online.value) void push()
}

async function sync() {
  if (syncing.value) return
  syncing.value = true
  try {
    await push() // kirim penjualan dulu, baru unduh pembaruan
    await pullItems()
    await pullCustomers().catch((e) => {
      if ((e as { status?: number }).status === 401) throw e // pelanggan yang gagal diunduh tidak menggagalkan sinkron barang
    })
    const l = await loadLookups()
    units.value = l.units
    settings.value = l.settings
    cart.rounding = l.settings.rounding
    cart.promos = await loadPromos()
    await reload()
  } catch (e) {
    if ((e as { status?: number }).status === 401) emit('logout')
    else say('Tidak bisa sinkron. Data terakhir di perangkat tetap dipakai.')
  } finally {
    syncing.value = false
  }
}

let clockTimer: ReturnType<typeof setInterval> | undefined

async function sellOrder(order: OrderDetail) {
  const problem = await cart.loadOrder(order)
  if (problem) return say(problem)
  showOrders.value = false
  say(`Pesanan ${order.code} masuk keranjang. Terima pembayaran untuk menutupnya.`)
}

const setOnline = () => {
  online.value = navigator.onLine
  if (online.value) void sync()
}

onMounted(async () => {
  await reload()
  const l = await loadLookups().catch(() => null)
  if (l) {
    units.value = l.units
    settings.value = l.settings
    cart.rounding = l.settings.rounding
  }
  cart.promos = await loadPromos().catch(() => [])
  clockTimer = setInterval(() => cart.refreshClock(), 30_000)
  await cart.init()
  await loadShift()
  detach = attachKeyboardScanner(onScan)
  window.addEventListener('online', setOnline)
  window.addEventListener('offline', setOnline)
  void sync()
})
onBeforeUnmount(() => {
  detach?.()
  if (clockTimer) clearInterval(clockTimer)
  window.removeEventListener('online', setOnline)
  window.removeEventListener('offline', setOnline)
})
</script>

<template>
  <div class="shell">
    <main class="catalog">
      <header class="bar">
        <div>
          <h1>{{ settings.shop_name }}</h1>
          <p class="muted">
            {{ session.user.name }} ·
            <span :class="online ? 'is-online' : 'off'">{{ online ? 'Online' : 'Offline' }}</span>
            <Button class="link text-muted-foreground h-11 px-2 underline" :disabled="syncing || !online" @click="sync" variant="link">{{ syncing ? 'Menyinkron…' : 'Sinkron' }}</Button>
            <span v-if="pending" class="pending" role="status">{{ pending }} penjualan belum terkirim</span>
            <span v-if="rejected" class="pending bad" role="alert">{{ rejected }} penjualan ditolak server</span>
          </p>
        </div>
        <div class="bar-actions">
          <Button type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showReturn = true">Retur</Button>
          <Button v-if="customers.length" type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showDebt = true">Bayar utang</Button>
          <Button v-if="canSeeReceivables" type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showReceivables = true">Piutang</Button>
          <Button v-if="canSeeReceivables" type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showOrders = true">Pesanan</Button>
          <Button v-if="canSeeReceivables" type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showDashboard = true">Dasbor</Button>
          <Button v-if="canSeeReceivables" type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showReports = true">Laporan</Button>
          <Button type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showShift = true">{{ shift ? 'Shift' : 'Buka shift' }}</Button>
          <Button type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showHistory = true">Riwayat</Button>
          <Button v-if="cart.held.length" type="button" variant="outline" class="chip bg-card h-10 rounded-full px-4" @click="showHeld = !showHeld">Ditahan ({{ cart.held.length }})</Button>
          <Button type="button" variant="outline" size="icon" class="bg-card size-10 rounded-full" aria-label="Keluar" @click="emit('logout')">⎋</Button>
        </div>
      </header>

      <ul v-if="showHeld && cart.held.length" class="held">
        <li v-for="h in cart.held" :key="h.id">
          <Button class="chip bg-card h-10 rounded-full px-4" @click="cart.resume(h.id).then(() => (showHeld = false))" variant="outline">
            {{ h.label }} · {{ h.lines.reduce((n, l) => n + l.qty, 0) }} barang
          </Button>
        </li>
      </ul>

      <p v-if="!shift" class="banner" role="status">
        Shift belum dibuka.
        <Button class="link text-muted-foreground h-11 px-2 underline" @click="showShift = true" variant="link">Buka shift</Button>
      </p>

      <form class="search" role="search" @submit.prevent="onEnter">
        <Input v-model="query" type="search" class="bg-card h-13 flex-1 rounded-full border-0 px-5 text-base" placeholder="Cari barang atau barcode" aria-label="Cari barang" autocomplete="off" />
        <Button type="button" variant="outline" size="icon" class="bg-card size-13 rounded-full" aria-label="Pindai dengan kamera" @click="scanning = true">▦</Button>
      </form>

      <div class="chips" role="tablist">
        <Button type="button" :variant="tab === 'all' ? 'default' : 'outline'" class="chip h-10 rounded-full px-5" :class="{ on: tab === 'all' }" role="tab" :aria-selected="tab === 'all'" @click="tab = 'all'">Semua</Button>
        <Button type="button" :variant="tab === 'fav' ? 'default' : 'outline'" class="chip h-10 rounded-full px-5" :class="{ on: tab === 'fav' }" role="tab" :aria-selected="tab === 'fav'" @click="tab = 'fav'">Favorit</Button>
      </div>

      <p v-if="!items.length" class="empty muted">
        Belum ada barang di perangkat. {{ online ? 'Menunggu sinkron…' : 'Sambungkan internet sekali untuk mengunduh barang.' }}
      </p>
      <p v-else-if="!shown.length" class="empty muted">Tidak ada barang yang cocok.</p>

      <ul class="grid">
        <li v-for="i in shown" :key="i.id">
          <Button class="product h-auto items-stretch justify-start whitespace-normal font-normal" :class="{ expired: expiryState(i).state === 'blocked' }" @click="add(i)" variant="ghost">
            <strong>{{ i.name }}</strong>
            <span class="price money">{{ formatRupiah(i.price) }}</span>
            <span v-if="expiryState(i).state === 'blocked'" class="stock out">Kedaluwarsa</span>
            <span v-else class="stock" :class="stockLabel(displayStock(i, stockDelta), i.minStock).level">{{ stockLabel(displayStock(i, stockDelta), i.minStock).text }}</span>
            <span class="go" aria-hidden="true">+</span>
            <span class="sr-only">Tambah ke keranjang</span>
          </Button>
        </li>
      </ul>
    </main>

    <aside class="side" :class="{ open: showCart }">
      <CartPanel :units="units" :busy="saving" @pay="startPay" />
    </aside>

    <Button type="button" class="cart-pill h-14 rounded-full text-base font-semibold" @click="showCart = !showCart">
      {{ showCart ? 'Tutup keranjang' : `Keranjang · ${cartCount} · ${formatRupiah(cart.result.total)}` }}
    </Button>

    <PaymentSheet
      v-if="paying"
      :total="cart.result.total"
      :qris="qrisAvailable(settings)"
      :qris-image="settings.qris_image_url"
      :busy="saving"
      :customers="customers"
      :customer-delta="customerDelta"
      :online="online"
      @confirm="checkout"
      @close="paying = false"
    />
    <OrdersSheet v-if="showOrders" :online="online" @close="showOrders = false" @sell="sellOrder" />
    <ReceivablesSheet v-if="showReceivables" :online="online" @close="showReceivables = false" />
    <DashboardSheet v-if="showDashboard" :online="online" :role="session.user.role" @close="showDashboard = false" />
    <ReportsSheet v-if="showReports" :online="online" :role="session.user.role" @close="showReports = false" />
    <DebtSheet v-if="showDebt" :customers="customers" :online="online" @paid="debtPaid" @close="showDebt = false" />
    <ShiftSheet
      v-if="showShift"
      :shift="shift"
      :user-id="session.user.id"
      :device-code="session.device.code"
      @changed="shiftChanged"
      @close="showShift = false"
    />
    <ReturnSheet
      v-if="showReturn"
      :user-id="session.user.id"
      :user-name="session.user.name"
      :device-code="session.device.code"
      :window-days="settings.return_window_days"
      @saved="returnSaved"
      @close="showReturn = false"
    />
    <HistorySheet v-if="showHistory" @close="showHistory = false" @open="(s) => { receipt = s; showHistory = false }" />
    <ReceiptSheet
      v-if="receipt"
      :key="receipt.id"
      :sale="receipt"
      :units="units"
      :shop="{ name: settings.shop_name, header: settings.receipt_header, footer: settings.receipt_footer }"
      :paper-mm="settings.receipt_width"
      :printer-enabled="settings.printer_enabled"
      :can-void="!!shift && receipt.shiftId === shift.id && receipt.status === 'completed'"
      @void="voiding = receipt"
      @close="receipt = null"
    />
    <VoidSheet
      v-if="voiding"
      :sale="voiding"
      :user-id="session.user.id"
      :device-code="session.device.code"
      @voided="voidSaved"
      @close="voiding = null"
    />
    <ScanModal v-if="scanning" @code="onScan" @close="scanning = false" />
    <p v-if="toast" class="toast" role="status">{{ toast }}</p>
  </div>
</template>

<style scoped>
.shell { display: grid; grid-template-columns: 1fr; min-height: 100dvh; }
.catalog { padding: 16px 16px 96px; display: grid; grid-template-columns: minmax(0, 1fr); gap: 14px; align-content: start; }
.bar { display: grid; gap: 10px; }
h1 { margin: 0; font-size: 26px; letter-spacing: -0.4px; }
.bar p { margin: 2px 0 0; font-size: 14px; }
.is-online { color: var(--ok); font-weight: 600; }
.off { color: var(--warn); font-weight: 600; }
.pending { margin-left: 8px; background: #fff4e5; color: var(--warn); border-radius: 999px; padding: 2px 10px; font-size: 12px; font-weight: 600; }
.pending.bad { background: #fde8e8; color: var(--danger); }
.banner { margin: 0; background: #fff4e5; color: var(--warn); border-radius: 16px; padding: 10px 14px; font-weight: 600; }
/* di ponsel satu baris yang digeser, agar daftar barang tetap terlihat; di layar lebar turun baris */
.bar-actions { display: flex; gap: 8px; align-items: center; overflow-x: auto; padding-bottom: 2px; min-width: 0; }
@media (min-width: 900px) { .bar-actions { flex-wrap: wrap; } }
.held { list-style: none; margin: 0; padding: 0; display: flex; gap: 8px; overflow-x: auto; }
.search { display: flex; gap: 8px; }
.chips { display: flex; gap: 8px; overflow-x: auto; }
.empty { text-align: center; margin: 24px 0; }
.grid { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(2, 1fr); gap: 12px; }
.product { position: relative; width: 100%; min-height: 132px; background: var(--card); border-radius: var(--radius); padding: 16px; text-align: left; display: flex; flex-direction: column; gap: 4px; }
.product strong { font-size: 15px; line-height: 1.25; padding-right: 36px; }
.stock { font-size: 12px; font-weight: 600; color: var(--muted); }
.stock.low { color: var(--warn); }
.stock.out, .stock.minus { color: var(--danger); }
.product.expired { opacity: 0.55; }
.price { margin-top: auto; color: var(--muted); font-size: 14px; }
.go { position: absolute; top: 12px; right: 12px; width: 36px; height: 36px; border-radius: 50%; background: var(--accent); color: #fff; display: grid; place-items: center; font-size: 20px; }
.side { position: fixed; inset: auto 0 0 0; max-height: 82dvh; padding: 12px; transform: translateY(105%); transition: transform 0.2s; z-index: 10; display: flex; }
/* ruang di bawah untuk tombol "Tutup keranjang" yang melayang: tanpa ini ia menutupi tombol Tahan dan Bayar */
.side.open { transform: none; padding-bottom: 84px; }
.side :deep(.cart) { width: 100%; box-shadow: 0 -10px 40px rgb(0 0 0 / 0.15); }
.cart-pill { position: fixed; left: 16px; right: 16px; bottom: 16px; z-index: 11; min-height: 56px; }
.toast { position: fixed; left: 50%; top: 16px; transform: translateX(-50%); background: var(--ink); color: #fff; padding: 10px 18px; border-radius: 999px; margin: 0; z-index: 30; font-size: 14px; }
@media (min-width: 900px) {
  .shell { grid-template-columns: minmax(0, 1fr) 400px; }
  .catalog { padding-bottom: 24px; }
  .grid { grid-template-columns: repeat(3, 1fr); }
  .side { position: sticky; top: 0; inset: auto; height: 100dvh; max-height: none; transform: none; padding: 16px 16px 16px 0; }
  .side :deep(.cart) { box-shadow: none; height: 100%; }
  .cart-pill { display: none; }
}
</style>
