<script setup lang="ts">
import { ref } from 'vue'
import { setRevokedHandler } from './lib/api'
import { clearSession, restoreSession, type StoredSession } from './lib/session'
import { hasVault, lock, wipeAll } from './lib/vault-session'
import CashierView from './views/CashierView.vue'
import CatalogueView from './views/CatalogueView.vue'
import LoginView from './views/LoginView.vue'
import UnlockView from './views/UnlockView.vue'

// Halaman pelanggan (tanpa login) ada di /katalog; selain itu aplikasi kasir. Katalog tidak pernah membaca sesi kasir.
const isCatalogue = /^\/katalog\/?$/.test(window.location.pathname)

function restore(): StoredSession | null {
  const s = isCatalogue ? null : restoreSession()
  // sesi tanpa brankas (mis. sebelum enkripsi ada): data lokalnya tidak terenkripsi, jadi minta masuk ulang agar brankas dibuat
  if (s && !hasVault(s.user.id)) {
    clearSession()
    return null
  }
  return s
}

const session = ref<StoredSession | null>(restore())
/** Ada sesi tersimpan tetapi data lokal masih terkunci: PIN diminta lagi setiap aplikasi dibuka */
const locked = ref(session.value !== null)

function signedIn(s: StoredSession) {
  session.value = s
  locked.value = false
}

function logout() {
  clearSession()
  lock()
  session.value = null
  locked.value = false
}

// Server menjawab bahwa perangkat ini dicabut: semua data lokal (termasuk yang belum terkirim) dihapus.
setRevokedHandler(() => {
  void wipeAll().then(() => {
    session.value = null
    locked.value = false
  })
})
</script>

<template>
  <CatalogueView v-if="isCatalogue" />
  <UnlockView v-else-if="session && locked" :session="session" @unlocked="locked = false" @reset="logout" />
  <CashierView v-else-if="session" :session="session" @logout="logout" />
  <LoginView v-else @signed-in="signedIn" />
</template>
