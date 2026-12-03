<script setup lang="ts">
import type { OrchidItem } from '@/types/orchid'
import UrgencyBadge from './UrgencyBadge.vue'
defineProps<{ item: OrchidItem }>()
const labels = { watering: '水やり', fertilizing: '施肥', repotting: '植え替え', movement: '移動' } as const
</script>
<template>
  <article class="min-w-0 rounded border border-slate-300 p-4 break-words">
    <h2 class="text-xl font-bold">{{ item.plant.name }}</h2>
    <p>系統: {{ item.plant.category ?? '不明' }} / 置き場: {{ item.zone?.name ?? '未設定' }}</p>
    <UrgencyBadge :urgency="item.urgency" />
    <section v-for="(proposal, key) in item.proposals" :key="key" class="mt-4 border-t border-slate-200 pt-3">
      <h3 class="font-bold">{{ labels[key] }}</h3>
      <UrgencyBadge :urgency="proposal.urgency" />
      <p>{{ proposal.action }}</p>
      <p v-if="proposal.due_on">期限: {{ proposal.due_on }}</p>
      <p v-if="proposal.uncertainty">{{ proposal.uncertainty }}</p>
      <ul v-if="proposal.reasons.length"><li v-for="(reason, index) in proposal.reasons" :key="index">{{ reason.text }}</li></ul>
      <div v-if="proposal.unconfirmed.length"><p>未確認:</p><ul><li v-for="(entry, index) in proposal.unconfirmed" :key="index">{{ entry }}</li></ul></div>
    </section>
  </article>
</template>
