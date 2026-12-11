<script setup lang="ts">
import AppSheet from './AppSheet.vue'
import { Button } from '@/components/ui/button'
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
  <AppSheet label="Pindai barcode" @close="emit('close')">
    <div class="sheet grid content-start gap-3">
      <video ref="video" playsinline muted />
      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <p v-else class="muted">Arahkan kamera ke barcode. Barang masuk keranjang otomatis.</p>
      <Button class="pill wide h-12 rounded-full px-5 font-semibold h-14 w-full" @click="emit('close')">Selesai</Button>
    </div>
  </AppSheet>
</template>

<style scoped>
video { width: 100%; aspect-ratio: 4/3; background: #000; border-radius: 20px; object-fit: cover; }
p { margin: 0; text-align: center; }
.error { color: var(--danger); }
</style>
