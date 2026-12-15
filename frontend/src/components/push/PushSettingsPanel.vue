<script setup lang="ts">
import { onMounted } from 'vue'
import { usePushSubscription } from '@/composables/usePushSubscription'
const push = usePushSubscription()
const { status, permission, subscribed, needsReset, busy, error } = push
const permissionLabel = { default: '未設定', granted: '許可済み', denied: 'ブロック中' } as const
onMounted(push.load)
</script>
<template>
  <section class="mt-4">
    <p v-if="status === 'loading'" role="status">読み込み中…</p>
    <template v-else>
      <div v-if="needsReset" role="alert" class="my-2 rounded border border-amber-400 bg-amber-50 p-3">
        <p class="font-bold">通知の再設定が必要です</p>
        <button class="mt-2 rounded border px-4 py-2" :disabled="busy" @click="push.subscribe">再購読する</button>
      </div>
      <div v-if="status === 'ios-install'" data-testid="ios-guide" class="my-2 rounded border p-3">
        <p>iPhone では「ホーム画面に追加」したあとでないと通知を許可できません。</p>
        <ol class="ml-6 list-decimal">
          <li>共有ボタンをタップ</li>
          <li>「ホーム画面に追加」を選ぶ</li>
          <li>ホーム画面のアイコンから開く</li>
        </ol>
      </div>
      <p v-else-if="status === 'unsupported'">この端末のブラウザでは通知を使えません。</p>
      <p v-if="status === 'ready'">通知の許可: {{ permissionLabel[permission] }}</p>
      <p v-if="status === 'ready' && permission === 'denied'">通知がブロックされています。端末の設定で許可してください。</p>
      <p v-if="subscribed" role="status">通知は有効です。</p>
      <p v-if="error" role="alert">{{ error }}</p>
      <div class="mt-2 flex gap-2">
        <button class="rounded border px-4 py-2" :disabled="status !== 'ready' || permission === 'denied' || busy || subscribed" @click="push.subscribe">購読する</button>
        <button class="rounded border px-4 py-2" :disabled="status !== 'ready' || busy || !subscribed" @click="push.unsubscribe">解除する</button>
      </div>
    </template>
  </section>
</template>
