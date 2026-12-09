<script setup lang="ts">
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
  <div class="scrim" role="dialog" aria-modal="true" aria-label="Void penjualan">
    <form class="sheet" @submit.prevent="submit">
      <header>
        <h2>Batalkan penjualan</h2>
        <button type="button" class="link" @click="emit('close')">Tutup</button>
      </header>

      <p class="warn">
        {{ sale.receiptNo }} · {{ formatRupiah(sale.total) }}<br />
        Seluruh penjualan dibatalkan dan uangnya dikembalikan. Struk tetap tercatat dengan tanda VOID. Butuh persetujuan PIN Owner atau Manager dan sinyal internet.
      </p>

      <label>
        <span>Alasan</span>
        <input v-model="reason" maxlength="200" placeholder="mis. salah input barang" aria-label="Alasan void" />
      </label>
      <label>
        <span>Nama pengguna penyetuju</span>
        <input v-model="approver" autocomplete="off" autocapitalize="none" aria-label="Nama pengguna penyetuju" />
      </label>
      <label>
        <span>PIN penyetuju</span>
        <input v-model="pin" type="password" inputmode="numeric" autocomplete="off" aria-label="PIN penyetuju" />
      </label>

      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <button class="pill wide" :disabled="busy">{{ busy ? 'Memeriksa…' : 'Minta persetujuan dan batalkan' }}</button>
    </form>
  </div>
</template>

<style scoped>
.scrim { position: fixed; inset: 0; background: rgb(0 0 0 / 0.5); display: grid; align-items: end; z-index: 30; }
.sheet { background: var(--card); border-radius: 28px 28px 0 0; padding: 20px; display: grid; gap: 12px; max-width: 560px; width: 100%; margin: 0 auto; max-height: 94dvh; overflow: auto; }
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
p { margin: 0; }
.link { color: var(--muted); text-decoration: underline; min-height: 44px; padding: 0 8px; }
.warn { background: #fff4e5; color: var(--warn); border-radius: 14px; padding: 10px 14px; font-size: 14px; }
label { display: grid; gap: 6px; font-weight: 500; font-size: 14px; }
input { min-height: 52px; border-radius: 16px; border: 1px solid var(--line); padding: 0 16px; background: var(--bg); }
.error { color: var(--danger); font-size: 14px; }
</style>
