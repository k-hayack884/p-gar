<script setup lang="ts">
import type { OrchidItem } from '@/types/orchid'
import type { OrchidAdapter } from '@/api/orchid'
import OrchidRow from './OrchidRow.vue'
defineProps<{
  items: OrchidItem[]
  adapter?: OrchidAdapter
  deferred?: Record<string, '後で確認' | '見送り'>
  onDefer?: (key: string, value: '後で確認' | '見送り') => void
  onUndo?: (key: string) => void
  onSaved?: (conflict?: boolean) => Promise<void>
}>()
</script>
<template><div class="grid gap-4"><OrchidRow v-for="item in items" :key="item.plant.id" :item="item" :adapter="adapter" :deferred="deferred" :on-defer="onDefer" :on-undo="onUndo" :on-saved="onSaved" /></div></template>
