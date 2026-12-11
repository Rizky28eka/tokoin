<script setup lang="ts">
import { Badge } from '@/components/ui/badge'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select'
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import OrderSheet from '../components/OrderSheet.vue'
import { CatalogueError, fetchCatalogue, safeColor, safeImageUrl, type Catalogue, type CatalogueItem } from '../lib/catalogue'
import { formatRupiah } from '../lib/money'
import { addLine, cartCount, cartTotal, loadCart, saveCart, type CartLine } from '../lib/order-cart'

const data = ref<Catalogue | null>(null)
const items = ref<CatalogueItem[]>([])
const query = ref('')
const category = ref<number | null>(null)
const page = ref(1)
const loading = ref(false)
const error = ref('')
const cart = ref<CartLine[]>(loadCart())
const showCart = ref(false)
const unitChoice = ref<Record<string, string>>({}) // satuan yang dipilih per barang (public_id)
let debounce: number | undefined
let seq = 0 // jawaban yang datang terlambat dari permintaan lama diabaikan

const shop = computed(() => data.value?.shop)
const accent = computed(() => safeColor(shop.value?.primary_color ?? null))
const hasMore = computed(() => !!data.value && data.value.page < data.value.last_page)
const ordersOpen = computed(() => data.value?.shop.orders_open === true)

/** Satuan dan harga untuk barang: satuan dasar, atau kemasan yang dipilih. */
function priceFor(i: CatalogueItem, unit: string): number {
  return unit === i.unit ? i.price : (i.packs.find((p) => p.unit === unit)?.price ?? i.price)
}

function add(i: CatalogueItem) {
  const unit = unitChoice.value[i.public_id] ?? i.unit
  cart.value = addLine(cart.value, i, unit, priceFor(i, unit))
}

function orderPlaced() {
  cart.value = [] // nama dan nomor tidak pernah disimpan; keranjang dikosongkan setelah tercatat
}

watch(cart, (c) => saveCart(c), { deep: true })

async function load(append = false) {
  const mine = ++seq
  loading.value = true
  error.value = ''
  try {
    const r = await fetchCatalogue({ q: query.value, category: category.value, page: page.value })
    if (mine !== seq) return
    data.value = r
    items.value = append ? [...items.value, ...r.items] : r.items
  } catch (e) {
    if (mine !== seq) return
    error.value = e instanceof CatalogueError ? e.message : 'Katalog tidak bisa dimuat sekarang.'
    if (!append) items.value = []
  } finally {
    if (mine === seq) loading.value = false
  }
}

function restart() {
  page.value = 1
  void load(false)
}

function more() {
  page.value += 1
  void load(true)
}

watch(query, () => {
  clearTimeout(debounce)
  debounce = window.setTimeout(restart, 300)
})
watch(category, restart)

onMounted(() => {
  document.title = 'Katalog'
  void load()
})
onBeforeUnmount(() => clearTimeout(debounce))
</script>

<template>
  <div class="catalogue" :style="accent ? { '--accent': accent } : undefined">
    <header class="top">
      <img v-if="safeImageUrl(shop?.logo_url ?? null)" class="logo" :src="safeImageUrl(shop?.logo_url ?? null)!" alt="" referrerpolicy="no-referrer" />
      <div>
        <h1>{{ shop?.name ?? 'Katalog' }}</h1>
        <p class="muted">Katalog produk</p>
      </div>
    </header>

    <form class="search" role="search" @submit.prevent="restart">
      <Input v-model="query" type="search" maxlength="50" placeholder="Cari produk" aria-label="Cari produk" autocomplete="off" class="bg-background h-12" />
    </form>

    <div v-if="data?.categories.length" class="chips" role="tablist" aria-label="Kategori">
      <Button class="chip h-10 rounded-full px-4" :class="{ on: category === null }" role="tab" :aria-selected="category === null" @click="category = null" :variant="category === null ? 'default' : 'outline'">Semua</Button>
      <Button
        v-for="c in data.categories"
        :key="c.id"
        class="chip h-10 rounded-full px-4"
        :class="{ on: category === c.id }"
        role="tab"
        :aria-selected="category === c.id"
        @click="category = c.id" :variant="category === c.id ? 'default' : 'outline'"
      >
        {{ c.name }}
      </Button>
    </div>

    <p v-if="error" class="error" role="alert">{{ error }}</p>
    <p v-else-if="loading && !items.length" class="muted" role="status">Memuat…</p>
    <p v-else-if="data && !items.length" class="muted" role="status">Tidak ada produk yang cocok.</p>

    <ul class="grid" aria-label="Produk">
      <li v-for="i in items" :key="i.public_id" class="card" :class="{ gone: !i.available }">
        <img v-if="safeImageUrl(i.photo_url)" class="photo" :src="safeImageUrl(i.photo_url)!" alt="" loading="lazy" referrerpolicy="no-referrer" />
        <strong>{{ i.name }}</strong>
        <span v-if="i.category" class="muted small">{{ i.category }}</span>
        <p v-if="i.description" class="desc">{{ i.description }}</p>
        <span class="price money">{{ formatRupiah(i.price) }} <span class="muted small">/ {{ i.unit }}</span></span>
        <ul v-if="i.packs.length" class="packs" aria-label="Pilihan kemasan">
          <li v-for="p in i.packs" :key="`${p.unit}-${p.factor}`" class="muted small">{{ p.unit }} isi {{ p.factor }} · {{ formatRupiah(p.price) }}</li>
        </ul>
        <Badge variant="secondary" class="status" :class="i.available ? 'ok' : 'out'">{{ i.available ? 'Tersedia' : 'Habis' }}</Badge>
        <div v-if="ordersOpen && i.available" class="buy">
          <NativeSelect v-if="i.packs.length" v-model="unitChoice[i.public_id]" :aria-label="`Satuan ${i.name}`" class="bg-background h-11">
            <NativeSelectOption :value="undefined">{{ i.unit }}</NativeSelectOption>
            <NativeSelectOption v-for="p in i.packs" :key="p.unit ?? p.factor" :value="p.unit ?? ''">{{ p.unit }} (isi {{ p.factor }})</NativeSelectOption>
          </NativeSelect>
          <Button class="pill add h-12 rounded-full px-5 font-semibold" :aria-label="`Tambah ${i.name} ke keranjang`" @click="add(i)">Tambah</Button>
        </div>
      </li>
    </ul>

    <Button v-if="hasMore" class="pill wide h-12 rounded-full px-5 font-semibold h-14 w-full" :disabled="loading" @click="more">{{ loading ? 'Memuat…' : 'Muat lebih banyak' }}</Button>

    <Button v-if="ordersOpen || cart.length" class="cart-bar pill wide h-12 rounded-full px-5 font-semibold h-14 w-full" @click="showCart = true">
      Keranjang · {{ cartCount(cart) }} · {{ formatRupiah(cartTotal(cart)) }}
    </Button>
    <OrderSheet v-if="showCart" v-model:lines="cart" :shop="data?.shop" @placed="orderPlaced" @close="showCart = false" />
  </div>
</template>

<style scoped>
.catalogue { max-width: 720px; margin: 0 auto; padding: 16px 16px 48px; display: grid; gap: 14px; align-content: start; }
.top { display: flex; gap: 12px; align-items: center; }
.logo { width: 48px; height: 48px; border-radius: 14px; object-fit: cover; background: var(--card); }
h1 { margin: 0; font-size: 26px; letter-spacing: -0.4px; }
p { margin: 0; }
.chips { display: flex; gap: 8px; overflow-x: auto; padding-bottom: 2px; }
.grid { list-style: none; margin: 0; padding: 0; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
.card { background: var(--card); border-radius: var(--radius); padding: 14px; display: flex; flex-direction: column; gap: 4px; min-width: 0; }
.card.gone { opacity: 0.6; }
.card strong { font-size: 15px; line-height: 1.25; overflow-wrap: anywhere; }
.photo { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; border-radius: 14px; background: var(--bg); }
.small { font-size: 12px; }
.desc { font-size: 13px; color: var(--muted); overflow-wrap: anywhere; }
.price { margin-top: auto; font-weight: 700; }
.packs { list-style: none; margin: 0; padding: 0; display: grid; gap: 2px; }
.status { align-self: flex-start; font-size: 12px; font-weight: 600; padding: 4px 10px; border-radius: 999px; margin-top: 6px; }
.status.ok { background: #e8f6ee; color: var(--ok); }
.status.out { background: var(--bg); color: var(--muted); }
.error { color: var(--danger); }
.buy { display: flex; gap: 6px; margin-top: 6px; flex-wrap: wrap; }
.add { min-height: 40px; padding: 0 16px; }
.cart-bar { position: sticky; bottom: 12px; box-shadow: 0 6px 20px rgb(0 0 0 / 0.18); }
@media (min-width: 640px) { .grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
</style>
