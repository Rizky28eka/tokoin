<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select'
import { Table, TableBody, TableCell, TableFooter, TableHead, TableHeader, TableRow } from '@/components/ui/table'
import { computed, onMounted, ref, watch } from 'vue'
import {
  fetchCsv, fetchReport, formatCell, rangePreset, REPORTS, reportPdf, visibleColumns,
  type ReportData, type ReportKind,
} from '../lib/reports'

const props = defineProps<{ online: boolean; role: string }>()
const emit = defineEmits<{ close: [] }>()

const kinds = computed(() => (Object.keys(REPORTS) as ReportKind[]).filter((k) => !REPORTS[k].ownerOnly || props.role === 'owner'))
const kind = ref<ReportKind>('sales')
const preset = ref<'today' | 'week' | 'month'>('week')
const range = ref(rangePreset('week'))
const group = ref<'day' | 'month'>('day')
const days = ref(60)
const view = ref<'item' | 'category' | 'best' | 'slow'>('best')
const data = ref<ReportData | null>(null)
const loading = ref(false)
const error = ref('')

const def = computed(() => REPORTS[kind.value])
const title = computed(() => (def.value.ranged ? `${def.value.title} ${range.value.from} s/d ${range.value.to}` : def.value.title))

const shown = computed<ReportData | null>(() => {
  const d = data.value
  if (!d) return null
  if (kind.value !== 'items') return d
  if (view.value === 'category') return { ...d, rows: d.by_category ?? [] }
  // terlaris = jumlah terjual terbanyak; penjual lambat = paling sedikit (barang tanpa penjualan ikut, itu intinya)
  const rows = [...d.rows].sort((a, b) => (Number(b.qty_sold) - Number(a.qty_sold)) * (view.value === 'slow' ? -1 : 1))
  return { ...d, rows }
})
const columns = computed(() => {
  if (!shown.value) return []
  const cols = visibleColumns(kind.value, view.value === 'category' && data.value ? { ...shown.value, rows: shown.value.rows } : shown.value)
  // ringkasan per kategori tidak punya nama barang/stok: tampilkan kolom yang ada saja
  return view.value === 'category' ? [{ key: 'category', label: 'Kategori', fmt: 'text' as const }, ...cols.filter((c) => c.key !== 'category' && c.key !== 'name' && c.key !== 'stock_qty' && c.key !== 'cost_incomplete')] : cols
})

async function load() {
  error.value = ''
  data.value = null
  if (!props.online) return (error.value = 'Laporan dihitung di server. Butuh sinyal internet.')
  loading.value = true
  try {
    data.value = await fetchReport(kind.value, { ...range.value, group: group.value, days: days.value })
  } catch (e) {
    if ((e as { status?: number }).status === 401) throw e
    error.value = (e as { detail?: string }).detail ?? 'Laporan tidak bisa dimuat. Coba lagi.'
  } finally {
    loading.value = false
  }
}

function save(blob: Blob, name: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = name
  a.click()
  setTimeout(() => URL.revokeObjectURL(url), 10_000)
}

async function csv() {
  error.value = ''
  try {
    save(await fetchCsv(kind.value, { ...range.value, group: group.value, days: days.value }), `laporan-${kind.value}.csv`)
  } catch (e) {
    if ((e as { status?: number }).status === 401) throw e
    error.value = 'CSV tidak bisa diunduh. Coba lagi.'
  }
}

function pdf() {
  if (!shown.value) return
  save(new Blob([reportPdf(kind.value, shown.value, title.value) as BlobPart], { type: 'application/pdf' }), `laporan-${kind.value}.pdf`)
}

function pickPreset(p: 'today' | 'week' | 'month') {
  preset.value = p
  range.value = rangePreset(p)
}

watch([kind, range, group, days], load, { deep: true })
onMounted(load)
</script>

<template>
  <AppSheet label="Laporan" class="max-w-[760px]" @close="emit('close')">
    <div class="sheet grid content-start gap-3">
      <header>
        <h2>Laporan</h2>
        <Button class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">Tutup</Button>
      </header>

      <div class="tabs" role="tablist" aria-label="Jenis laporan">
        <Button v-for="k in kinds" :key="k" role="tab" class="chip h-10 rounded-full px-4" :class="{ on: kind === k }" :aria-selected="kind === k" @click="kind = k" :variant="kind === k ? 'default' : 'outline'">{{ REPORTS[k].title }}</Button>
      </div>

      <div v-if="def.ranged" class="filters">
        <Button v-for="p in (['today', 'week', 'month'] as const)" :key="p" class="chip h-10 rounded-full px-4" :class="{ on: preset === p }" @click="pickPreset(p)" :variant="preset === p ? 'default' : 'outline'">
          {{ p === 'today' ? 'Hari ini' : p === 'week' ? '7 hari' : 'Bulan ini' }}
        </Button>
        <label>Dari <Input v-model="range.from" type="date" aria-label="Dari tanggal" class="h-10 w-auto" /></label>
        <label>Sampai <Input v-model="range.to" type="date" aria-label="Sampai tanggal" class="h-10 w-auto" /></label>
        <label v-if="kind === 'sales'">Per
          <NativeSelect v-model="group" aria-label="Kelompokkan" class="bg-background h-11"><NativeSelectOption value="day">hari</NativeSelectOption><NativeSelectOption value="month">bulan</NativeSelectOption></NativeSelect>
        </label>
        <label v-if="kind === 'items'">Tampilan
          <NativeSelect v-model="view" aria-label="Tampilan barang" class="bg-background h-11">
            <NativeSelectOption value="best">Terlaris</NativeSelectOption><NativeSelectOption value="slow">Paling lambat</NativeSelectOption><NativeSelectOption value="category">Per kategori</NativeSelectOption>
          </NativeSelect>
        </label>
      </div>
      <div v-else-if="kind === 'dead-stock'" class="filters">
        <label>Tidak laku dalam <NativeSelect v-model="days" aria-label="Hari" class="bg-background h-11"><NativeSelectOption :value="30">30</NativeSelectOption><NativeSelectOption :value="60">60</NativeSelectOption><NativeSelectOption :value="90">90</NativeSelectOption><NativeSelectOption :value="180">180</NativeSelectOption></NativeSelect> hari</label>
      </div>

      <p v-if="loading" class="muted" role="status">Memuat…</p>
      <p v-if="error" role="alert" class="error">{{ error }}</p>

      <template v-if="shown">
        <p v-if="!shown.rows.length" class="muted">Tidak ada data pada rentang ini.</p>
        <div v-else class="scroll">
          <Table>
            <TableHeader><TableRow><TableHead v-for="c in columns" :key="c.key" :class="{ num: c.fmt !== 'text' && c.fmt !== 'date' }">{{ c.label }}</TableHead></TableRow></TableHeader>
            <TableBody>
              <TableRow v-for="(r, i) in shown.rows" :key="i">
                <TableCell v-for="c in columns" :key="c.key" :class="{ num: c.fmt !== 'text' && c.fmt !== 'date' }">{{ formatCell(r[c.key], c.fmt) }}</TableCell>
              </TableRow>
            </TableBody>
            <TableFooter v-if="shown.totals && view !== 'category'">
              <TableRow>
                <TableHead v-for="(c, i) in columns" :key="c.key" :class="{ num: i > 0 }">{{ i === 0 ? 'Total' : c.key in shown.totals ? formatCell(shown.totals[c.key], c.fmt) : '' }}</TableHead>
              </TableRow>
            </TableFooter>
          </Table>
        </div>
        <p v-if="kind === 'items' && data?.totals?.cost_incomplete" class="warn" role="status">Sebagian penjualan lama belum punya biaya tercatat, jadi margin barang itu lebih besar dari sebenarnya.</p>
        <dl v-if="kind === 'sales' && data?.payments && Object.keys(data.payments).length" class="pay" aria-label="Metode pembayaran">
          <div v-for="(amount, m) in data.payments" :key="m"><dt>{{ m === 'cash' ? 'Tunai' : m === 'qris' ? 'QRIS' : 'Kasbon' }}</dt><dd class="money">{{ formatCell(amount, 'rupiah') }}</dd></div>
        </dl>
        <div class="actions">
          <Button class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" :disabled="!shown.rows.length" @click="csv" variant="outline">Unduh CSV</Button>
          <Button class="pill ghost h-12 rounded-full px-5 font-semibold bg-card" :disabled="!shown.rows.length" @click="pdf" variant="outline">Unduh PDF</Button>
        </div>
      </template>
    </div>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.tabs, .filters, .actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
.filters label { display: inline-flex; gap: 6px; align-items: center; font-size: 14px; }
.scroll { overflow-x: auto; }
.num { text-align: right; font-variant-numeric: tabular-nums; }
.pay { margin: 0; display: grid; gap: 4px; }
.pay div { display: flex; justify-content: space-between; }
dt, dd { margin: 0; }
.warn { background: #fff4e5; color: var(--warn); border-radius: 14px; padding: 10px 14px; font-size: 14px; }
.error { color: var(--danger); font-size: 14px; }
</style>
