<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { ref } from 'vue'
import type { SaleRecord, VoidRecord } from '../lib/db'
import { formatRupiah } from '../lib/money'
import { requestApproval } from '../lib/approvals'
import { pushOutbox } from '../lib/sync-push'
import { voidSale } from '../lib/voids'

const props = defineProps<{ sale: SaleRecord; userId: number; deviceCode: string }>()
const emit = defineEmits<{ voided: [VoidRecord]; close: [] }>()

const reason = ref('')
const approver = ref('')
const pin = ref('')
const error = ref('')
const busy = ref(false)

async function submit() {
  error.value = ''
  if (!reason.value.trim()) return (error.value = 'Alasan void wajib diisi.')
  if (!approver.value.trim() || !pin.value) return (error.value = 'Isi nama pengguna dan PIN Owner atau Manager.')

  busy.value = true
  try {
    // server harus sudah tahu struknya sebelum bisa menyetujui void; kirim antrean dulu (gagal jaringan tidak apa-apa)
    await pushOutbox().catch((e) => {
      if ((e as { status?: number }).status === 401) throw e
    })
    const approval = await requestApproval({ username: approver.value, pin: pin.value, saleId: props.sale.id })
    const rec = await voidSale({ saleId: props.sale.id, reason: reason.value, approval, cashierId: props.userId, deviceCode: props.deviceCode })
    emit('voided', rec)
    emit('close')
  } catch (e) {
    error.value = (e as Error).message
  } finally {
    pin.value = '' // PIN tidak dibiarkan di layar maupun memori komponen
    busy.value = false
  }
}
</script>

<template>
  <AppSheet label="Void penjualan" @close="emit('close')">
    <form class="sheet grid content-start gap-3" @submit.prevent="submit">
      <header>
        <h2>Batalkan penjualan</h2>
        <Button type="button" class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">Tutup</Button>
      </header>

      <p class="warn">
        {{ sale.receiptNo }} · {{ formatRupiah(sale.total) }}<br />
        Seluruh penjualan dibatalkan dan uangnya dikembalikan. Struk tetap tercatat dengan tanda VOID. Butuh persetujuan PIN Owner atau Manager dan sinyal internet.
      </p>

      <label>
        <span>Alasan</span>
        <Input v-model="reason" maxlength="200" placeholder="mis. salah input barang" aria-label="Alasan void" class="bg-background h-12" />
      </label>
      <label>
        <span>Nama pengguna penyetuju</span>
        <Input v-model="approver" autocomplete="off" autocapitalize="none" aria-label="Nama pengguna penyetuju" class="bg-background h-12" />
      </label>
      <label>
        <span>PIN penyetuju</span>
        <Input v-model="pin" type="password" inputmode="numeric" autocomplete="off" aria-label="PIN penyetuju" class="bg-background h-12" />
      </label>

      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <Button class="pill wide h-12 rounded-full px-5 font-semibold h-14 w-full" :disabled="busy">{{ busy ? 'Memeriksa…' : 'Minta persetujuan dan batalkan' }}</Button>
    </form>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.warn { background: #fff4e5; color: var(--warn); border-radius: 14px; padding: 10px 14px; font-size: 14px; }
label { display: grid; gap: 6px; font-weight: 500; font-size: 14px; }
.error { color: var(--danger); font-size: 14px; }
</style>
