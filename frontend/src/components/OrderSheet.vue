<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Button } from '@/components/ui/button'
import { Checkbox } from '@/components/ui/checkbox'
import { Input } from '@/components/ui/input'
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select'
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group'
import { computed, ref, watch } from 'vue'
import { cartTotal, MAX_QTY, setQty, toOrderLines, type CartLine } from '../lib/order-cart'
import { formatRupiah } from '../lib/money'
import { deliveryFee, OrderError, pickupDates, placeOrder, slotsFor, validateContact, validateFulfillment, type Fulfillment, type PlacedOrder } from '../lib/public-orders'
import { safeWhatsappUrl } from '../lib/receivables'

const props = defineProps<{ lines: CartLine[]; shop?: { pickup_slots?: string[]; zones?: { id: number; name: string; fee: number }[] } }>()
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

const slots = computed(() => props.shop?.pickup_slots ?? [])
const zones = computed(() => props.shop?.zones ?? [])
const dates = pickupDates()
const how = ref<Fulfillment>({ mode: 'pickup', date: dates[0], slot: '', zoneId: null, address: '' })
const availableSlots = computed(() => slotsFor(how.value.date, slots.value))
const fee = computed(() => deliveryFee(how.value, zones.value))
const total = computed(() => cartTotal(props.lines) + fee.value)
watch(() => props.lines, () => (clientId = crypto.randomUUID()), { deep: true })
watch([name, phone, note, consent], () => (clientId = crypto.randomUUID()))
watch(how, () => (clientId = crypto.randomUUID()), { deep: true })
watch(() => how.value.date, () => (how.value.slot = ''))

function step(line: CartLine, d: number) {
  emit('update:lines', setQty(props.lines, line, line.qty + d))
}

async function submit() {
  error.value = ''
  const contact = { name: name.value, phone: phone.value, note: note.value, consent: consent.value, website: website.value }
  const bad = validateContact(contact)
  if (bad) return (error.value = bad)
  if (!props.lines.length) return (error.value = 'Keranjang masih kosong.')
  const badHow = validateFulfillment(how.value, props.shop ?? {})
  if (badHow) return (error.value = badHow)

  busy.value = true
  try {
    done.value = await placeOrder({ clientId, contact, lines: toOrderLines(props.lines), fulfillment: how.value })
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
  <AppSheet label="Pesanan" @close="emit('close')">
    <div class="sheet grid content-start gap-3">
      <header>
        <h2>{{ done ? 'Pesanan tercatat' : 'Keranjang' }}</h2>
        <Button class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">{{ done ? 'Selesai' : 'Tutup' }}</Button>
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
        <p v-if="done.fulfillment === 'delivery'" class="muted" data-fulfilment>Diantar ke {{ done.delivery_zone }}: {{ done.address }} (ongkos {{ formatRupiah(done.delivery_fee ?? 0) }})</p>
        <p v-else-if="done.pickup_slot" class="muted" data-fulfilment>Diambil {{ done.pickup_date }} pukul {{ done.pickup_slot.replace('-', ' sampai ') }}</p>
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
              <Button type="button" class="icon-btn size-11 rounded-full text-xl" :aria-label="`Kurangi ${l.name}`" @click="step(l, -1)" variant="secondary">−</Button>
              <span class="qty" :aria-label="`Jumlah ${l.name}`">{{ l.qty }}</span>
              <Button type="button" class="icon-btn size-11 rounded-full text-xl" :aria-label="`Tambah ${l.name}`" :disabled="l.qty >= MAX_QTY" @click="step(l, 1)" variant="secondary">+</Button>
            </div>
          </li>
        </ul>
        <fieldset v-if="lines.length && (slots.length || zones.length)" class="how">
          <legend>Pengambilan</legend>
          <RadioGroup v-if="zones.length" v-model="how.mode" class="gap-2">
            <label class="check"><RadioGroupItem value="pickup" aria-label="Ambil di toko" /><span>Ambil di toko</span></label>
            <label class="check"><RadioGroupItem value="delivery" aria-label="Antar ke alamat" /><span>Antar ke alamat</span></label>
          </RadioGroup>
          <template v-if="how.mode === 'pickup' && slots.length">
            <label><span>Tanggal ambil</span>
              <NativeSelect v-model="how.date" aria-label="Tanggal ambil" class="bg-background h-11"><NativeSelectOption v-for="d in dates" :key="d" :value="d">{{ d }}</NativeSelectOption></NativeSelect></label>
            <label><span>Jam ambil</span>
              <NativeSelect v-model="how.slot" aria-label="Jam ambil" class="bg-background h-11">
                <NativeSelectOption value="" disabled>Pilih jam</NativeSelectOption>
                <NativeSelectOption v-for="s in availableSlots" :key="s" :value="s">{{ s.replace('-', ' sampai ') }}</NativeSelectOption>
              </NativeSelect></label>
            <p v-if="!availableSlots.length" class="muted small">Tidak ada jam ambil tersisa hari ini; pilih tanggal lain.</p>
          </template>
          <template v-if="how.mode === 'delivery'">
            <label><span>Zona antar</span>
              <NativeSelect v-model="how.zoneId" aria-label="Zona antar" class="bg-background h-11">
                <NativeSelectOption :value="null" disabled>Pilih zona</NativeSelectOption>
                <NativeSelectOption v-for="z in zones" :key="z.id" :value="z.id">{{ z.name }} (ongkos {{ formatRupiah(z.fee) }})</NativeSelectOption>
              </NativeSelect></label>
            <label><span>Alamat lengkap</span><Input v-model="how.address" maxlength="200" autocomplete="street-address" aria-label="Alamat antar" class="bg-background h-12" /></label>
          </template>
        </fieldset>
        <p v-if="lines.length && fee > 0" class="total small-total"><span>Ongkos antar</span><span class="money">{{ formatRupiah(fee) }}</span></p>
        <p v-if="lines.length" class="total"><span>Perkiraan total</span><span class="money">{{ formatRupiah(total) }}</span></p>
        <p v-if="lines.length" class="muted small">Harga akhir dihitung toko saat pesanan dikirim.</p>

        <template v-if="lines.length">
          <label><span>Nama</span><Input v-model="name" maxlength="100" autocomplete="name" aria-label="Nama" class="bg-background h-12" /></label>
          <label><span>Nomor WhatsApp</span><Input v-model="phone" inputmode="tel" maxlength="30" autocomplete="tel" placeholder="0812xxxxxxx" aria-label="Nomor WhatsApp" class="bg-background h-12" /></label>
          <label><span>Catatan (boleh kosong)</span><Input v-model="note" maxlength="200" aria-label="Catatan" class="bg-background h-12" /></label>
          <!-- honeypot: tidak terlihat dan tidak bisa difokuskan oleh manusia -->
          <input v-model="website" class="hp" tabindex="-1" autocomplete="off" aria-hidden="true" name="website" />
          <label class="check">
            <Checkbox v-model="consent" aria-label="Setuju nama dan nomor dipakai untuk memproses pesanan" />
            <span>Saya setuju toko memakai nama dan nomor saya untuk memproses pesanan ini.</span>
          </label>
        </template>

        <p v-if="error" class="error" role="alert">{{ error }}</p>
        <Button v-if="lines.length" class="pill wide h-12 rounded-full px-5 font-semibold h-14 w-full" :disabled="busy">{{ busy ? 'Mengirim…' : 'Kirim pesanan' }}</Button>
      </form>
    </div>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.form { display: grid; gap: 12px; }
.lines { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.lines li { display: flex; justify-content: space-between; gap: 10px; align-items: center; border-bottom: 1px solid var(--line); padding-bottom: 8px; }
.what { display: grid; gap: 2px; min-width: 0; }
.what strong { overflow-wrap: anywhere; }
.small { font-size: 12px; }
.stepper { display: flex; align-items: center; gap: 8px; }
.qty { min-width: 28px; text-align: center; font-weight: 600; }
.total { display: flex; justify-content: space-between; font-size: 18px; font-weight: 700; }
.code { font-size: 28px; font-weight: 800; letter-spacing: 1px; text-align: center; background: var(--bg); border-radius: 16px; padding: 14px; user-select: all; }
label { display: grid; gap: 6px; font-weight: 500; font-size: 14px; }
fieldset.how { border: 1px solid var(--line); border-radius: 14px; padding: 10px 14px; display: grid; gap: 10px; margin: 0; }
.small-total { font-size: 14px; font-weight: 500; }
.hp { position: absolute; left: -9999px; width: 1px; height: 1px; opacity: 0; pointer-events: none; }
.check { display: flex; gap: 10px; align-items: start; font-weight: 400; }
.error { color: var(--danger); font-size: 14px; }
a.pill { text-decoration: none; }
</style>
