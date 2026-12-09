<script setup lang="ts">
import { computed, ref } from 'vue'
import { formatRupiah } from '../lib/money'
import { quickCash, settle, type PayMethod, type PaymentInput, type PaymentRecord } from '../lib/payments'

const props = defineProps<{ total: number; qris: boolean; qrisImage: string | null; busy?: boolean }>()
const emit = defineEmits<{ confirm: [PaymentRecord[]]; close: [] }>()

const inputs = ref<PaymentInput[]>([])
const custom = ref('')
const qrisOpen = ref(false)
const qrisAmount = ref('')
const error = ref('')

const s = computed(() => settle(props.total, inputs.value))
const suggestions = computed(() => quickCash(s.value.remaining))

function add(method: PayMethod, amount: number) {
  error.value = ''
  const trial = settle(props.total, [...inputs.value, { method, amount }])
  if (trial.errors.length) {
    error.value = trial.errors[0].replace(/^Pembayaran \d+: /, '')
    return
  }
  inputs.value.push({ method, amount })
  custom.value = ''
  qrisOpen.value = false
}

function addCustom() {
  const n = Number(custom.value.replace(/\D/g, ''))
  if (!n) return (error.value = 'Masukkan jumlah uang yang diterima')
  add('cash', n)
}

function openQris() {
  qrisAmount.value = String(s.value.remaining)
  qrisOpen.value = true
}

function confirmQris() {
  const n = Number(qrisAmount.value.replace(/\D/g, ''))
  if (!n) return (error.value = 'Masukkan jumlah QRIS')
  add('qris', n)
}

const label = (p: PaymentRecord) => (p.method === 'cash' ? 'Tunai' : 'QRIS')
</script>

<template>
  <div class="scrim" role="dialog" aria-modal="true" aria-label="Pembayaran">
    <div class="sheet">
      <header>
        <h2>Pembayaran</h2>
        <button class="link" @click="emit('close')">Batal</button>
      </header>

      <dl class="sum">
        <div class="due"><dt>Total</dt><dd class="money">{{ formatRupiah(total) }}</dd></div>
        <div v-if="s.paid > 0"><dt>Dibayar</dt><dd class="money">{{ formatRupiah(s.paid) }}</dd></div>
        <div v-if="s.remaining > 0 && s.paid > 0" class="left"><dt>Sisa</dt><dd class="money">{{ formatRupiah(s.remaining) }}</dd></div>
        <div v-if="s.change > 0" class="change"><dt>Kembalian</dt><dd class="money">{{ formatRupiah(s.change) }}</dd></div>
      </dl>

      <ul v-if="s.payments.length" class="lines" aria-label="Pembayaran yang dicatat">
        <li v-for="(p, i) in s.payments" :key="i">
          <span>{{ label(p) }}<span v-if="p.method === 'cash' && p.change" class="muted"> · diterima {{ formatRupiah(p.tendered!) }}</span></span>
          <span class="money">{{ formatRupiah(p.amount) }}</span>
          <button class="link" :aria-label="`Hapus pembayaran ${i + 1}`" @click="inputs.splice(i, 1)">Hapus</button>
        </li>
      </ul>

      <template v-if="s.remaining > 0">
        <p class="muted label">Tunai diterima</p>
        <div class="quick">
          <button v-for="q in suggestions" :key="q" class="chip" @click="add('cash', q)">
            {{ q === s.remaining ? 'Uang pas' : formatRupiah(q) }}
          </button>
        </div>
        <form class="custom" @submit.prevent="addCustom">
          <input v-model="custom" inputmode="numeric" placeholder="Jumlah lain" aria-label="Jumlah tunai diterima" />
          <button class="pill ghost">Tunai</button>
        </form>

        <button v-if="qris && !qrisOpen" class="pill ghost wide" @click="openQris">QRIS</button>

        <section v-if="qrisOpen" class="qris" aria-label="QRIS">
          <img v-if="qrisImage" :src="qrisImage" alt="Kode QRIS toko" />
          <label>
            <span class="muted">Jumlah QRIS</span>
            <input v-model="qrisAmount" inputmode="numeric" aria-label="Jumlah QRIS" />
          </label>
          <p class="muted note">Pastikan pembayaran sudah masuk di aplikasi toko sebelum menekan tombol di bawah.</p>
          <button class="pill wide" @click="confirmQris">Pembayaran sudah masuk</button>
        </section>
      </template>

      <p v-if="error" role="alert" class="error">{{ error }}</p>

      <button class="pill wide" :disabled="!s.valid || busy" @click="emit('confirm', s.payments)">
        {{ s.valid ? 'Simpan penjualan' : `Kurang ${formatRupiah(s.remaining)}` }}
      </button>
    </div>
  </div>
</template>

<style scoped>
.scrim { position: fixed; inset: 0; background: rgb(0 0 0 / 0.5); display: grid; align-items: end; z-index: 25; }
.sheet { background: var(--card); border-radius: 28px 28px 0 0; padding: 20px; display: grid; gap: 12px; max-width: 560px; width: 100%; margin: 0 auto; max-height: 92dvh; overflow: auto; }
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
.link { color: var(--muted); text-decoration: underline; min-height: 44px; padding: 0 8px; }
.sum { margin: 0; display: grid; gap: 4px; }
.sum div { display: flex; justify-content: space-between; }
dt, dd { margin: 0; }
.due { font-size: 26px; font-weight: 700; }
.left dd { color: var(--warn); font-weight: 600; }
.change { font-size: 24px; font-weight: 700; color: var(--ok); background: #e8f6ee; border-radius: 14px; padding: 8px 12px; }
.lines { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
.lines li { display: grid; grid-template-columns: 1fr auto auto; gap: 8px; align-items: center; border-bottom: 1px solid var(--line); }
.label { margin: 4px 0 0; font-size: 14px; }
.quick { display: flex; flex-wrap: wrap; gap: 8px; }
.quick .chip { background: var(--bg); min-height: 48px; }
.custom { display: flex; gap: 8px; }
.custom input, .qris input { flex: 1; min-height: 52px; border-radius: 16px; border: 1px solid var(--line); padding: 0 16px; background: var(--bg); width: 100%; }
.qris { display: grid; gap: 10px; background: var(--bg); border-radius: 20px; padding: 14px; }
.qris img { width: 100%; max-height: 260px; object-fit: contain; background: #fff; border-radius: 14px; }
.qris label { display: grid; gap: 4px; }
.note { margin: 0; font-size: 13px; }
.error { color: var(--danger); margin: 0; font-size: 14px; }
</style>
