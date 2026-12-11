<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { computed, onMounted, ref } from 'vue'
import type { SaleRecord } from '../lib/db'
import { encodeEscPos } from '../lib/escpos'
import { formatRupiah } from '../lib/money'
import { receiptPdf } from '../lib/pdf'
import { PrintError, bluetoothSupported, printBluetooth } from '../lib/printer'
import { markIssued, nextIssueNo } from '../lib/receipt-log'
import { renderReceipt, whatsappLink, widthFor, type ReceiptShop } from '../lib/receipt'

const props = defineProps<{
  sale: SaleRecord
  units: Record<number, string>
  shop: Omit<ReceiptShop, 'width'>
  paperMm: number
  printerEnabled: boolean
  /** struk di shift yang masih terbuka dan belum void: boleh dibatalkan */
  canVoid?: boolean
}>()
const emit = defineEmits<{ close: []; void: [] }>()

const issueNo = ref(1)
const issued = ref(0)
const phone = ref('')
const message = ref('')
const error = ref('')
const busy = ref(false)

const change = computed(() => props.sale.payments.reduce((n, p) => n + (p.change ?? 0), 0))
const canPrint = computed(() => props.printerEnabled && bluetoothSupported())

const text = computed(() =>
  renderReceipt({
    sale: props.sale,
    cashierName: props.sale.cashierName,
    units: props.units,
    shop: { ...props.shop, width: widthFor(props.paperMm) },
    issueNo: issueNo.value,
  }),
)

onMounted(async () => {
  issueNo.value = await nextIssueNo(props.sale.id)
  issued.value = issueNo.value - 1
})

/** Dicatat hanya setelah berhasil; pemberian berikutnya otomatis menjadi SALINAN. */
async function done(msg: string) {
  issued.value = await markIssued(props.sale.id)
  issueNo.value = issued.value + 1
  message.value = msg
}

async function run(fn: () => Promise<void>) {
  error.value = ''
  message.value = ''
  busy.value = true
  try {
    // ambil nomor terbaru dari basis data: dua tab/layar tidak boleh sama-sama mencetak "asli"
    issueNo.value = await nextIssueNo(props.sale.id)
    await fn()
  } catch (e) {
    error.value = e instanceof PrintError && e.written > 0 ? `${(e as Error).message}. Struk mungkin tercetak sebagian.` : (e as Error).message
  } finally {
    busy.value = false
  }
}

const print = () =>
  run(async () => {
    await printBluetooth(encodeEscPos(text.value))
    await done('Struk dicetak.')
  })

const pdf = () =>
  run(async () => {
    const blob = new Blob([receiptPdf(text.value, props.paperMm === 80 ? 80 : 58) as BlobPart], { type: 'application/pdf' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `struk-${props.sale.receiptNo}.pdf`
    a.click()
    setTimeout(() => URL.revokeObjectURL(url), 10_000)
    await done('PDF diunduh.')
  })

const whatsapp = () =>
  run(async () => {
    const link = whatsappLink(phone.value, text.value)
    if (!link) throw new Error('Nomor WhatsApp tidak valid. Contoh: 0812 3456 7890')
    window.open(link, '_blank', 'noopener')
    await done('WhatsApp dibuka. Tekan kirim di sana.')
  })
</script>

<template>
  <AppSheet label="Struk" @close="emit('close')">
    <div class="sheet grid content-start gap-3">
      <header>
        <h2>Struk</h2>
        <Button class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">Selesai</Button>
      </header>

      <p v-if="sale.status === 'void'" class="voided" role="status">Penjualan ini dibatalkan (VOID).</p>
      <p v-if="change > 0 && sale.status !== 'void'" class="change">Kembalian <strong class="money">{{ formatRupiah(change) }}</strong></p>
      <p v-if="issued > 0" class="muted note">Sudah diberikan {{ issued }}×. Berikutnya bertanda SALINAN.</p>

      <pre class="paper" aria-label="Isi struk">{{ text }}</pre>

      <div class="actions">
        <Button v-if="canPrint" class="pill h-12 rounded-full px-5 font-semibold" :disabled="busy" @click="print">Cetak</Button>
        <Button class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" :disabled="busy" @click="pdf" variant="outline">PDF</Button>
      </div>

      <form class="wa" @submit.prevent="whatsapp">
        <Input v-model="phone" inputmode="tel" placeholder="Nomor WhatsApp pelanggan" aria-label="Nomor WhatsApp pelanggan" class="bg-background h-12" />
        <Button class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" :disabled="busy" variant="outline">WhatsApp</Button>
      </form>

      <Button v-if="canVoid && sale.status === 'completed'" class="pill ghost wide void-btn h-12 rounded-full px-5 font-semibold h-14 w-full bg-card" @click="emit('void')" variant="outline">Batalkan penjualan (void)</Button>

      <p v-if="message" role="status" class="ok">{{ message }}</p>
      <p v-if="error" role="alert" class="error">{{ error }}</p>
    </div>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
.change { margin: 0; font-size: 22px; background: #e8f6ee; color: var(--ok); border-radius: 14px; padding: 10px 14px; display: flex; justify-content: space-between; }
.note { margin: 0; font-size: 13px; }
.voided { margin: 0; background: #fde8e8; color: var(--danger); border-radius: 14px; padding: 10px 14px; font-weight: 700; }
.void-btn { color: var(--danger); }
.paper { margin: 0; background: #fafafa; border: 1px dashed var(--line); border-radius: 12px; padding: 12px; font: 12px/1.35 ui-monospace, Menlo, Consolas, monospace; overflow-x: auto; white-space: pre; }
.actions { display: flex; gap: 8px; }
.actions .pill { flex: 1; }
.wa { display: flex; gap: 8px; }
.wa input { flex: 1; min-height: 48px; border-radius: 16px; border: 1px solid var(--line); padding: 0 14px; background: var(--bg); min-width: 0; }
.ok { margin: 0; color: var(--ok); font-size: 14px; }
.error { margin: 0; color: var(--danger); font-size: 14px; }
</style>
