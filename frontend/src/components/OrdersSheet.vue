<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { onMounted, ref } from 'vue'
import { formatRupiah } from '../lib/money'
import { changeOrder, fetchInbox, fetchOrder, isUnauthorized, type Inbox, type OrderAction, type OrderDetail } from '../lib/orders-inbox'
import { safeWhatsappUrl } from '../lib/receivables'

const props = defineProps<{ online: boolean }>()
const emit = defineEmits<{ close: []; sell: [OrderDetail] }>()

const inbox = ref<Inbox | null>(null)
const open = ref<OrderDetail | null>(null)
const error = ref('')
const loading = ref(false)
const busy = ref(false)
const cancelling = ref(false)
const reason = ref('')
const note = ref('')

async function load() {
  error.value = ''
  if (!props.online) return (error.value = 'Pesanan masuk diambil dari server. Butuh sinyal internet.')
  loading.value = true
  try {
    inbox.value = await fetchInbox()
  } catch (e) {
    if (isUnauthorized(e)) throw e
    error.value = 'Pesanan tidak bisa dimuat. Coba lagi.'
  } finally {
    loading.value = false
  }
}

async function show(id: number) {
  error.value = ''
  try {
    open.value = await fetchOrder(id)
  } catch (e) {
    if (isUnauthorized(e)) throw e
    error.value = 'Rincian pesanan tidak bisa dimuat.'
  }
}

async function act(action: OrderAction) {
  if (!open.value) return
  error.value = ''
  note.value = ''
  if (action === 'cancel' && reason.value.trim().length < 3) return (error.value = 'Isi alasan pembatalan (minimal 3 huruf).')
  busy.value = true
  try {
    const r = await changeOrder(open.value.id, action, reason.value.trim())
    open.value = r
    cancelling.value = false
    reason.value = ''
    note.value = { confirm: 'Pesanan dikonfirmasi dan stok ditahan.', ready: 'Pesanan ditandai siap diambil.', cancel: 'Pesanan dibatalkan dan stok dilepas.' }[action]
    inbox.value = await fetchInbox().catch(() => inbox.value) // daftar ikut diperbarui; gagal tidak mengganggu
  } catch (e) {
    if (isUnauthorized(e)) throw e
    error.value = (e as Error).message
  } finally {
    busy.value = false
  }
}

function back() {
  open.value = null
  cancelling.value = false
  reason.value = ''
  note.value = ''
  error.value = ''
}

const when = (iso: string) => iso.slice(0, 16).replace('T', ' ')
const STATUS: Record<string, string> = { new: 'Baru', confirmed: 'Dikonfirmasi', ready: 'Siap', done: 'Selesai', cancelled: 'Dibatalkan', expired: 'Kedaluwarsa' }

onMounted(load)
</script>

<template>
  <AppSheet label="Pesanan masuk" @close="emit('close')">
    <div class="sheet grid content-start gap-3">
      <header>
        <h2>Pesanan masuk</h2>
        <Button class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">Tutup</Button>
      </header>

      <p v-if="loading" class="muted" role="status">Memuat…</p>
      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <p v-if="note" role="status" class="ok">{{ note }}</p>

      <template v-if="inbox && !open">
        <p class="muted small">{{ inbox.summary.new ?? 0 }} pesanan baru</p>
        <p v-if="!inbox.data.length" class="muted">Belum ada pesanan.</p>
        <ul class="orders" aria-label="Daftar pesanan">
          <li v-for="o in inbox.data" :key="o.id">
            <Button class="row h-auto w-full justify-between rounded-xl px-2 py-2 text-left font-normal whitespace-normal" @click="show(o.id)" variant="ghost">
              <span class="top"><strong>{{ o.code }}</strong><Badge variant="secondary" class="chip-s" :class="o.status">{{ STATUS[o.status] ?? o.status }}</Badge></span>
              <span>{{ o.customer_name }} · {{ o.lines }} barang · <span class="money">{{ formatRupiah(o.total) }}</span></span>
              <span class="muted small">{{ when(o.created_at) }}</span>
            </Button>
          </li>
        </ul>
      </template>

      <template v-if="open">
        <Button class="link text-muted-foreground h-11 px-2 underline" @click="back" variant="link">← Semua pesanan</Button>
        <p class="code">{{ open.code }} <Badge variant="secondary" class="chip-s" :class="open.status">{{ STATUS[open.status] ?? open.status }}</Badge></p>
        <p v-if="open.reserved" class="muted small">Stok ditahan sampai {{ when(open.expires_at ?? '') }}.</p>
        <p v-else-if="open.status === 'new' && open.expires_at" class="muted small">Belum dijawab; kedaluwarsa {{ when(open.expires_at) }}.</p>
        <p v-if="open.has_shortfall" class="warn" role="alert">Stok kini kurang dari yang dijanjikan (mis. terjual di kasir). Periksa baris bertanda sebelum menandai siap.</p>
        <p><strong>{{ open.customer_name }}</strong> · {{ open.customer_phone }}</p>
        <a v-if="safeWhatsappUrl(open.customer_whatsapp_url)" class="pill ghost" :href="safeWhatsappUrl(open.customer_whatsapp_url)!" target="_blank" rel="noopener noreferrer">Hubungi lewat WhatsApp</a>
        <p v-if="open.fulfillment === 'delivery'" class="muted">Diantar ke {{ open.delivery_zone }}: {{ open.address }} · ongkos {{ formatRupiah(open.delivery_fee ?? 0) }}</p>
        <p v-else-if="open.pickup_slot" class="muted">Diambil {{ open.pickup_date }} pukul {{ open.pickup_slot }}</p>
        <ul class="lines" aria-label="Isi pesanan">
          <li v-for="l in open.lines" :key="`${l.name}-${l.unit}`">
            <span>{{ l.qty }} x {{ l.name }} <span class="muted">({{ l.unit }})</span><span v-if="l.short_by > 0" class="short"> · kurang {{ l.short_by }}</span></span>
            <span class="money">{{ formatRupiah(l.line_total) }}</span>
          </li>
        </ul>
        <p class="total"><span>Total</span><span class="money">{{ formatRupiah(open.total) }}</span></p>
        <p v-if="open.note" class="note">Catatan pelanggan: {{ open.note }}</p>
        <p v-if="open.cancel_reason" class="note">Alasan batal: {{ open.cancel_reason }}</p>

        <div v-if="['new', 'confirmed', 'ready'].includes(open.status)" class="actions">
          <Button v-if="open.status === 'new'" class="pill h-12 rounded-full px-5 font-semibold" :disabled="busy" @click="act('confirm')">Konfirmasi</Button>
          <Button v-if="['confirmed', 'ready'].includes(open.status)" class="pill h-12 rounded-full px-5 font-semibold" :disabled="busy" data-sell @click="emit('sell', open)">Jadikan penjualan</Button>
          <Button v-if="open.status === 'confirmed'" class="pill h-12 rounded-full px-5 font-semibold" :disabled="busy" @click="act('ready')">Tandai siap</Button>
          <Button v-if="!cancelling" class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" :disabled="busy" @click="cancelling = true" variant="outline">Batalkan</Button>
        </div>
        <form v-if="cancelling" class="cancel" @submit.prevent="act('cancel')">
          <label><span class="muted">Alasan pembatalan (dikirim ke pelanggan lewat pesan Anda)</span>
            <Input v-model="reason" maxlength="150" aria-label="Alasan pembatalan" class="bg-background h-12" /></label>
          <Button class="pill h-12 rounded-full px-5 font-semibold" :disabled="busy">Batalkan pesanan</Button>
        </form>
      </template>
    </div>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.small { font-size: 13px; }
.orders, .lines { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
.row { display: grid; gap: 2px; text-align: left; width: 100%; background: var(--bg); border-radius: 16px; padding: 12px 14px; }
.top { display: flex; justify-content: space-between; gap: 8px; }
.chip-s { font-size: 12px; font-weight: 600; padding: 2px 10px; border-radius: 999px; background: #fff4e5; color: var(--warn); }
.chip-s.done { background: #e8f6ee; color: var(--ok); }
.lines li { display: flex; justify-content: space-between; gap: 10px; border-bottom: 1px solid var(--line); padding-bottom: 6px; }
.total { display: flex; justify-content: space-between; font-size: 18px; font-weight: 700; }
.code { font-size: 22px; font-weight: 800; }
.note { background: var(--bg); border-radius: 12px; padding: 10px 12px; overflow-wrap: anywhere; }
.error { color: var(--danger); font-size: 14px; }
.ok { color: var(--ok); font-size: 14px; }
.warn { background: #fff4e5; color: var(--warn); border-radius: 14px; padding: 10px 14px; font-size: 14px; }
.short { color: var(--danger); font-weight: 600; }
.actions { display: flex; gap: 8px; flex-wrap: wrap; }
.cancel { display: grid; gap: 8px; }
.cancel input { min-height: 48px; border-radius: 14px; border: 1px solid var(--line); padding: 0 14px; background: var(--bg); width: 100%; }
.chip-s.confirmed, .chip-s.ready { background: #e8f0fe; color: #1a56c4; }
.chip-s.cancelled, .chip-s.expired { background: var(--bg); color: var(--muted); }
a.pill { text-decoration: none; }
</style>
