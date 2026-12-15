<script setup lang="ts">
import PushSettingsPanel from '@/components/push/PushSettingsPanel.vue'
</script>
<template>
  <main class="mx-auto min-w-0 max-w-4xl p-4">
    <h1 class="text-2xl font-bold">通知の設定</h1>
    <PushSettingsPanel />
    <RouterLink class="mt-4 inline-block underline" to="/orchids">洋蘭へ戻る</RouterLink>
  </main>
</template>
