<script setup lang="ts">
import { onMounted } from 'vue'
import { usePushSubscription } from '@/composables/usePushSubscription'
const push = usePushSubscription()
onMounted(push.load)
</script>
<template>
  <div v-if="push.needsReset.value" role="alert" class="my-2 rounded border border-amber-400 bg-amber-50 p-3">
    <p class="font-bold">通知の再設定が必要です</p>
    <p v-if="push.error.value">{{ push.error.value }}</p>
    <button class="mt-2 rounded border px-4 py-2" :disabled="push.busy.value" @click="push.subscribe">再購読する</button>
  </div>
</template>
