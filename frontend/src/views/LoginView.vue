<script setup lang="ts">
import { ref } from 'vue'
import { login, type LoginResult } from '../lib/api'
import { saveLogin, savedDeviceKey, type StoredSession } from '../lib/session'
import { enterWithPin, resetLocal } from '../lib/vault-session'

const emit = defineEmits<{ signedIn: [StoredSession] }>()

const deviceKey = ref(savedDeviceKey())
const username = ref('')
const pin = ref('')
const error = ref('')
const busy = ref(false)
/** PIN benar menurut server tetapi tidak membuka data lokal yang ada (PIN diganti): tunggu keputusan pengguna */
const conflict = ref<LoginResult | null>(null)

async function finish(r: LoginResult) {
  const res = await enterWithPin(r.user.id, pin.value)
  if (res === 'wrong-pin') {
    conflict.value = r
    return
  }
  conflict.value = null
  emit('signedIn', saveLogin(deviceKey.value.trim(), r))
}

async function discardAndContinue() {
  if (!conflict.value) return
  busy.value = true
  try {
    await resetLocal(conflict.value.user.id)
    await finish(conflict.value)
  } finally {
    busy.value = false
  }
}

async function submit() {
  error.value = ''
  conflict.value = null
  busy.value = true
  try {
    await finish(await login(deviceKey.value.trim(), username.value.trim(), pin.value))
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
      <div v-if="conflict" class="warn" role="alert">
        <p>PIN ini benar, tetapi tidak bisa membuka data lama di perangkat ini (PIN pernah diganti). Data lama hanya bisa dibuka dengan PIN lamanya.
          <strong>Bila dihapus, penjualan yang belum terkirim ke server hilang.</strong></p>
        <button type="button" class="pill wide danger" :disabled="busy" @click="discardAndContinue">Hapus data lama dan lanjut</button>
      </div>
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
.warn { background: #fff4e5; color: var(--warn); border-radius: 14px; padding: 12px 14px; font-size: 14px; display: grid; gap: 10px; }
.danger { background: var(--danger); }
</style>
