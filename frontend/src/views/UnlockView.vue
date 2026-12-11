<script setup lang="ts">
import { ref } from 'vue'
import type { StoredSession } from '../lib/session'
import { enterWithPin, resetLocal } from '../lib/vault-session'

const props = defineProps<{ session: StoredSession }>()
const emit = defineEmits<{ unlocked: []; reset: [] }>()

const pin = ref('')
const error = ref('')
const busy = ref(false)
const forgot = ref(false)

async function unlock() {
  error.value = ''
  busy.value = true
  try {
    const r = await enterWithPin(props.session.user.id, pin.value)
    if (r === 'wrong-pin') {
      error.value = 'PIN salah.'
      pin.value = ''
    } else emit('unlocked')
  } finally {
    busy.value = false
  }
}

async function wipe() {
  await resetLocal(props.session.user.id)
  emit('reset')
}
</script>

<template>
  <main class="login">
    <form class="card" @submit.prevent="unlock">
      <h1>Tokoin</h1>
      <p class="muted">Halo, {{ session.user.name }}. Masukkan PIN untuk membuka data di perangkat ini.</p>
      <label>
        <span>PIN</span>
        <input v-model="pin" type="password" inputmode="numeric" autocomplete="current-password" pattern="\d{4,8}" required aria-label="PIN" />
      </label>
      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <button class="pill wide" :disabled="busy">{{ busy ? 'Membuka…' : 'Buka' }}</button>

      <button v-if="!forgot" type="button" class="link" @click="forgot = true">Lupa PIN?</button>
      <div v-else class="warn" role="alert">
        <p>Data di perangkat ini terenkripsi dengan PIN dan tidak bisa dibuka tanpanya. Anda bisa menghapus data lokal dan masuk ulang dengan PIN dari pemilik toko.
          <strong>Penjualan yang belum terkirim ke server akan hilang.</strong></p>
        <button type="button" class="pill wide danger" @click="wipe">Hapus data lokal dan keluar</button>
      </div>
    </form>
  </main>
</template>

<style scoped>
.login { min-height: 100dvh; display: grid; place-items: center; padding: 20px; }
.card { width: min(420px, 100%); background: var(--card); border-radius: 28px; padding: 32px 28px; display: grid; gap: 16px; }
h1 { margin: 0; font-size: 32px; letter-spacing: -0.5px; }
p { margin: 0; }
label { display: grid; gap: 6px; font-weight: 500; font-size: 14px; }
input { min-height: 52px; border-radius: 16px; border: 1px solid var(--line); padding: 0 16px; background: var(--bg); }
.error { color: var(--danger); font-size: 14px; }
.link { color: var(--muted); text-decoration: underline; min-height: 44px; }
.warn { background: #fff4e5; color: var(--warn); border-radius: 14px; padding: 12px 14px; font-size: 14px; display: grid; gap: 10px; }
.danger { background: var(--danger); }
</style>
