<script setup lang="ts">
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { ref } from 'vue'
import { login, type LoginResult } from '../lib/api'
import { saveLogin, savedDeviceKey, type StoredSession } from '../lib/session'
import { resumeShift } from '../lib/shifts'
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
  await resumeShift(r.open_shift, r.user.id, r.device.code)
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
  <main class="grid min-h-dvh place-items-center p-5">
    <Card class="w-full max-w-[420px] rounded-[28px]">
      <CardHeader>
        <h1 class="text-3xl font-bold tracking-tight">Tokoin</h1>
        <CardDescription>Masuk untuk mulai berjualan.</CardDescription>
      </CardHeader>
      <CardContent>
        <form class="grid gap-4" @submit.prevent="submit">
          <div v-if="!savedDeviceKey()" class="grid gap-2">
            <Label for="device-key">Kunci perangkat</Label>
            <Input id="device-key" v-model="deviceKey" class="h-12" autocomplete="off" required placeholder="Dari pemilik toko" />
          </div>
          <div class="grid gap-2">
            <Label for="username">Nama pengguna</Label>
            <Input id="username" v-model="username" class="h-12" autocomplete="username" autocapitalize="none" required />
          </div>
          <div class="grid gap-2">
            <Label for="pin">PIN</Label>
            <Input id="pin" v-model="pin" class="h-12" type="password" inputmode="numeric" autocomplete="current-password" pattern="\d{4,8}" required />
          </div>

          <p v-if="error" role="alert" class="text-destructive text-sm">{{ error }}</p>
          <div v-if="conflict" class="warn grid gap-2.5 rounded-xl bg-amber-50 p-3.5 text-sm text-amber-800" role="alert">
            <p>PIN ini benar, tetapi tidak bisa membuka data lama di perangkat ini (PIN pernah diganti). Data lama hanya bisa dibuka dengan PIN lamanya.
              <strong>Bila dihapus, penjualan yang belum terkirim ke server hilang.</strong></p>
            <Button type="button" variant="destructive" class="danger h-12 rounded-full" :disabled="busy" @click="discardAndContinue">Hapus data lama dan lanjut</Button>
          </div>
          <Button type="submit" class="h-14 rounded-full text-base font-semibold" :disabled="busy">{{ busy ? 'Memeriksa…' : 'Masuk' }}</Button>
        </form>
      </CardContent>
    </Card>
  </main>
</template>
