<script setup lang="ts">
import { inject, onMounted, ref } from 'vue'
import { orchidAdapter, orchidAdapterKey } from '@/api/orchid'
import type { OrchidResponse } from '@/types/orchid'
import PushResetBanner from '@/components/push/PushResetBanner.vue'
import OrchidList from '@/components/orchid/OrchidList.vue'
const adapter = inject(orchidAdapterKey, orchidAdapter)
const data = ref<OrchidResponse | null>(null)
const state = ref<'loading' | 'error' | 'success'>('loading')
const savedGetMessage = ref('')
const lastRefreshWasConflict = ref(false)
const deferred = ref<Record<string, '後で確認' | '見送り'>>({})
async function load(afterWrite = false, conflict = false) {
  if (!afterWrite || !data.value) state.value = 'loading'
  if (afterWrite) { savedGetMessage.value = ''; lastRefreshWasConflict.value = conflict }
  try { data.value = await adapter.getCareProposals(); state.value = 'success' }
  catch {
    if (afterWrite && data.value) {
      state.value = 'success'
      savedGetMessage.value = conflict
        ? '既存の記録を確認してください。一覧の更新に失敗しました。'
        : '記録は保存されましたが、一覧の更新に失敗しました。'
    }
    else state.value = 'error'
  }
}
function defer(key: string, value: '後で確認' | '見送り') { deferred.value[key] = value }
function undo(key: string) { delete deferred.value[key] }
async function afterSave(conflict = false) { await load(true, conflict) }
function retrySavedGet() { void load(true, lastRefreshWasConflict.value) }
function retryLoad() { void load() }
onMounted(load)
</script>
<template>
  <main class="mx-auto min-w-0 max-w-4xl p-4">
    <h1 class="text-2xl font-bold">洋蘭</h1>
    <RouterLink class="my-4 inline-block underline" to="/">ホームへ戻る</RouterLink>
    <PushResetBanner />
    <p v-if="state === 'loading'" role="status">読み込み中…</p>
    <div v-else-if="state === 'error'" role="alert"><p>取得に失敗しました。</p><button class="rounded border px-4 py-2" @click="retryLoad">再試行</button></div>
    <template v-else-if="data"><p>基準時刻: {{ data.as_of }}</p>
      <div v-if="savedGetMessage" role="alert"><p>{{ savedGetMessage }}</p><button class="rounded border px-4 py-2" @click="retrySavedGet">一覧を再取得</button></div>
      <p v-if="data.items.length === 0">洋蘭はありません。</p>
      <OrchidList v-else :items="data.items" :adapter="adapter" :deferred="deferred" :on-defer="defer" :on-undo="undo" :on-saved="afterSave" />
    </template>
  </main>
</template>
