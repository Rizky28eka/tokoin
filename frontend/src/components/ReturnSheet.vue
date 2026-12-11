<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select'
import { computed, ref } from 'vue'
import type { ReturnRecord } from '../lib/db'
import { formatRupiah } from '../lib/money'
import {
  defaultRefunds, findSale, METHOD_LABEL, planReturn, refundErrors, saveReturn, splitRefunds,
  type Condition, type Method, type SaleView,
} from '../lib/returns'

const props = defineProps<{ userId: number; userName: string; deviceCode: string; windowDays: number }>()
const emit = defineEmits<{ saved: [ReturnRecord]; close: [] }>()

const receiptNo = ref('')
const view = ref<SaleView | null>(null)
const picks = ref<{ qty: number; condition: Condition }[]>([])
const cashText = ref<string | null>(null)
const error = ref('')
const busy = ref(false)

const digits = (s: string) => Number(s.replace(/\D/g, ''))

async function search() {
  error.value = ''
  view.value = null
  busy.value = true
  try {
    const found = await findSale(receiptNo.value, props.windowDays)
    if (!found) {
      error.value = 'Struk tidak ditemukan. Periksa nomornya, atau sinkronkan dulu bila struk dibuat di perangkat lain.'
      return
    }
    view.value = found
    picks.value = found.lines.map(() => ({ qty: 0, condition: 'resellable' as Condition }))
    cashText.value = null
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    busy.value = false
  }
}

const plan = computed(() => (view.value ? planReturn(view.value, picks.value.map((p, index) => ({ index, ...p })), new Date()) : null))

const defaultCash = computed(() => (plan.value ? Math.min(plan.value.total, plan.value.caps.cash) : 0))
const cash = computed(() => (cashText.value === null ? defaultCash.value : digits(cashText.value)))
const refunds = computed(() => {
  const total = plan.value?.total ?? 0
  const caps = plan.value?.caps ?? { cash: 0, qris: 0, kasbon: 0 }
  if (cashText.value === null) return defaultRefunds(total, caps)
  return splitRefunds(total, cash.value, caps)
})
// bagian tunai hanya berarti bila ada metode lain untuk sisanya
const canSplit = computed(() => !!plan.value && plan.value.caps.cash > 0 && plan.value.caps.qris + plan.value.caps.kasbon > 0)
const problems = computed(() => {
  if (!plan.value) return []
  const nothingPicked = picks.value.every((p) => p.qty === 0)
  const base = nothingPicked ? plan.value.errors.filter((e) => !e.startsWith('Pilih barang')) : plan.value.errors
  return [...base, ...(base.length || nothingPicked ? [] : refundErrors(plan.value.total, refunds.value, plan.value.caps))]
})
const ready = computed(() => !!plan.value && plan.value.total >= 0 && picks.value.some((p) => p.qty > 0) && problems.value.length === 0)

function step(i: number, d: number) {
  const line = view.value!.lines[i]
  const max = line.qty - line.returnedQty
  picks.value[i].qty = Math.max(0, Math.min(max, picks.value[i].qty + d))
  cashText.value = null
}

async function submit() {
  error.value = ''
  busy.value = true
  try {
    const rec = await saveReturn({
      view: view.value!,
      picks: picks.value.map((p, index) => ({ index, ...p })),
      refunds: refunds.value,
      cashierId: props.userId,
      cashierName: props.userName,
      deviceCode: props.deviceCode,
    })
    emit('saved', rec)
    emit('close')
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    busy.value = false
  }
}

const label = (m: Method) => METHOD_LABEL[m]
</script>

<template>
  <AppSheet label="Retur" @close="emit('close')">
    <div class="sheet grid content-start gap-3">
      <header>
        <h2>Retur barang</h2>
        <Button class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">Tutup</Button>
      </header>

      <form class="find" @submit.prevent="search">
        <Input v-model="receiptNo" placeholder="Nomor struk, mis. TKN-K1-20261209-0001" aria-label="Nomor struk" autocapitalize="characters" class="bg-background h-12" />
        <Button class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" :disabled="busy" variant="outline">Cari</Button>
      </form>

      <template v-if="view">
        <p class="muted note">
          {{ view.receiptNo }} · {{ formatRupiah(view.total) }} · batas retur {{ view.windowDays }} hari
          <span v-if="view.source === 'local'"> · data dari perangkat ini (retur di perangkat lain belum tentu terhitung)</span>
        </p>

        <ul class="lines">
          <li v-for="(l, i) in view.lines" :key="l.index">
            <div class="top">
              <strong>{{ l.name || `Barang ${l.itemId}` }}</strong>
              <span class="muted">dibeli {{ l.qty }}<span v-if="l.returnedQty"> · sudah diretur {{ l.returnedQty }}</span></span>
            </div>
            <div class="stepper">
              <Button class="icon-btn size-11 rounded-full text-xl" :aria-label="`Kurangi retur ${l.name}`" :disabled="picks[i].qty === 0" @click="step(i, -1)" variant="secondary">−</Button>
              <span class="qty" :aria-label="`Jumlah retur ${l.name}`">{{ picks[i].qty }}</span>
              <Button class="icon-btn size-11 rounded-full text-xl" :aria-label="`Tambah retur ${l.name}`" :disabled="picks[i].qty >= l.qty - l.returnedQty" @click="step(i, 1)" variant="secondary">+</Button>
              <NativeSelect v-if="picks[i].qty > 0" v-model="picks[i].condition" :aria-label="`Kondisi ${l.name}`" class="bg-background h-11">
                <NativeSelectOption value="resellable">Bisa dijual lagi</NativeSelectOption>
                <NativeSelectOption value="damaged">Rusak</NativeSelectOption>
              </NativeSelect>
              <span v-if="l.qty - l.returnedQty === 0" class="muted">sudah habis diretur</span>
            </div>
          </li>
        </ul>

        <dl v-if="plan && plan.total > 0" class="sum">
          <div class="due"><dt>Kembalikan ke pelanggan</dt><dd class="money">{{ formatRupiah(plan.total) }}</dd></div>
          <div v-for="r in refunds" :key="r.method"><dt>{{ label(r.method) }}</dt><dd class="money">{{ formatRupiah(r.amount) }}</dd></div>
        </dl>

        <label v-if="canSplit && plan && plan.total > 0" class="split">
          <span class="muted">Bagian tunai (sisanya QRIS, lalu potong utang kasbon)</span>
          <Input :model-value="cashText ?? String(defaultCash)" inputmode="numeric" aria-label="Bagian tunai" @input="cashText = ($event.target as HTMLInputElement).value" class="bg-background h-12" />
        </label>

        <ul v-if="problems.length" class="errors" role="alert">
          <li v-for="p in problems" :key="p">{{ p }}</li>
        </ul>
      </template>

      <p v-if="error" role="alert" class="error">{{ error }}</p>

      <Button v-if="view" class="pill wide h-12 rounded-full px-5 font-semibold h-14 w-full" :disabled="!ready || busy" @click="submit">Proses retur</Button>
    </div>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.find { display: flex; gap: 8px; }
.find input, .split input { flex: 1; min-height: 52px; border-radius: 16px; border: 1px solid var(--line); padding: 0 16px; background: var(--bg); min-width: 0; width: 100%; }
.note { font-size: 13px; }
.lines { list-style: none; margin: 0; padding: 0; display: grid; gap: 12px; }
.lines li { display: grid; gap: 6px; border-bottom: 1px solid var(--line); padding-bottom: 12px; }
.top { display: flex; justify-content: space-between; gap: 8px; flex-wrap: wrap; }
.stepper { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
.qty { min-width: 32px; text-align: center; font-weight: 600; }
.sum { margin: 0; display: grid; gap: 4px; }
.sum div { display: flex; justify-content: space-between; }
dt, dd { margin: 0; }
.due { font-size: 20px; font-weight: 700; }
.split { display: grid; gap: 4px; }
.errors { margin: 0; padding-left: 18px; color: var(--danger); font-size: 14px; }
.error { color: var(--danger); font-size: 14px; }
</style>
