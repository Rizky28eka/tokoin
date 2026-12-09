<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { db, type MovementRow, type ShiftRow } from '../lib/db'
import { formatDateTime } from '../lib/receipt'
import { formatRupiah } from '../lib/money'
import { addMovement, closeShift, openShift } from '../lib/shifts'

const props = defineProps<{ shift: ShiftRow | undefined; userId: number; deviceCode: string }>()
const emit = defineEmits<{ changed: []; close: [] }>()

const digits = (s: string) => Number(s.replace(/\D/g, ''))

const floatText = ref('')
const type = ref<'in' | 'out'>('out')
const amountText = ref('')
const reason = ref('')
const countedText = ref('')
const confirming = ref(false)
const movements = ref<MovementRow[]>([])
const error = ref('')
const message = ref('')
const closed = ref(false)

async function loadMovements() {
  movements.value = props.shift ? await db.movements.where('shiftId').equals(props.shift.id).sortBy('createdAt') : []
}
onMounted(loadMovements)

async function guard(fn: () => Promise<void>) {
  error.value = ''
  message.value = ''
  try {
    await fn()
  } catch (e) {
    error.value = (e as Error).message
  }
}

const open = () =>
  guard(async () => {
    if (floatText.value.trim() === '') throw new Error('Isi modal awal (uang di laci). Isi 0 bila kosong.')
    await openShift({ userId: props.userId, deviceCode: props.deviceCode, openingFloat: digits(floatText.value) })
    emit('changed')
    emit('close')
  })

const record = () =>
  guard(async () => {
    await addMovement({ userId: props.userId, type: type.value, amount: digits(amountText.value), reason: reason.value })
    amountText.value = ''
    reason.value = ''
    message.value = 'Tercatat.'
    await loadMovements()
    emit('changed')
  })

function askClose() {
  error.value = ''
  if (countedText.value.trim() === '') return (error.value = 'Hitung uang di laci lalu isi jumlahnya.')
  confirming.value = true
}

const doClose = () =>
  guard(async () => {
    await closeShift({ userId: props.userId, countedCash: digits(countedText.value) })
    closed.value = true
    confirming.value = false
    emit('changed')
  })
</script>

<template>
  <div class="scrim" role="dialog" aria-modal="true" aria-label="Shift">
    <div class="sheet">
      <header>
        <h2>Shift</h2>
        <button class="link" @click="emit('close')">Tutup jendela</button>
      </header>

      <!-- sudah ditutup -->
      <section v-if="closed">
        <p role="status" class="ok">Shift ditutup dan terkunci. Selisih kas dilaporkan ke pemilik.</p>
        <button class="pill wide" @click="emit('close')">Selesai</button>
      </section>

      <!-- belum ada shift: buka -->
      <form v-else-if="!shift" @submit.prevent="open">
        <p class="muted">Penjualan hanya bisa dicatat saat shift terbuka. Hitung uang di laci sekarang.</p>
        <label>
          <span>Modal awal (uang di laci)</span>
          <input v-model="floatText" inputmode="numeric" placeholder="0" aria-label="Modal awal" />
        </label>
        <p v-if="error" role="alert" class="error">{{ error }}</p>
        <button class="pill wide">Buka shift</button>
      </form>

      <!-- shift terbuka -->
      <template v-else>
        <p class="muted">Dibuka {{ formatDateTime(shift.openedAt) }} · modal {{ formatRupiah(shift.openingFloat) }}</p>

        <form class="move" @submit.prevent="record">
          <h3>Kas masuk / keluar</h3>
          <div class="seg" role="group" aria-label="Jenis kas">
            <button type="button" class="chip" :class="{ on: type === 'out' }" @click="type = 'out'">Keluar</button>
            <button type="button" class="chip" :class="{ on: type === 'in' }" @click="type = 'in'">Masuk</button>
          </div>
          <input v-model="amountText" inputmode="numeric" placeholder="Jumlah" aria-label="Jumlah kas" />
          <input v-model="reason" placeholder="Alasan (mis. bayar kurir)" aria-label="Alasan kas" maxlength="200" />
          <button class="pill ghost">Catat</button>
        </form>

        <ul v-if="movements.length" class="list" aria-label="Kas shift ini">
          <li v-for="m in movements" :key="m.id">
            <span>{{ m.type === 'in' ? 'Masuk' : 'Keluar' }} · {{ m.reason }}</span>
            <span class="money">{{ m.type === 'in' ? '+' : '-' }}{{ formatRupiah(m.amount) }}</span>
          </li>
        </ul>

        <form class="end" @submit.prevent="askClose">
          <h3>Tutup shift</h3>
          <p class="muted">Hitung semua uang di laci lalu isi jumlahnya. Jumlah yang seharusnya sengaja tidak ditampilkan.</p>
          <input v-model="countedText" inputmode="numeric" placeholder="Uang di laci" aria-label="Uang di laci" :disabled="confirming" />
          <button v-if="!confirming" class="pill">Tutup shift</button>
          <div v-else class="confirm" role="alertdialog" aria-label="Konfirmasi tutup shift">
            <p>Shift akan terkunci dan tidak bisa dibuka lagi. Lanjutkan?</p>
            <button type="button" class="pill ghost" @click="confirming = false">Batal</button>
            <button type="button" class="pill" @click="doClose">Ya, tutup shift</button>
          </div>
        </form>

        <p v-if="message" role="status" class="ok">{{ message }}</p>
        <p v-if="error" role="alert" class="error">{{ error }}</p>
      </template>
    </div>
  </div>
</template>

<style scoped>
.scrim { position: fixed; inset: 0; background: rgb(0 0 0 / 0.5); display: grid; align-items: end; z-index: 27; }
.sheet { background: var(--card); border-radius: 28px 28px 0 0; padding: 20px; display: grid; gap: 14px; max-width: 560px; width: 100%; margin: 0 auto; max-height: 94dvh; overflow: auto; }
header { display: flex; justify-content: space-between; align-items: center; }
h2, h3 { margin: 0; }
h2 { font-size: 20px; }
h3 { font-size: 16px; }
p { margin: 0; }
form { display: grid; gap: 10px; }
label { display: grid; gap: 6px; font-weight: 500; font-size: 14px; }
input { min-height: 52px; border-radius: 16px; border: 1px solid var(--line); padding: 0 16px; background: var(--bg); }
.link { color: var(--muted); text-decoration: underline; min-height: 44px; padding: 0 8px; }
.seg { display: flex; gap: 8px; }
.seg .chip { background: var(--bg); }
.seg .chip.on { background: var(--accent); }
.list { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; font-size: 14px; }
.list li { display: flex; justify-content: space-between; gap: 8px; border-bottom: 1px solid var(--line); padding: 4px 0; }
.end { border-top: 1px solid var(--line); padding-top: 14px; }
.confirm { display: grid; grid-template-columns: 1fr 1fr; gap: 8px; background: #fff4e5; border-radius: 16px; padding: 12px; }
.confirm p { grid-column: 1 / -1; color: var(--warn); font-weight: 600; }
.ok { color: var(--ok); }
.error { color: var(--danger); font-size: 14px; }
</style>
