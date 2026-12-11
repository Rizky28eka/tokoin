<script setup lang="ts">
/**
 * Lembar bawah di atas Dialog shadcn/reka: fokus terkunci di dalam lembar, Esc menutup, pembaca layar mendapat judul.
 * Tanpa teleport (tetap di tempatnya di DOM). Ketukan di luar lembar TIDAK menutup: kasir tidak boleh kehilangan isian karena salah sentuh.
 */
import { DialogContent, DialogDescription, DialogOverlay, DialogRoot, DialogTitle, VisuallyHidden } from 'reka-ui'
import { cn } from '@/lib/utils'

const props = defineProps<{ label: string; class?: string }>()
const emit = defineEmits<{ close: [] }>()
</script>

<template>
  <DialogRoot :open="true" @update:open="(v) => !v && emit('close')">
    <DialogOverlay class="fixed inset-0 z-30 bg-black/50" />
    <DialogContent
      :aria-label="label"
      aria-modal="true"
      :class="cn('bg-card fixed inset-x-0 bottom-0 z-30 mx-auto max-h-[94dvh] w-full max-w-[560px] overflow-auto rounded-t-[28px] p-5 outline-none', props.class)"
      @interact-outside.prevent
    >
      <VisuallyHidden>
        <DialogTitle>{{ label }}</DialogTitle>
        <DialogDescription>{{ label }}</DialogDescription>
      </VisuallyHidden>
      <slot />
    </DialogContent>
  </DialogRoot>
</template>
