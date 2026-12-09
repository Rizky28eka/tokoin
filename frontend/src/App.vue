<script setup lang="ts">
import { ref } from 'vue'
import { clearSession, restoreSession, type StoredSession } from './lib/session'
import CashierView from './views/CashierView.vue'
import LoginView from './views/LoginView.vue'

const session = ref<StoredSession | null>(restoreSession())

function logout() {
  clearSession()
  session.value = null
}
</script>

<template>
  <CashierView v-if="session" :session="session" @logout="logout" />
  <LoginView v-else @signed-in="session = $event" />
</template>
