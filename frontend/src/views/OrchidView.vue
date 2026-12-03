<script setup lang="ts">
import { inject, onMounted, ref } from 'vue'
import { orchidAdapter, orchidAdapterKey } from '@/api/orchid'
import type { OrchidResponse } from '@/types/orchid'
import OrchidList from '@/components/orchid/OrchidList.vue'
const adapter = inject(orchidAdapterKey, orchidAdapter)
const data = ref<OrchidResponse | null>(null)
const state = ref<'loading' | 'error' | 'success'>('loading')
async function load() {
  state.value = 'loading'
  try { data.value = await adapter.getCareProposals(); state.value = 'success' }
  catch { state.value = 'error' }
}
onMounted(load)
</script>
<template>
  <main class="mx-auto min-w-0 max-w-4xl p-4">
    <h1 class="text-2xl font-bold">洋蘭</h1>
    <p v-if="state === 'loading'" role="status">読み込み中…</p>
    <div v-else-if="state === 'error'" role="alert"><p>取得に失敗しました。</p><button class="rounded border px-4 py-2" @click="load">再試行</button></div>
    <template v-else-if="data"><p>基準時刻: {{ data.as_of }}</p><p v-if="data.items.length === 0">洋蘭はありません。</p><OrchidList v-else :items="data.items" /></template>
  </main>
</template>
