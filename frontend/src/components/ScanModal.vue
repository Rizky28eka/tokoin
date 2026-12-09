<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { startCameraScan } from '../lib/camera-scanner'

const emit = defineEmits<{ code: [string]; close: [] }>()
const video = ref<HTMLVideoElement>()
const error = ref('')
let stop: (() => void) | undefined

onMounted(async () => {
  try {
    stop = await startCameraScan(video.value!, (c) => emit('code', c))
  } catch {
    error.value = 'Kamera tidak bisa dibuka. Izinkan akses kamera di pengaturan browser, atau cari barang lewat nama.'
  }
})
onBeforeUnmount(() => stop?.())
</script>

<template>
  <div class="scrim" role="dialog" aria-modal="true" aria-label="Pindai barcode">
    <div class="sheet">
      <video ref="video" playsinline muted />
      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <p v-else class="muted">Arahkan kamera ke barcode. Barang masuk keranjang otomatis.</p>
      <button class="pill wide" @click="emit('close')">Selesai</button>
    </div>
  </div>
</template>

<style scoped>
.scrim { position: fixed; inset: 0; background: rgb(0 0 0 / 0.5); display: grid; align-items: end; z-index: 20; }
.sheet { background: var(--card); border-radius: 28px 28px 0 0; padding: 20px; display: grid; gap: 14px; max-width: 560px; width: 100%; margin: 0 auto; }
video { width: 100%; aspect-ratio: 4/3; background: #000; border-radius: 20px; object-fit: cover; }
p { margin: 0; text-align: center; }
.error { color: var(--danger); }
</style>
