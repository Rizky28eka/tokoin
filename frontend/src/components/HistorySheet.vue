<script setup lang="ts">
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
  <div class="scrim" role="dialog" aria-modal="true" aria-label="Riwayat penjualan">
    <div class="sheet">
      <header>
        <h2>Riwayat penjualan</h2>
        <button class="link" @click="emit('close')">Tutup</button>
      </header>
      <p v-if="!sales.length" class="muted">Belum ada penjualan di perangkat ini.</p>
      <ul v-else>
        <li v-for="s in sales" :key="s.id">
          <button @click="emit('open', s)">
            <span><strong>{{ s.receiptNo }}</strong><br /><span class="muted">{{ formatDateTime(s.createdAt) }}</span></span>
            <span class="money">{{ formatRupiah(s.total) }}</span>
          </button>
        </li>
      </ul>
    </div>
  </div>
</template>

<style scoped>
.scrim { position: fixed; inset: 0; background: rgb(0 0 0 / 0.5); display: grid; align-items: end; z-index: 26; }
.sheet { background: var(--card); border-radius: 28px 28px 0 0; padding: 20px; display: grid; gap: 12px; max-width: 560px; width: 100%; margin: 0 auto; max-height: 80dvh; overflow: auto; }
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
.link { color: var(--muted); text-decoration: underline; min-height: 44px; padding: 0 8px; }
ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 8px; }
li button { width: 100%; display: flex; justify-content: space-between; align-items: center; text-align: left; background: var(--bg); border-radius: 16px; padding: 12px 14px; min-height: 56px; }
p { margin: 0; }
</style>
