<script setup lang="ts">
import type { OrchidItem } from '@/types/orchid'
import OrchidRow from './OrchidRow.vue'
defineProps<{ items: OrchidItem[] }>()
</script>
<template><div class="grid gap-4"><OrchidRow v-for="item in items" :key="item.plant.id" :item="item" /></div></template>
