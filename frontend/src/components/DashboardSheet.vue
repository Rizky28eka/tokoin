<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Card } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { computed, onMounted, ref } from 'vue'
import { formatCell } from '../lib/reports'
import { countByTab, deltaText, deltaTone, fetchDaySummary, fetchOverview, filterOrders, ORDER_TABS, STATUS_LABEL, STATUS_TONE, type Overview, type OrderTab } from '../lib/dashboard'
import { fetchInbox, type InboxOrder } from '../lib/orders-inbox'
import { safeWhatsappUrl } from '../lib/receivables'
import { formatRupiah } from '../lib/money'

const props = defineProps<{ online: boolean; role: string }>()
const emit = defineEmits<{ close: [] }>()

const overview = ref<Overview | null>(null)
const orders = ref<InboxOrder[]>([])
const tab = ref<OrderTab>('all')
const query = ref('')
const loading = ref(false)
const error = ref('')
const summaryUrl = ref<string | null>(null)
const summaryText = ref('')
const note = ref('')

const rows = computed(() => filterOrders(orders.value, tab.value, query.value))
const time = (iso: string) => new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })

async function load() {
  error.value = ''
  if (!props.online) return (error.value = 'Dasbor dihitung di server. Butuh sinyal internet.')
  loading.value = true
  try {
    ;[overview.value, orders.value] = await Promise.all([fetchOverview(), fetchInbox().then((i) => i.data)])
  } catch (e) {
    if ((e as { status?: number }).status === 401) throw e
    error.value = 'Dasbor tidak bisa dimuat. Coba lagi.'
  } finally {
    loading.value = false
  }
}

/** Ringkasan akhir hari: pemilik yang menekan kirim di WhatsApp-nya sendiri; tidak ada pengiriman otomatis. */
async function summary() {
  note.value = ''
  error.value = ''
  try {
    const s = await fetchDaySummary()
    summaryText.value = s.text
    summaryUrl.value = safeWhatsappUrl(s.whatsapp_url)
    if (!summaryUrl.value) note.value = 'Nomor WhatsApp pemilik belum diisi di pengaturan. Ringkasannya bisa disalin di bawah.'
  } catch (e) {
    if ((e as { status?: number }).status === 401) throw e
    error.value = 'Ringkasan tidak bisa dibuat. Coba lagi.'
  }
}

async function copy() {
  try {
    await navigator.clipboard.writeText(summaryText.value)
    note.value = 'Ringkasan disalin.'
  } catch {
    note.value = 'Tidak bisa menyalin. Pilih dan salin teksnya secara manual.'
  }
}

onMounted(load)
</script>

<template>
  <AppSheet label="Dasbor" class="max-w-[980px]" @close="emit('close')">
    <div class="sheet grid content-start gap-3">
      <header>
        <h2>Dasbor</h2>
        <div class="head-actions">
          <Button v-if="role === 'owner'" class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" @click="summary" variant="outline">Ringkasan ke WhatsApp</Button>
          <Button class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" :disabled="loading" @click="load" variant="outline">Muat ulang</Button>
          <Button class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">Tutup</Button>
        </div>
      </header>

      <p v-if="loading" class="muted" role="status">Memuat…</p>
      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <p v-if="note" role="status" class="muted">{{ note }}</p>

      <section v-if="summaryText" class="summary" aria-label="Ringkasan akhir hari">
        <pre>{{ summaryText }}</pre>
        <div class="actions">
          <a v-if="summaryUrl" class="pill" :href="summaryUrl" target="_blank" rel="noopener noreferrer">Buka WhatsApp</a>
          <Button class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" @click="copy" variant="outline">Salin teks</Button>
        </div>
      </section>

      <section v-if="overview" aria-label="Quick Stats">
        <h3>Quick Stats <span class="muted small">{{ overview.date }}</span></h3>
        <div class="cards">
          <Card v-for="c in overview.cards" :key="c.key" class="card" :data-card="c.key">
            <p class="label">{{ c.label }}</p>
            <p class="value money">{{ c.fmt === 'rupiah' ? formatRupiah(c.value) : formatCell(c.value, 'int') }}</p>
            <p class="delta">
              <span v-if="deltaText(c.delta)" class="chip-delta" :class="deltaTone(c.delta)">{{ deltaTone(c.delta) === 'up' ? '▲' : deltaTone(c.delta) === 'down' ? '▼' : '=' }} {{ deltaText(c.delta) }}</span>
              <span class="muted small">{{ c.caption }}</span>
            </p>
          </Card>
        </div>
      </section>

      <section v-if="overview" aria-label="Pesanan">
        <div class="bar">
          <h3>Pesanan</h3>
          <Input v-model="query" type="search" placeholder="Cari nama atau kode…" aria-label="Cari pesanan" class="bg-background h-12" />
        </div>
        <div class="tabs" role="tablist" aria-label="Status pesanan">
          <Button v-for="t in ORDER_TABS" :key="t.key" role="tab" class="chip h-10 rounded-full px-4" :class="{ on: tab === t.key }" :aria-selected="tab === t.key" @click="tab = t.key" :variant="tab === t.key ? 'default' : 'outline'">
            {{ t.label }} <span class="count">{{ countByTab(orders, t.key) }}</span>
          </Button>
        </div>
        <p v-if="!rows.length" class="muted">Tidak ada pesanan.</p>
        <div v-else class="scroll">
          <Table>
            <TableHeader><TableRow><TableHead>Pesanan</TableHead><TableHead>Pelanggan</TableHead><TableHead class="num">Total</TableHead><TableHead>Status</TableHead><TableHead>Masuk</TableHead></TableRow></TableHeader>
            <TableBody>
              <TableRow v-for="o in rows" :key="o.id">
                <TableCell>{{ o.code }}<span class="muted small"> · {{ o.lines }} barang</span></TableCell>
                <TableCell>{{ o.customer_name }}</TableCell>
                <TableCell class="num">{{ formatRupiah(o.total) }}</TableCell>
                <TableCell><Badge variant="secondary" class="status" :class="STATUS_TONE[o.status] ?? 'wait'">{{ STATUS_LABEL[o.status] ?? o.status }}</Badge></TableCell>
                <TableCell>{{ time(o.created_at) }}</TableCell>
              </TableRow>
            </TableBody>
          </Table>
        </div>
      </section>

      <section v-if="overview && overview.top_items.length" aria-label="Terlaris hari ini">
        <h3>Terlaris hari ini</h3>
        <ol class="top">
          <li v-for="t in overview.top_items" :key="t.name"><span>{{ t.name }}</span><span class="muted">{{ t.qty_sold }} terjual · {{ formatRupiah(t.revenue) }}</span></li>
        </ol>
      </section>
    </div>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
.head-actions { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
h2, h3 { margin: 0; }
h2 { font-size: 20px; }
h3 { font-size: 16px; }
p { margin: 0; }
.small { font-size: 13px; }
.cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px; margin-top: 8px; }
.card { background: var(--bg, #f6f6f8); border: 1px solid var(--line); border-radius: 18px; padding: 14px; display: grid; gap: 6px; }
.label { color: var(--muted); font-size: 14px; }
.value { font-size: 24px; font-weight: 700; }
.delta { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
.chip-delta { border-radius: 999px; padding: 2px 8px; font-size: 13px; font-weight: 600; }
.chip-delta.up { background: #e3f6ea; color: #137a3a; }
.chip-delta.down { background: #fde6e6; color: #c0262d; }
.chip-delta.flat { background: #eee; color: var(--muted); }
.bar { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; }
.tabs { display: flex; gap: 8px; flex-wrap: wrap; margin: 8px 0; }
.count { opacity: 0.7; margin-left: 4px; }
.scroll { overflow-x: auto; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.status { border-radius: 999px; padding: 2px 10px; font-size: 13px; }
.status.ok { background: #e3f6ea; color: #137a3a; }
.status.wait { background: #fff4d6; color: #8a6100; }
.status.bad { background: #fde6e6; color: #c0262d; }
.summary { border: 1px solid var(--line); border-radius: 14px; padding: 12px; display: grid; gap: 8px; }
.summary pre { margin: 0; white-space: pre-wrap; font-family: inherit; font-size: 14px; }
.actions { display: flex; gap: 8px; flex-wrap: wrap; }
.actions .pill { text-decoration: none; display: inline-flex; align-items: center; }
.top { margin: 8px 0 0; padding-left: 20px; display: grid; gap: 4px; }
.top li span:first-child { margin-right: 8px; }
.error { color: var(--danger); font-size: 14px; }
</style>
