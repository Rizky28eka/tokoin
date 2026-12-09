<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { formatRupiah } from '../lib/money'
import { BUCKET_LABEL, BUCKETS, fetchReceivables, markReminded, safeWhatsappUrl, type ReceivableRow, type ReceivablesReport } from '../lib/receivables'

const props = defineProps<{ online: boolean }>()
const emit = defineEmits<{ close: [] }>()

const report = ref<ReceivablesReport | null>(null)
const error = ref('')
const note = ref('')
const loading = ref(false)

const rows = computed(() => report.value?.customers ?? [])

async function load() {
  error.value = ''
  if (!props.online) return (error.value = 'Laporan piutang diambil dari server. Butuh sinyal internet.')
  loading.value = true
  try {
    report.value = await fetchReceivables()
  } catch (e) {
    if ((e as { status?: number }).status === 401) throw e
    error.value = 'Laporan piutang tidak bisa dimuat. Coba lagi.'
  } finally {
    loading.value = false
  }
}

async function copy(row: ReceivableRow) {
  note.value = ''
  try {
    await navigator.clipboard.writeText(row.message ?? '')
    note.value = `Pesan untuk ${row.name} disalin. Tempel di WhatsApp.`
  } catch {
    note.value = 'Tidak bisa menyalin. Pilih dan salin pesannya secara manual.'
  }
}

async function sent(row: ReceivableRow) {
  error.value = ''
  note.value = ''
  try {
    await markReminded(row.customer_id)
    row.last_reminded_at = new Date().toISOString()
    note.value = `Pengingat untuk ${row.name} ditandai terkirim.`
  } catch (e) {
    if ((e as { status?: number }).status === 401) throw e
    error.value = (e as Error).message
  }
}

const day = (iso: string) => iso.slice(0, 10)

onMounted(load)
</script>

<template>
  <div class="scrim" role="dialog" aria-modal="true" aria-label="Piutang">
    <div class="sheet">
      <header>
        <h2>Piutang</h2>
        <button class="link" @click="emit('close')">Tutup</button>
      </header>

      <p v-if="loading" class="muted" role="status">Memuat…</p>
      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <p v-if="note" role="status" class="ok">{{ note }}</p>

      <template v-if="report">
        <p class="muted small">Per {{ report.as_of }} · umur dihitung dari jatuh tempo</p>
        <dl class="buckets" aria-label="Umur piutang">
          <div v-for="b in BUCKETS" :key="b" :class="{ late: b !== 'current' }">
            <dt>{{ BUCKET_LABEL[b] }}</dt>
            <dd class="money">{{ formatRupiah(report.totals.buckets[b]) }}</dd>
          </div>
          <div class="total"><dt>Total piutang</dt><dd class="money">{{ formatRupiah(report.totals.receivable) }}</dd></div>
        </dl>
        <p v-if="report.totals.store_credit > 0" class="muted small">Kredit toko (kewajiban, tidak mengurangi piutang): {{ formatRupiah(report.totals.store_credit) }}</p>
        <p v-if="report.totals.overdue_without_phone > 0" class="warn" role="status">
          {{ report.totals.overdue_without_phone }} pelanggan menunggak tetapi belum punya nomor telepon; pesannya bisa disalin.
        </p>

        <p v-if="!rows.length" class="muted">Tidak ada utang pelanggan.</p>
        <ul class="people" aria-label="Pelanggan berutang">
          <li v-for="r in rows" :key="r.customer_id">
            <div class="top">
              <strong>{{ r.name }}</strong>
              <span class="money">{{ formatRupiah(r.balance) }}</span>
            </div>
            <p v-if="r.overdue > 0" class="late-note">
              Menunggak {{ formatRupiah(r.overdue) }} · telat {{ r.days_overdue }} hari
              <span v-if="r.last_reminded_at" class="muted"> · diingatkan {{ day(r.last_reminded_at) }}</span>
            </p>
            <p v-else class="muted small">Belum jatuh tempo</p>

            <div v-if="r.message" class="actions">
              <a v-if="safeWhatsappUrl(r.whatsapp_url)" class="pill ghost" :href="safeWhatsappUrl(r.whatsapp_url)!" target="_blank" rel="noopener noreferrer">Ingatkan lewat WhatsApp</a>
              <span v-else class="muted small">Belum ada nomor telepon.</span>
              <button class="pill ghost" @click="copy(r)">Salin pesan</button>
              <button class="pill ghost" @click="sent(r)">Tandai terkirim</button>
            </div>
          </li>
        </ul>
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
.link { color: var(--muted); text-decoration: underline; min-height: 44px; padding: 0 8px; }
.small { font-size: 13px; }
.buckets { margin: 0; display: grid; gap: 4px; }
.buckets div { display: flex; justify-content: space-between; }
.buckets .late dd { color: var(--warn); font-weight: 600; }
.buckets .total { font-size: 20px; font-weight: 700; border-top: 1px solid var(--line); padding-top: 6px; }
dt, dd { margin: 0; }
.people { list-style: none; margin: 0; padding: 0; display: grid; gap: 12px; }
.people li { display: grid; gap: 6px; border-bottom: 1px solid var(--line); padding-bottom: 12px; }
.top { display: flex; justify-content: space-between; gap: 8px; }
.late-note { color: var(--danger); font-size: 14px; }
.actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.actions .pill { text-decoration: none; display: inline-flex; align-items: center; }
.warn { background: #fff4e5; color: var(--warn); border-radius: 14px; padding: 10px 14px; font-size: 14px; }
.error { color: var(--danger); font-size: 14px; }
.ok { color: var(--ok); font-size: 14px; }
</style>
