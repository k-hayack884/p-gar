<script setup lang="ts">
import { computed } from 'vue'
import type { Urgency } from '@/types/orchid'
const props = defineProps<{ urgency: Urgency }>()
const label = computed(() => props.urgency === null ? '○ 緊急度なし' : ({ high: '▲ 緊急度 高', medium: '◆ 緊急度 中', low: '● 緊急度 低' })[props.urgency])
</script>
<template><span class="inline-block rounded border border-slate-600 px-2 py-1 font-bold">{{ label }}</span></template>
