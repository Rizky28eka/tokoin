<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Button } from '@/components/ui/button'
import { onMounted, ref } from 'vue'
import { db, type SaleRecord } from '../lib/db'
import { formatDateTime } from '../lib/receipt'
import { formatRupiah } from '../lib/money'

const emit = defineEmits<{ open: [SaleRecord]; close: [] }>()
const sales = ref<SaleRecord[]>([])

onMounted(async () => {
  sales.value = await db.sales.orderBy('createdAt').reverse().limit(20).toArray()
})
</script>

<template>
  <AppSheet label="Riwayat penjualan" @close="emit('close')">
    <div class="sheet grid content-start gap-3">
      <header>
        <h2>Riwayat penjualan</h2>
        <Button class="link text-muted-foreground h-11 px-2 underline" @click="emit('close')" variant="link">Tutup</Button>
      </header>
      <p v-if="!sales.length" class="muted">Belum ada penjualan di perangkat ini.</p>
      <ul v-else>
        <li v-for="s in sales" :key="s.id">
          <Button @click="emit('open', s)" variant="ghost" class="h-auto w-full justify-between rounded-xl px-2 py-2 text-left font-normal whitespace-normal">
            <span><strong>{{ s.receiptNo }}</strong><br /><span class="muted">{{ formatDateTime(s.createdAt) }}</span></span>
            <span class="money">{{ formatRupiah(s.total) }}</span>
          </Button>
        </li>
      </ul>
    </div>
  </AppSheet>
</template>

<style scoped>
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
li button { width: 100%; display: flex; justify-content: space-between; align-items: center; text-align: left; background: var(--bg); border-radius: 16px; padding: 12px 14px; min-height: 56px; }
p { margin: 0; }
</style>
