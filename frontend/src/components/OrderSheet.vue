<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { cartTotal, MAX_QTY, setQty, toOrderLines, type CartLine } from '../lib/order-cart'
import { formatRupiah } from '../lib/money'
import { OrderError, placeOrder, validateContact, type PlacedOrder } from '../lib/public-orders'
import { safeWhatsappUrl } from '../lib/receivables'

const props = defineProps<{ lines: CartLine[] }>()
const emit = defineEmits<{ 'update:lines': [CartLine[]]; placed: []; close: [] }>()

const name = ref('')
const phone = ref('')
const note = ref('')
const consent = ref(false)
const website = ref('') // honeypot
const error = ref('')
const busy = ref(false)
const done = ref<PlacedOrder | null>(null)
// satu id per percobaan: mengulang karena jaringan putus tidak boleh mencatat pesanan dua kali
let clientId = crypto.randomUUID()

const total = computed(() => cartTotal(props.lines))
watch(() => props.lines, () => (clientId = crypto.randomUUID()), { deep: true })
watch([name, phone, note, consent], () => (clientId = crypto.randomUUID()))

function step(line: CartLine, d: number) {
  emit('update:lines', setQty(props.lines, line, line.qty + d))
}

async function submit() {
  error.value = ''
  const contact = { name: name.value, phone: phone.value, note: note.value, consent: consent.value, website: website.value }
  const bad = validateContact(contact)
  if (bad) return (error.value = bad)
  if (!props.lines.length) return (error.value = 'Keranjang masih kosong.')

  busy.value = true
  try {
    done.value = await placeOrder({ clientId, contact, lines: toOrderLines(props.lines) })
    emit('placed') // keranjang dikosongkan; nama dan nomor tidak disimpan di perangkat
  } catch (e) {
    error.value = e instanceof OrderError ? e.message : 'Pesanan belum bisa dikirim. Coba lagi.'
  } finally {
    busy.value = false
  }
}

const waUrl = computed(() => safeWhatsappUrl(done.value?.whatsapp_url ?? null))
</script>

<template>
  <div class="scrim" role="dialog" aria-modal="true" aria-label="Pesanan">
    <div class="sheet">
      <header>
        <h2>{{ done ? 'Pesanan tercatat' : 'Keranjang' }}</h2>
        <button class="link" @click="emit('close')">{{ done ? 'Selesai' : 'Tutup' }}</button>
      </header>

      <template v-if="done">
        <p class="code" aria-label="Kode pesanan">{{ done.code }}</p>
        <p class="muted">Simpan kode ini. Toko akan mengonfirmasi ketersediaan barang.</p>
        <ul class="lines" aria-label="Isi pesanan">
          <li v-for="l in done.lines" :key="`${l.name}-${l.unit}`">
            <span>{{ l.qty }} x {{ l.name }} <span class="muted">({{ l.unit }})</span></span>
            <span class="money">{{ formatRupiah(l.line_total) }}</span>
          </li>
        </ul>
        <p class="total"><span>Total</span><span class="money">{{ formatRupiah(done.total) }}</span></p>
        <a v-if="waUrl" class="pill wide" :href="waUrl" target="_blank" rel="noopener noreferrer">Lanjut ke WhatsApp</a>
        <p v-else class="muted">Toko akan menghubungi Anda lewat nomor yang Anda berikan.</p>
      </template>

      <form v-else class="form" @submit.prevent="submit">
        <p v-if="!lines.length" class="muted">Keranjang masih kosong.</p>
        <ul v-else class="lines" aria-label="Isi keranjang">
          <li v-for="l in lines" :key="`${l.publicId}-${l.unit}`">
            <div class="what">
              <strong>{{ l.name }}</strong>
              <span class="muted small">{{ l.unit }} · {{ formatRupiah(l.unitPrice) }}</span>
            </div>
            <div class="stepper">
              <button type="button" class="icon-btn" :aria-label="`Kurangi ${l.name}`" @click="step(l, -1)">−</button>
              <span class="qty" :aria-label="`Jumlah ${l.name}`">{{ l.qty }}</span>
              <button type="button" class="icon-btn" :aria-label="`Tambah ${l.name}`" :disabled="l.qty >= MAX_QTY" @click="step(l, 1)">+</button>
            </div>
          </li>
        </ul>
        <p v-if="lines.length" class="total"><span>Perkiraan total</span><span class="money">{{ formatRupiah(total) }}</span></p>
        <p v-if="lines.length" class="muted small">Harga akhir dihitung toko saat pesanan dikirim.</p>

        <template v-if="lines.length">
          <label><span>Nama</span><input v-model="name" maxlength="100" autocomplete="name" aria-label="Nama" /></label>
          <label><span>Nomor WhatsApp</span><input v-model="phone" inputmode="tel" maxlength="30" autocomplete="tel" placeholder="0812xxxxxxx" aria-label="Nomor WhatsApp" /></label>
          <label><span>Catatan (boleh kosong)</span><input v-model="note" maxlength="200" aria-label="Catatan" /></label>
          <!-- honeypot: tidak terlihat dan tidak bisa difokuskan oleh manusia -->
          <input v-model="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true" name="website" />
          <label class="check">
            <input v-model="consent" type="checkbox" aria-label="Setuju nama dan nomor dipakai untuk memproses pesanan" />
            <span>Saya setuju toko memakai nama dan nomor saya untuk memproses pesanan ini.</span>
          </label>
        </template>

        <p v-if="error" class="error" role="alert">{{ error }}</p>
        <button v-if="lines.length" class="pill wide" :disabled="busy">{{ busy ? 'Mengirim…' : 'Kirim pesanan' }}</button>
      </form>
    </div>
  </div>
</template>

<style scoped>
.scrim { position: fixed; inset: 0; background: rgb(0 0 0 / 0.5); display: grid; align-items: end; z-index: 30; }
.sheet { background: var(--card); border-radius: 28px 28px 0 0; padding: 20px; display: grid; gap: 12px; max-width: 560px; width: 100%; margin: 0 auto; max-height: 94dvh; overflow: auto; align-content: start; }
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.link { color: var(--muted); text-decoration: underline; min-height: 44px; padding: 0 8px; }
.form { display: grid; gap: 12px; }
.lines { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.lines li { display: flex; justify-content: space-between; gap: 10px; align-items: center; border-bottom: 1px solid var(--line); padding-bottom: 8px; }
.what { display: grid; gap: 2px; min-width: 0; }
.what strong { overflow-wrap: anywhere; }
.small { font-size: 12px; }
.stepper { display: flex; align-items: center; gap: 8px; }
.stepper .icon-btn { background: var(--bg); font-size: 22px; }
.qty { min-width: 28px; text-align: center; font-weight: 600; }
.total { display: flex; justify-content: space-between; font-size: 18px; font-weight: 700; }
.code { font-size: 28px; font-weight: 800; letter-spacing: 1px; text-align: center; background: var(--bg); border-radius: 16px; padding: 14px; user-select: all; }
label { display: grid; gap: 6px; font-weight: 500; font-size: 14px; }
input:not([type='checkbox']) { min-height: 48px; border-radius: 14px; border: 1px solid var(--line); padding: 0 14px; background: var(--bg); width: 100%; }
.hp { position: absolute; left: -9999px; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
.check { display: flex; gap: 10px; align-items: start; font-weight: 400; }
.error { color: var(--danger); font-size: 14px; }
a.pill { text-decoration: none; }
</style>
