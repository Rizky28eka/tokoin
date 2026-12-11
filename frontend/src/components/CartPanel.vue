<script setup lang="ts">
import { formatRupiah } from '../lib/money'
import { useCartsStore } from '../stores/carts'

defineProps<{ units: Record<number, string>; busy?: boolean }>()
const emit = defineEmits<{ pay: [] }>()
const cart = useCartsStore()

function unitsOf(i: number) {
  const it = cart.active.lines[i].item
  return [it.baseUnitId, ...it.conversions.map((c) => c.unitId)]
}
function onQty(i: number, e: Event) {
  const n = Number((e.target as HTMLInputElement).value)
  if (Number.isInteger(n)) void cart.setQty(i, n)
}
</script>

<template>
  <section class="cart" aria-label="Keranjang">
    <header>
      <h2>Keranjang</h2>
      <button v-if="cart.active.lines.length" class="link" @click="cart.discard()">Kosongkan</button>
    </header>

    <p v-if="!cart.active.lines.length" class="empty muted">Pindai barcode atau pilih barang untuk mulai.</p>

    <ul v-else>
      <li v-for="(l, i) in cart.active.lines" :key="`${l.item.id}-${l.unitId}`">
        <div class="top">
          <strong>{{ l.item.name }}</strong>
          <span class="money">{{ formatRupiah(cart.result.lines[i].total) }}</span>
        </div>
        <div class="meta muted">
          <span class="money">{{ formatRupiah(cart.result.lines[i].unitPrice) }}</span>
          <span v-if="cart.result.lines[i].tierApplied" class="tier">Harga grosir</span>
          <span v-if="cart.result.lines[i].promoDiscount > 0" class="tier">Promo -{{ formatRupiah(cart.result.lines[i].promoDiscount) }}</span>
          <select v-if="l.item.conversions.length" :value="l.unitId" :aria-label="`Satuan ${l.item.name}`" @change="cart.setUnit(i, Number(($event.target as HTMLSelectElement).value))">
            <option v-for="u in unitsOf(i)" :key="u" :value="u">{{ units[u] ?? `satuan ${u}` }}</option>
          </select>
          <span v-else>/ {{ units[l.item.baseUnitId] ?? 'pcs' }}</span>
        </div>
        <div class="stepper">
          <button class="icon-btn" :aria-label="`Kurangi ${l.item.name}`" @click="cart.setQty(i, l.qty - 1)">−</button>
          <input :value="l.qty" inputmode="numeric" :aria-label="`Jumlah ${l.item.name}`" @change="onQty(i, $event)" />
          <button class="icon-btn" :aria-label="`Tambah ${l.item.name}`" @click="cart.setQty(i, l.qty + 1)">+</button>
          <button class="link danger" @click="cart.removeLine(i)">Hapus</button>
        </div>
      </li>
    </ul>

    <footer>
      <dl>
        <div><dt>Subtotal</dt><dd class="money">{{ formatRupiah(cart.result.subtotal) }}</dd></div>
        <div v-for="pr in cart.result.appliedPromos" :key="pr.promoId" class="promo"><dt>Promo {{ pr.name }}</dt><dd class="money">-{{ formatRupiah(pr.amount) }}</dd></div>
        <div v-if="cart.result.deliveryFee > 0"><dt>Ongkos antar</dt><dd class="money">{{ formatRupiah(cart.result.deliveryFee) }}</dd></div>
        <div v-if="cart.result.rounding !== 0"><dt>Pembulatan</dt><dd class="money">{{ formatRupiah(cart.result.rounding) }}</dd></div>
        <div class="total"><dt>Total</dt><dd class="money">{{ formatRupiah(cart.result.total) }}</dd></div>
      </dl>
      <div class="actions">
        <button class="pill ghost" :disabled="!cart.active.lines.length" @click="cart.hold()">Tahan</button>
        <button class="pill" :disabled="!cart.active.lines.length || busy" @click="emit('pay')">Bayar</button>
      </div>
    </footer>
  </section>
</template>

<style scoped>
.cart { background: var(--card); border-radius: var(--radius); padding: 18px; display: flex; flex-direction: column; gap: 12px; min-height: 0; max-height: 100%; }
header { display: flex; justify-content: space-between; align-items: center; }
h2 { margin: 0; font-size: 20px; }
.link { color: var(--muted); font-size: 14px; text-decoration: underline; min-height: 44px; padding: 0 6px; }
.link.danger { color: var(--danger); margin-left: auto; }
.empty { text-align: center; padding: 28px 0; margin: 0; }
ul { list-style: none; margin: 0; padding: 0; overflow: auto; display: grid; gap: 14px; }
li { display: grid; gap: 6px; padding-bottom: 14px; border-bottom: 1px solid var(--line); }
.top { display: flex; justify-content: space-between; gap: 12px; }
.meta { display: flex; gap: 8px; align-items: center; font-size: 14px; flex-wrap: wrap; }
.tier { background: #e8f6ee; color: var(--ok); border-radius: 999px; padding: 0 10px; font-size: 12px; font-weight: 600; }
select { border: 1px solid var(--line); border-radius: 12px; min-height: 36px; padding: 0 8px; background: var(--bg); }
.stepper { display: flex; align-items: center; gap: 8px; }
.stepper .icon-btn { background: var(--bg); font-size: 22px; }
.stepper input { width: 64px; min-height: 44px; text-align: center; border: 1px solid var(--line); border-radius: 14px; background: var(--bg); }
footer { display: grid; gap: 12px; margin-top: auto; }
dl { margin: 0; display: grid; gap: 6px; }
dl div { display: flex; justify-content: space-between; }
dt, dd { margin: 0; }
.total { font-size: 22px; font-weight: 700; padding-top: 6px; border-top: 1px solid var(--line); }
.actions { display: grid; grid-template-columns: 1fr 2fr; gap: 10px; }
</style>
