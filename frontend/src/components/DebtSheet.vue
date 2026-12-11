<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { computed, ref, watch } from 'vue'
import { fetchOpenItems, payDebt, type OpenItems } from '../lib/debts'
import { pushOutbox } from '../lib/sync-push'
import type { LocalCustomer } from '../lib/db'
import { formatRupiah } from '../lib/money'

const props = defineProps<{ customers: LocalCustomer[]; online: boolean }>()
const emit = defineEmits<{ paid: [{ name: string; amount: number; applied: number; storeCreditAdded: number }]; close: [] }>()

const query = ref('')
const picked = ref<LocalCustomer | null>(null)
const open = ref<OpenItems | null>(null)
const amount = ref('')
const method = ref<'cash' | 'qris'>('cash')
const keepCredit = ref(false)
const error = ref('')
const busy = ref(false)
// satu id per percobaan: mengulang karena jaringan putus tidak boleh mencatat pembayaran dua kali
let clientId = crypto.randomUUID()

const matches = computed(() => {
  const q = query.value.trim().toLowerCase()
  return props.customers.filter((c) => c.isActive && (!q || c.nameLower.includes(q))).slice(0, 6)
})
const typed = computed(() => Number(amount.value.replace(/\D/g, '')))
const debt = computed(() => Math.max(0, open.value?.balance ?? 0))
const excess = computed(() => Math.max(0, typed.value - debt.value))

watch([typed, method, keepCredit, picked], () => (clientId = crypto.randomUUID()))

async function pick(c: LocalCustomer) {
  picked.value = c
  query.value = c.name
  error.value = ''
  open.value = null
  if (!props.online) return
  try {
    open.value = await fetchOpenItems(c.id)
    amount.value = String(Math.max(0, open.value.balance))
  } catch {
    error.value = 'Rincian utang tidak bisa dimuat. Periksa sinyal lalu pilih pelanggan lagi.'
  }
}

async function submit() {
  error.value = ''
  if (!picked.value || !typed.value) return (error.value = 'Pilih pelanggan dan isi jumlah pembayaran.')
  if (excess.value > 0 && !keepCredit.value) return (error.value = `Jumlah melebihi utang. Kurangi jadi ${formatRupiah(debt.value)} atau centang simpan kelebihan sebagai kredit toko.`)
  busy.value = true
  try {
    // tunai masuk laci shift yang harus sudah dikenal server: kirim antrean dulu (gagal jaringan tidak apa-apa)
    await pushOutbox().catch((e) => {
      if ((e as { status?: number }).status === 401) throw e
    })
    const r = await payDebt({ clientId, customerId: picked.value.id, amount: typed.value, method: method.value, keepCredit: keepCredit.value })
    emit('paid', { name: picked.value.name, amount: typed.value, applied: r.applied, storeCreditAdded: r.storeCreditAdded })
    emit('close')
  } catch (e) {
    if ((e as { status?: number }).status === 401) throw e
    error.value = (e as Error).message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <AppSheet label="Bayar utang" @close="emit('close')">
    <form class="sheet grid content-start gap-3" @submit.prevent="submit">
      <header>
        <h2>Bayar utang</h2>
        <Button type="button" class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">Tutup</Button>
      </header>

      <p v-if="!online" class="warn" role="alert">Pembayaran utang dicatat langsung di server (tunai masuk laci shift). Butuh sinyal internet.</p>

      <label>
        <span class="muted">Pelanggan</span>
        <Input v-model="query" aria-label="Cari pelanggan" autocomplete="off" placeholder="Ketik nama pelanggan" class="bg-background h-12" />
      </label>
      <ul v-if="!picked || picked.name !== query" class="people">
        <li v-for="c in matches" :key="c.id"><Button type="button" class="chip bg-card h-10 rounded-full px-4" @click="pick(c)" variant="outline">{{ c.name }}</Button></li>
        <li v-if="!matches.length" class="muted">Tidak ada pelanggan yang cocok.</li>
      </ul>

      <template v-if="picked && open">
        <p class="sum" aria-label="Rincian utang">
          <template v-if="open.balance > 0">Utang <strong class="money">{{ formatRupiah(open.balance) }}</strong></template>
          <template v-else-if="open.store_credit > 0">Kredit toko <strong class="money">{{ formatRupiah(open.store_credit) }}</strong> (tidak ada utang)</template>
          <template v-else>Tidak ada utang.</template>
        </p>
        <ul v-if="open.items.length" class="items" aria-label="Utang terbuka">
          <li v-for="i in open.items" :key="i.ref"><span>jatuh tempo {{ i.due_date }}</span><span class="money">{{ formatRupiah(i.open) }}</span></li>
        </ul>

        <label>
          <span class="muted">Jumlah dibayar</span>
          <Input v-model="amount" inputmode="numeric" aria-label="Jumlah dibayar" class="bg-background h-12" />
        </label>
        <div class="methods" role="radiogroup" aria-label="Metode">
          <Button type="button" class="chip h-10 rounded-full px-4" :class="{ on: method === 'cash' }" role="radio" :aria-checked="method === 'cash'" @click="method = 'cash'" :variant="method === 'cash' ? 'default' : 'outline'">Tunai</Button>
          <Button type="button" class="chip h-10 rounded-full px-4" :class="{ on: method === 'qris' }" role="radio" :aria-checked="method === 'qris'" @click="method = 'qris'" :variant="method === 'qris' ? 'default' : 'outline'">QRIS</Button>
        </div>
        <label v-if="excess > 0" class="check">
          <Checkbox v-model="keepCredit" aria-label="Simpan kelebihan sebagai kredit toko" />
          <span>Simpan kelebihan {{ formatRupiah(excess) }} sebagai kredit toko (dipakai otomatis untuk kasbon berikutnya)</span>
        </label>
      </template>

      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <Button class="pill wide h-12 rounded-full px-5 font-semibold h-14 w-full" :disabled="busy || !online || !picked || !open">{{ busy ? 'Mencatat…' : 'Catat pembayaran' }}</Button>
    </form>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.warn { background: #fff4e5; color: var(--warn); border-radius: 14px; padding: 10px 14px; font-size: 14px; }
label { display: grid; gap: 6px; font-weight: 500; font-size: 14px; }
.people, .items { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: 8px; }
.items { display: grid; gap: 4px; font-size: 14px; }
.items li { display: flex; justify-content: space-between; border-bottom: 1px solid var(--line); }
.sum { font-size: 18px; }
.methods { display: flex; gap: 8px; }
.check { display: flex; gap: 10px; align-items: start; font-weight: 400; }
.error { color: var(--danger); font-size: 14px; }
</style>
