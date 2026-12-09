<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { formatRupiah } from '../lib/money'
import { fetchInbox, fetchOrder, isUnauthorized, type Inbox, type OrderDetail } from '../lib/orders-inbox'
import { safeWhatsappUrl } from '../lib/receivables'

const props = defineProps<{ online: boolean }>()
const emit = defineEmits<{ close: [] }>()

const inbox = ref<Inbox | null>(null)
const open = ref<OrderDetail | null>(null)
const error = ref('')
const loading = ref(false)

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

const when = (iso: string) => iso.slice(0, 16).replace('T', ' ')
const STATUS: Record<string, string> = { new: 'Baru', confirmed: 'Dikonfirmasi', ready: 'Siap', done: 'Selesai', cancelled: 'Dibatalkan', expired: 'Kedaluwarsa' }

onMounted(load)
</script>

<template>
  <div class="scrim" role="dialog" aria-modal="true" aria-label="Pesanan masuk">
    <div class="sheet">
      <header>
        <h2>Pesanan masuk</h2>
        <button class="link" @click="emit('close')">Tutup</button>
      </header>

      <p v-if="loading" class="muted" role="status">Memuat…</p>
      <p v-if="error" role="alert" class="error">{{ error }}</p>

      <template v-if="inbox && !open">
        <p class="muted small">{{ inbox.summary.new ?? 0 }} pesanan baru</p>
        <p v-if="!inbox.data.length" class="muted">Belum ada pesanan.</p>
        <ul class="orders" aria-label="Daftar pesanan">
          <li v-for="o in inbox.data" :key="o.id">
            <button class="row" @click="show(o.id)">
              <span class="top"><strong>{{ o.code }}</strong><span class="chip-s" :class="o.status">{{ STATUS[o.status] ?? o.status }}</span></span>
              <span>{{ o.customer_name }} · {{ o.lines }} barang · <span class="money">{{ formatRupiah(o.total) }}</span></span>
              <span class="muted small">{{ when(o.created_at) }}</span>
            </button>
          </li>
        </ul>
      </template>

      <template v-if="open">
        <button class="link" @click="open = null">← Semua pesanan</button>
        <p class="code">{{ open.code }}</p>
        <p><strong>{{ open.customer_name }}</strong> · {{ open.customer_phone }}</p>
        <a v-if="safeWhatsappUrl(open.customer_whatsapp_url)" class="pill ghost" :href="safeWhatsappUrl(open.customer_whatsapp_url)!" target="_blank" rel="noopener noreferrer">Hubungi lewat WhatsApp</a>
        <ul class="lines" aria-label="Isi pesanan">
          <li v-for="l in open.lines" :key="`${l.name}-${l.unit}`">
            <span>{{ l.qty }} x {{ l.name }} <span class="muted">({{ l.unit }})</span></span>
            <span class="money">{{ formatRupiah(l.line_total) }}</span>
          </li>
        </ul>
        <p class="total"><span>Total</span><span class="money">{{ formatRupiah(open.total) }}</span></p>
        <p v-if="open.note" class="note">Catatan pelanggan: {{ open.note }}</p>
      </template>
    </div>
  </div>
</template>

<style scoped>
.scrim { position: fixed; inset: 0; background: rgb(0 0 0 / 0.5); display: grid; align-items: end; z-index: 28; }
.sheet { background: var(--card); border-radius: 28px 28px 0 0; padding: 20px; display: grid; gap: 12px; max-width: 560px; width: 100%; margin: 0 auto; max-height: 94dvh; overflow: auto; align-content: start; }
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.link { color: var(--muted); text-decoration: underline; min-height: 44px; padding: 0 8px; text-align: left; }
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
a.pill { text-decoration: none; }
</style>
