<script setup lang="ts">
import { ref } from 'vue'
import { clearSession, restoreSession, type StoredSession } from './lib/session'
import CashierView from './views/CashierView.vue'
import CatalogueView from './views/CatalogueView.vue'
import LoginView from './views/LoginView.vue'

// Halaman pelanggan (tanpa login) ada di /katalog; selain itu aplikasi kasir. Katalog tidak pernah membaca sesi kasir.
const isCatalogue = /^\/katalog\/?$/.test(window.location.pathname)
const session = ref<StoredSession | null>(isCatalogue ? null : restoreSession())

function logout() {
  clearSession()
  session.value = null
}
</script>

<template>
  <CatalogueView v-if="isCatalogue" />
  <CashierView v-else-if="session" :session="session" @logout="logout" />
  <LoginView v-else @signed-in="session = $event" />
</template>
