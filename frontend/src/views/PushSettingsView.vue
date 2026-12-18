<script setup lang="ts">
import PushSettingsPanel from '@/components/push/PushSettingsPanel.vue'
</script>
<template>
  <main class="mx-auto min-w-0 max-w-4xl p-4">
    <h1 class="text-2xl font-bold">通知の設定</h1>
    <PushSettingsPanel />
    <nav class="mt-4 flex flex-wrap gap-4">
      <RouterLink class="underline" to="/orchids">洋蘭へ戻る</RouterLink>
      <RouterLink class="underline" to="/">ホームへ戻る</RouterLink>
    </nav>
  </main>
</template>
