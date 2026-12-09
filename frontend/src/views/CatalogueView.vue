<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { CatalogueError, fetchCatalogue, safeColor, safeImageUrl, type Catalogue, type CatalogueItem } from '../lib/catalogue'
import { formatRupiah } from '../lib/money'

const data = ref<Catalogue | null>(null)
const items = ref<CatalogueItem[]>([])
const query = ref('')
const category = ref<number | null>(null)
const page = ref(1)
const loading = ref(false)
const error = ref('')
let debounce: number | undefined
let seq = 0 // jawaban yang datang terlambat dari permintaan lama diabaikan

const shop = computed(() => data.value?.shop)
const accent = computed(() => safeColor(shop.value?.primary_color ?? null))
const hasMore = computed(() => !!data.value && data.value.page < data.value.last_page)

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
      <input v-model="query" type="search" maxlength="50" placeholder="Cari produk" aria-label="Cari produk" autocomplete="off" />
    </form>

    <div v-if="data?.categories.length" class="chips" role="tablist" aria-label="Kategori">
      <button class="chip" :class="{ on: category === null }" role="tab" :aria-selected="category === null" @click="category = null">Semua</button>
      <button
        v-for="c in data.categories"
        :key="c.id"
        class="chip"
        :class="{ on: category === c.id }"
        role="tab"
        :aria-selected="category === c.id"
        @click="category = c.id"
      >
        {{ c.name }}
      </button>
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
        <span class="status" :class="i.available ? 'ok' : 'out'">{{ i.available ? 'Tersedia' : 'Habis' }}</span>
      </li>
    </ul>

    <button v-if="hasMore" class="pill wide" :disabled="loading" @click="more">{{ loading ? 'Memuat…' : 'Muat lebih banyak' }}</button>
  </div>
</template>

<style scoped>
.catalogue { max-width: 720px; margin: 0 auto; padding: 16px 16px 48px; display: grid; gap: 14px; align-content: start; }
.top { display: flex; gap: 12px; align-items: center; }
.logo { width: 48px; height: 48px; border-radius: 14px; object-fit: cover; background: var(--card); }
h1 { margin: 0; font-size: 26px; letter-spacing: -0.4px; }
p { margin: 0; }
.search input { width: 100%; min-height: 52px; border-radius: 999px; border: 1px solid var(--line); padding: 0 20px; background: var(--card); }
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
@media (min-width: 640px) { .grid { grid-template-columns: repeat(3, minmax(0, 1fr)); } }
</style>
