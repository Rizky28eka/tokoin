<script setup lang="ts">
import { ref } from 'vue'
import { login } from '../lib/api'
import { saveLogin, savedDeviceKey, type StoredSession } from '../lib/session'

const emit = defineEmits<{ signedIn: [StoredSession] }>()

const deviceKey = ref(savedDeviceKey())
const username = ref('')
const pin = ref('')
const error = ref('')
const busy = ref(false)

async function submit() {
  error.value = ''
  busy.value = true
  try {
    const r = await login(deviceKey.value.trim(), username.value.trim(), pin.value)
    emit('signedIn', saveLogin(deviceKey.value.trim(), r))
  } catch (e) {
    error.value = navigator.onLine ? (e as Error).message : 'Tidak ada sinyal. Masuk pertama kali butuh internet.'
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <main class="login">
    <form class="card" @submit.prevent="submit">
      <h1>Tokoin</h1>
      <p class="muted">Masuk untuk mulai berjualan.</p>

      <label v-if="!savedDeviceKey()">
        <span>Kunci perangkat</span>
        <input v-model="deviceKey" autocomplete="off" required placeholder="Dari pemilik toko" />
      </label>
      <label>
        <span>Nama pengguna</span>
        <input v-model="username" autocomplete="username" autocapitalize="none" required />
      </label>
      <label>
        <span>PIN</span>
        <input v-model="pin" type="password" inputmode="numeric" autocomplete="current-password" pattern="\d{4,8}" required />
      </label>

      <p v-if="error" role="alert" class="error">{{ error }}</p>
      <button class="pill wide" :disabled="busy">{{ busy ? 'Memeriksa…' : 'Masuk' }}</button>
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
</style>
