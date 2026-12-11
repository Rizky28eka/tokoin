<script setup lang="ts">
import { Button } from '@/components/ui/button'
import { Card, CardContent, CardDescription, CardHeader } from '@/components/ui/card'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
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
  <main class="grid min-h-dvh place-items-center p-5">
    <Card class="w-full max-w-[420px] rounded-[28px]">
      <CardHeader>
        <h1 class="text-3xl font-bold tracking-tight">Tokoin</h1>
        <CardDescription>Halo, {{ session.user.name }}. Masukkan PIN untuk membuka data di perangkat ini.</CardDescription>
      </CardHeader>
      <CardContent>
        <form class="grid gap-4" @submit.prevent="unlock">
          <div class="grid gap-2">
            <Label for="unlock-pin">PIN</Label>
            <Input id="unlock-pin" v-model="pin" class="h-12" type="password" inputmode="numeric" autocomplete="current-password" pattern="\d{4,8}" required aria-label="PIN" />
          </div>
          <p v-if="error" role="alert" class="text-destructive text-sm">{{ error }}</p>
          <Button type="submit" class="h-14 rounded-full text-base font-semibold" :disabled="busy">{{ busy ? 'Membuka…' : 'Buka' }}</Button>

          <Button v-if="!forgot" type="button" variant="link" class="link text-muted-foreground h-11" @click="forgot = true">Lupa PIN?</Button>
          <div v-else class="warn grid gap-2.5 rounded-xl bg-amber-50 p-3.5 text-sm text-amber-800" role="alert">
            <p>Data di perangkat ini terenkripsi dengan PIN dan tidak bisa dibuka tanpanya. Anda bisa menghapus data lokal dan masuk ulang dengan PIN dari pemilik toko.
              <strong>Penjualan yang belum terkirim ke server akan hilang.</strong></p>
            <Button type="button" variant="destructive" class="danger h-12 rounded-full" @click="wipe">Hapus data lokal dan keluar</Button>
          </div>
        </form>
      </CardContent>
    </Card>
  </main>
</template>
