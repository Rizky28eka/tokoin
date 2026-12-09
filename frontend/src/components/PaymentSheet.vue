<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { requestCreditApproval } from '../lib/approvals'
import { creditCheck, viewCustomer } from '../lib/credit'
import type { LocalCustomer } from '../lib/db'
import { formatRupiah } from '../lib/money'
import { quickCash, settle, type PayMethod, type PaymentInput, type PaymentRecord } from '../lib/payments'

export interface PaymentContext {
  customer: { id: number; name: string } | null
  /** persetujuan PIN online; hanya bila kasbon melewati batas atau pelanggan menunggak */
  approvalToken: string | null
}

const props = withDefaults(
  defineProps<{
    total: number
    qris: boolean
    qrisImage: string | null
    busy?: boolean
    customers?: LocalCustomer[]
    customerDelta?: Map<number, number>
    online?: boolean
  }>(),
  { customers: () => [], customerDelta: () => new Map(), online: true },
)
const emit = defineEmits<{ confirm: [PaymentRecord[], PaymentContext]; close: [] }>()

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

const label = (p: PaymentRecord) => (p.method === 'cash' ? 'Tunai' : p.method === 'qris' ? 'QRIS' : 'Kasbon')

// ---- kasbon
const kasbonOpen = ref(false)
const customerQuery = ref('')
const picked = ref<LocalCustomer | null>(null)
const kasbonAmount = ref('')
const approval = ref<{ token: string; approverName: string } | null>(null)
const approverName = ref('')
const approverPin = ref('')
const approving = ref(false)
const approvalError = ref('')

const kasbonUsed = computed(() => inputs.value.some((i) => i.method === 'kasbon'))
const matches = computed(() => {
  const q = customerQuery.value.trim().toLowerCase()
  return props.customers.filter((c) => c.isActive && (!q || c.nameLower.includes(q))).slice(0, 6)
})
const typedAmount = computed(() => Number(kasbonAmount.value.replace(/\D/g, '')))
const check = computed(() => (picked.value && typedAmount.value > 0 ? creditCheck(picked.value, typedAmount.value, props.customerDelta, formatRupiah) : null))
const pickedView = computed(() => (picked.value ? viewCustomer(picked.value, props.customerDelta) : null))
const needsApproval = computed(() => !!check.value && !check.value.ok)

// persetujuan terikat ke pelanggan dan jumlah: berubah salah satunya, harus diminta ulang
watch([picked, typedAmount], () => {
  approval.value = null
  approvalError.value = ''
})
// kasbon dihapus dari daftar pembayaran: lepaskan pelanggan dan persetujuannya
watch(kasbonUsed, (used) => {
  if (!used) {
    approval.value = null
    picked.value = null
  }
})

function openKasbon() {
  error.value = ''
  kasbonAmount.value = String(s.value.remaining)
  customerQuery.value = ''
  picked.value = null
  kasbonOpen.value = true
}

function pickCustomer(c: LocalCustomer) {
  picked.value = c
  customerQuery.value = c.name
}

function useAvailable() {
  if (pickedView.value && pickedView.value.available > 0) kasbonAmount.value = String(Math.min(s.value.remaining, pickedView.value.available))
}

async function askApproval() {
  approvalError.value = ''
  if (!picked.value || !typedAmount.value) return
  if (!approverName.value.trim() || !approverPin.value) return (approvalError.value = 'Isi nama pengguna dan PIN Owner atau Manager.')
  approving.value = true
  try {
    approval.value = await requestCreditApproval({ username: approverName.value, pin: approverPin.value, customerId: picked.value.id, amount: typedAmount.value })
  } catch (e) {
    approvalError.value = (e as Error).message
  } finally {
    approverPin.value = '' // PIN tidak dibiarkan di layar maupun memori komponen
    approving.value = false
  }
}

function confirmKasbon() {
  error.value = ''
  if (!picked.value) return (error.value = 'Pilih pelanggan untuk kasbon')
  if (!typedAmount.value) return (error.value = 'Masukkan jumlah kasbon')
  if (check.value && !check.value.approvable) return (error.value = check.value.messages[0])
  if (needsApproval.value && !approval.value) return (error.value = 'Kasbon ini butuh persetujuan Owner atau Manager')
  const before = inputs.value.length
  add('kasbon', typedAmount.value)
  if (inputs.value.length > before) kasbonOpen.value = false
}

function confirm() {
  const kasbon = s.value.payments.some((p) => p.method === 'kasbon')
  emit('confirm', s.value.payments, {
    customer: kasbon && picked.value ? { id: picked.value.id, name: picked.value.name } : null,
    approvalToken: kasbon && needsApprovalAtConfirm.value ? (approval.value?.token ?? null) : null,
  })
}
// penilaian ulang saat menyimpan memakai jumlah kasbon yang benar-benar dicatat
const needsApprovalAtConfirm = computed(() => {
  const paid = s.value.payments.find((p) => p.method === 'kasbon')
  return !!picked.value && !!paid && !creditCheck(picked.value, paid.amount, props.customerDelta, formatRupiah).ok
})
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
        <button v-if="customers.length && !kasbonUsed && !kasbonOpen" class="pill ghost wide" @click="openKasbon">Kasbon</button>

        <section v-if="kasbonOpen" class="kasbon" aria-label="Kasbon">
          <label>
            <span class="muted">Pelanggan</span>
            <input v-model="customerQuery" aria-label="Cari pelanggan" autocomplete="off" placeholder="Ketik nama pelanggan" />
          </label>
          <ul v-if="!picked || picked.name !== customerQuery" class="people">
            <li v-for="c in matches" :key="c.id">
              <button class="chip" @click="pickCustomer(c)">{{ c.name }}</button>
            </li>
            <li v-if="!matches.length" class="muted">Tidak ada pelanggan yang cocok.</li>
          </ul>

          <template v-if="picked && pickedView">
            <p class="muted note">
              Utang {{ formatRupiah(pickedView.balance) }} · batas {{ formatRupiah(picked.creditLimit) }} · sisa batas {{ formatRupiah(pickedView.available) }}
            </p>
            <label>
              <span class="muted">Jumlah kasbon</span>
              <input v-model="kasbonAmount" inputmode="numeric" aria-label="Jumlah kasbon" />
            </label>
            <button v-if="pickedView.available > 0 && pickedView.available < s.remaining" class="chip" @click="useAvailable">
              Pakai sisa batas ({{ formatRupiah(pickedView.available) }})
            </button>

            <ul v-if="check && !check.ok" class="problems" role="alert">
              <li v-for="m in check.messages" :key="m">{{ m }}</li>
            </ul>

            <template v-if="needsApproval && check?.approvable">
              <p v-if="approval" class="ok" role="status">Disetujui oleh {{ approval.approverName }}.</p>
              <div v-else-if="online" class="approve">
                <p class="muted note">Butuh persetujuan PIN Owner atau Manager.</p>
                <input v-model="approverName" aria-label="Nama pengguna penyetuju" autocomplete="off" autocapitalize="none" placeholder="Nama pengguna penyetuju" />
                <input v-model="approverPin" type="password" inputmode="numeric" aria-label="PIN penyetuju" autocomplete="off" placeholder="PIN penyetuju" />
                <button class="pill ghost" :disabled="approving" @click="askApproval">{{ approving ? 'Memeriksa…' : 'Minta persetujuan' }}</button>
                <p v-if="approvalError" role="alert" class="error">{{ approvalError }}</p>
              </div>
              <p v-else class="muted note" role="alert">
                Tidak ada sinyal: persetujuan butuh internet. Kurangi jumlah kasbon{{ pickedView.available > 0 ? ` sampai ${formatRupiah(pickedView.available)}` : '' }} atau pakai metode lain.
              </p>
            </template>

            <button class="pill wide" :disabled="!typedAmount || (needsApproval && !approval)" @click="confirmKasbon">Pakai kasbon</button>
          </template>
        </section>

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

      <button class="pill wide" :disabled="!s.valid || busy" @click="confirm">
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
.kasbon { display: grid; gap: 10px; background: var(--bg); border-radius: 20px; padding: 14px; }
.kasbon label { display: grid; gap: 4px; }
.kasbon input { min-height: 48px; border-radius: 14px; border: 1px solid var(--line); padding: 0 14px; background: var(--card); width: 100%; }
.people { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
.problems { margin: 0; padding-left: 18px; color: var(--danger); font-size: 14px; }
.approve { display: grid; gap: 8px; }
.ok { margin: 0; color: var(--ok); font-weight: 600; }
.error { color: var(--danger); margin: 0; font-size: 14px; }
</style>
