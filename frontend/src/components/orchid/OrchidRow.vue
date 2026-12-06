<script setup lang="ts">
import { computed, ref } from 'vue'
import { orchidAdapter, type OrchidAdapter, type WorkPayload } from '@/api/orchid'
import type { OrchidItem } from '@/types/orchid'
import UrgencyBadge from './UrgencyBadge.vue'

type Kind = 'watering' | 'fertilizing' | 'repotting' | 'movement'
type Deferred = '後で確認' | '見送り'
const props = defineProps<{
  item: OrchidItem
  adapter?: OrchidAdapter
  deferred?: Record<string, Deferred>
  onDefer?: (key: string, value: Deferred) => void
  onUndo?: (key: string) => void
  onSaved?: (conflict?: boolean) => Promise<void>
}>()
const labels: Record<Kind, string> = { watering: '水やり', fertilizing: '施肥', repotting: '植え替え', movement: '移動' }
const products = [
  ['tosho', '東商「洋ランの肥料」500g'], ['nisshin', '日清ガーデンメイト「洋らんの肥料」'],
  ['molcoat', 'モルコート'], ['hyponex_orchid', 'ハイポネックス「洋ランの液肥」'],
  ['hyponex_original', 'ハイポネックス原液'], ['gaviota_neo', 'ガビオタNeo'], ['other', 'その他'],
] as const
const WORKED_AT_WINDOW = { pastDays: 30, futureMinutes: 5 }
const kind = ref<Kind | null>(null)
const workedAt = ref('')
const workedAtBounds = ref({ min: '', max: '' })
const clientUuid = ref<string | null>(null)
const productKey = ref('')
const productName = ref('')
const quantity = ref('')
const memo = ref('')
const destinationId = ref('')
const requestError = ref('')
const pending = ref<{ kind: Kind; payload: WorkPayload } | null>(null)
const pendingMoistureUuid = ref<string | null>(null)
const conflicted = ref(false)
const busy = ref(false)
const sections = computed(() => Object.entries(props.item.proposals) as [Kind, OrchidItem['proposals'][Kind]][])
const candidates = (key: Kind, status?: string) => {
  if (key === 'watering') return props.item.proposals.watering.action === '今日水やり'
  if (key === 'fertilizing') return status === '次の水やり時に施肥'
  if (key === 'repotting') return status === '適期'
  return status === '室内へ移動' || status === '屋外へ移動してよい'
}
const proposalKey = (key: Kind) => `${props.item.plant.id}:${key}`
function uuid(): string {
  if (globalThis.crypto?.randomUUID) return globalThis.crypto.randomUUID()
  const bytes = new Uint8Array(16)
  if (!globalThis.crypto?.getRandomValues) throw new Error('安全なUUID生成機能がありません。')
  globalThis.crypto.getRandomValues(bytes)
  bytes[6] = (bytes[6]! & 0x0f) | 0x40; bytes[8] = (bytes[8]! & 0x3f) | 0x80
  const hex = Array.from(bytes, b => b.toString(16).padStart(2, '0')).join('')
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`
}
function jstInputValue(date: Date): string {
  const parts = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Tokyo', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(date)
  const part = (type: string) => parts.find(p => p.type === type)?.value ?? ''
  return `${part('year')}-${part('month')}-${part('day')}T${part('hour')}:${part('minute')}`
}
function workedAtWindow(now: Date) {
  const minute = 60 * 1000
  const minTime = now.getTime() - WORKED_AT_WINDOW.pastDays * 24 * 60 * minute
  const maxTime = now.getTime() + WORKED_AT_WINDOW.futureMinutes * minute
  return {
    min: jstInputValue(new Date(Math.ceil(minTime / minute) * minute)),
    max: jstInputValue(new Date(Math.floor(maxTime / minute) * minute)),
  }
}
function openForm(value: Kind) {
  const now = new Date()
  kind.value = value; workedAt.value = jstInputValue(now); workedAtBounds.value = workedAtWindow(now); clientUuid.value = null; productKey.value = ''; productName.value = ''; quantity.value = ''; memo.value = ''; destinationId.value = ''; requestError.value = ''; pending.value = null; conflicted.value = false
}
function toOffsetIso(value: string) { return `${value}:00+09:00` }
function toJstSql(value: string) { return `${value.replace('T', ' ')}:00` }
function workClientUuid() { return clientUuid.value ??= uuid() }
function payloadFor(value: Kind): WorkPayload {
  const base: WorkPayload = { worked_at: toOffsetIso(workedAt.value) }
  if (value === 'watering') return { ...base, client_uuid: workClientUuid() }
  if (value === 'fertilizing') return { ...base, product_key: productKey.value, ...(productKey.value === 'other' ? { product_name: productName.value.trim() } : {}), quantity: quantity.value.trim(), client_uuid: workClientUuid() }
  if (value === 'repotting') return { ...base, ...(memo.value.trim() ? { memo: memo.value.trim() } : {}), client_uuid: workClientUuid() }
  return { zone_id: Number(destinationId.value), moved_at: toJstSql(workedAt.value) }
}
function isWorkedAtInRange(value: string) {
  return value >= workedAtBounds.value.min && value <= workedAtBounds.value.max
}
async function send() {
  if (!kind.value || busy.value) return
  workedAtBounds.value = workedAtWindow(new Date())
  if (!isWorkedAtInRange(workedAt.value)) {
    requestError.value = '実施日時は許容範囲内で指定してください。'
    return
  }
  if (!pending.value) pending.value = { kind: kind.value, payload: payloadFor(kind.value) }
  busy.value = true; requestError.value = ''
  const request = pending.value
  try {
    const api = props.adapter ?? orchidAdapter
    if (request.kind === 'watering') await api.recordWatering(props.item.plant.id, request.payload)
    if (request.kind === 'fertilizing') await api.recordFertilization(props.item.plant.id, request.payload)
    if (request.kind === 'repotting') await api.recordRepotting(props.item.plant.id, request.payload)
    if (request.kind === 'movement') await api.recordMovement(props.item.plant.id, request.payload)
    kind.value = null; pending.value = null; clientUuid.value = null
    await props.onSaved?.()
  } catch (error) {
    const response = (error as { response?: { status?: number; data?: { errors?: Record<string, unknown>; message?: unknown } } })?.response
    const status = response?.status
    if (status === 422) {
      const field = request.kind === 'movement' ? 'moved_at' : 'worked_at'
      const fieldError = response?.data?.errors?.[field]
      const message = Array.isArray(fieldError) ? fieldError.find(value => typeof value === 'string') : fieldError
      if (typeof message === 'string') {
        requestError.value = message
        pending.value = null
      } else requestError.value = '送信に失敗しました。再試行できます。'
    } else if (status === 409) {
      requestError.value = '同じ内容の記録がある可能性があります。既存の記録を確認してください。'
      pending.value = null
      conflicted.value = true
      await props.onSaved?.(true)
    } else requestError.value = '送信に失敗しました。再試行できます。'
  } finally { busy.value = false }
}
async function moistureCheck() {
  requestError.value = ''; busy.value = true
  pendingMoistureUuid.value ??= uuid()
  try { await (props.adapter ?? orchidAdapter).recordMoistureCheck(props.item.plant.id, { client_uuid: pendingMoistureUuid.value }); pendingMoistureUuid.value = null; await props.onSaved?.() }
  catch (error) {
    const status = (error as { response?: { status?: number } })?.response?.status
    requestError.value = status === 409 ? '既存の記録を確認してください。' : '送信に失敗しました。'
    if (status === 409) { pendingMoistureUuid.value = null; await props.onSaved?.(true) }
  } finally { busy.value = false }
}
</script>
<template>
  <article class="min-w-0 rounded border border-slate-300 p-4 break-words">
    <h2 class="text-xl font-bold">{{ item.plant.name }}</h2>
    <p>系統: {{ item.plant.category ?? '不明' }} / 置き場: {{ item.zone?.name ?? '未設定' }}</p>
    <UrgencyBadge :urgency="item.urgency === 'high' ? null : item.urgency" />
    <section v-for="(proposal, key) in item.proposals" :key="key" class="mt-4 border-t border-slate-200 pt-3">
      <h3 class="font-bold">{{ labels[key] }}</h3>
      <UrgencyBadge :urgency="proposal.urgency" />
      <p>{{ proposal.action }}</p>
      <p v-if="proposal.due_on">期限: {{ proposal.due_on }}</p>
      <p v-if="proposal.uncertainty">{{ proposal.uncertainty }}</p>
      <ul v-if="proposal.reasons.length"><li v-for="(reason, index) in proposal.reasons" :key="index">{{ reason.text }}</li></ul>
      <div v-if="proposal.unconfirmed.length"><p>未確認:</p><ul><li v-for="(entry, index) in proposal.unconfirmed" :key="index">{{ entry }}</li></ul></div>
      <template v-if="key === 'watering'"><button class="mt-2 rounded border px-3 py-2" :aria-label="`${item.plant.name}:まだ湿っていた`" :disabled="busy" @click="moistureCheck">まだ湿っていた</button></template>
      <template v-if="candidates(key, proposal.status)">
        <p v-if="deferred?.[proposalKey(key)]" role="status">{{ deferred?.[proposalKey(key)] }}中</p>
        <button v-if="deferred?.[proposalKey(key)]" class="mt-2 rounded border px-3 py-2" :aria-label="`${item.plant.name}:${labels[key]}を元に戻す`" @click="onUndo?.(proposalKey(key))">元に戻す</button>
        <template v-else>
          <button class="mt-2 rounded border px-3 py-2" :aria-label="`${item.plant.name}:${labels[key]}を記録`" @click="openForm(key)">{{ key === 'watering' ? '水やりを記録' : '実施を記録' }}</button>
          <button class="mt-2 ml-2 rounded border px-3 py-2" :aria-label="`${item.plant.name}:${labels[key]}を後で確認`" @click="onDefer?.(proposalKey(key), '後で確認')">後で確認</button>
          <button class="mt-2 ml-2 rounded border px-3 py-2" :aria-label="`${item.plant.name}:${labels[key]}を見送り`" @click="onDefer?.(proposalKey(key), '見送り')">見送り</button>
        </template>
      </template>
      <label v-if="key === 'watering' && !proposal.status" class="sr-only">水やり</label>
    </section>
    <div v-if="kind" role="dialog" aria-modal="true" class="mt-4 rounded border p-4">
      <h3 class="font-bold">{{ labels[kind] }}の記録</h3>
      <form @submit.prevent="send">
        <template v-if="kind === 'fertilizing'">
          <label class="block">製品<select v-model="productKey" aria-label="施肥製品" required :disabled="!!pending" class="block rounded border p-2"><option disabled value="">選択してください</option><option v-for="product in products" :key="product[0]" :value="product[0]">{{ product[1] }}</option></select></label>
          <label v-if="productKey === 'other'" class="block">製品名<input v-model="productName" aria-label="製品名" maxlength="100" required :disabled="!!pending" class="block rounded border p-2"></label>
          <label class="block">量<input v-model="quantity" aria-label="量" maxlength="100" required :disabled="!!pending" class="block rounded border p-2"></label>
        </template>
        <label v-if="kind !== 'movement'" class="block">実施日時<input v-model="workedAt" aria-label="実施日時" type="datetime-local" required :min="workedAtBounds.min" :max="workedAtBounds.max" :disabled="!!pending" class="block rounded border p-2"></label>
        <label v-if="kind === 'movement'" class="block">移動先<select v-model="destinationId" aria-label="移動先" required :disabled="!!pending" class="block rounded border p-2"><option disabled value="">選択してください</option><option v-for="zone in (item.proposals.movement.destination_candidates as {id:number;name:string}[])" :key="zone.id" :value="String(zone.id)">{{ zone.name }}</option></select></label>
        <label v-if="kind === 'movement'" class="block">実施日時<input v-model="workedAt" aria-label="実施日時" type="datetime-local" required :min="workedAtBounds.min" :max="workedAtBounds.max" :disabled="!!pending" class="block rounded border p-2"></label>
        <label v-if="kind === 'repotting'" class="block">メモ<input v-model="memo" aria-label="メモ" maxlength="500" :disabled="!!pending" class="block rounded border p-2"></label>
        <p v-if="requestError" role="alert">{{ requestError }}</p>
        <button v-if="!pending" type="submit" class="mt-3 rounded border px-4 py-2" :disabled="busy || conflicted">保存</button>
        <button type="button" class="mt-3 ml-2 rounded border px-4 py-2" :disabled="busy" @click="kind = null; pending = null">キャンセル</button>
        <button v-if="pending && requestError" type="button" class="mt-3 ml-2 rounded border px-4 py-2" aria-label="送信を再試行" :disabled="busy" @click="send">送信を再試行</button>
      </form>
    </div>
    <p v-if="requestError && !kind" role="alert">{{ requestError }}</p>
  </article>
</template>
