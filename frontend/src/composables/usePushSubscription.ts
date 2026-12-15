import { inject, ref } from 'vue'
import { pushAdapter, pushAdapterKey } from '@/api/push'
import { browserPushEnv, pushEnvKey, urlBase64ToUint8Array } from '@/lib/pushEnv'

export type PushStatus = 'loading' | 'ios-install' | 'unsupported' | 'ready'

export function usePushSubscription() {
  const adapter = inject(pushAdapterKey, pushAdapter)
  const env = inject(pushEnvKey, browserPushEnv)
  const status = ref<PushStatus>('loading')
  const permission = ref<NotificationPermission>('default')
  const subscribed = ref(false)
  const needsReset = ref(false)
  const busy = ref(false)
  const error = ref('')

  async function load() {
    // iOS は「ホーム画面に追加」前だと PushManager が無いので、対応可否より先に見る
    if (env.isIos() && !env.isStandalone()) { status.value = 'ios-install'; return }
    if (!env.isSupported()) { status.value = 'unsupported'; return }
    permission.value = env.permission()
    status.value = 'ready'
    const stored = env.readStored()
    if (!stored) { subscribed.value = false; needsReset.value = false; return }
    try {
      const sub = await (await env.registration()).pushManager.getSubscription()
      if (!sub) {
        subscribed.value = false
        needsReset.value = permission.value !== 'denied'
        return
      }
      const key = await adapter.getPublicKey()
      needsReset.value = key !== stored.public_key
      subscribed.value = !needsReset.value
    } catch { /* 状態を確かめられないときはバナーを出さない */ }
  }

  async function subscribe() {
    busy.value = true
    error.value = ''
    try {
      // 許可の確認は利用者の操作の直後に出す（iOS の要件）。ネットワークより先に呼ぶ
      if (permission.value === 'default') permission.value = await env.requestPermission()
      if (permission.value !== 'granted') return
      const key = await adapter.getPublicKey()
      const pushManager = (await env.registration()).pushManager
      const stored = env.readStored()
      let sub = await pushManager.getSubscription()
      if (sub && stored && stored.public_key !== key) {
        await sub.unsubscribe()
        sub = null
        void adapter.unsubscribe(stored.id).catch(() => {})
      }
      sub ??= await pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: urlBase64ToUint8Array(key) })
      const json = sub.toJSON()
      const res = await adapter.subscribe({
        endpoint: json.endpoint ?? sub.endpoint,
        keys: { p256dh: json.keys?.p256dh ?? '', auth: json.keys?.auth ?? '' },
      })
      if (!res.active) throw new Error('inactive')
      env.writeStored({ id: res.id, public_key: key })
      subscribed.value = true
      needsReset.value = false
    } catch {
      error.value = '購読に失敗しました。もう一度お試しください。'
    } finally { busy.value = false }
  }

  async function unsubscribe() {
    busy.value = true
    error.value = ''
    try {
      const stored = env.readStored()
      if (stored) await adapter.unsubscribe(stored.id)
      const sub = await (await env.registration()).pushManager.getSubscription()
      await sub?.unsubscribe()
      env.clearStored()
      subscribed.value = false
      needsReset.value = false
    } catch {
      error.value = '解除に失敗しました。もう一度お試しください。'
    } finally { busy.value = false }
  }

  return { status, permission, subscribed, needsReset, busy, error, load, subscribe, unsubscribe }
}
