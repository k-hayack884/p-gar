import type { InjectionKey } from 'vue'
import type { StoredPushSubscription } from '@/types/push'

export interface PushSubscriptionLike {
  endpoint: string
  toJSON(): { endpoint?: string, keys?: Record<string, string> }
  unsubscribe(): Promise<boolean>
}
export interface PushRegistrationLike {
  pushManager: {
    getSubscription(): Promise<PushSubscriptionLike | null>
    subscribe(options: { userVisibleOnly: boolean, applicationServerKey: BufferSource }): Promise<PushSubscriptionLike>
  }
}
export interface PushEnv {
  isIos(): boolean
  isStandalone(): boolean
  isSupported(): boolean
  permission(): NotificationPermission
  requestPermission(): Promise<NotificationPermission>
  registration(): Promise<PushRegistrationLike>
  readStored(): StoredPushSubscription | null
  writeStored(value: StoredPushSubscription): void
  clearStored(): void
}
export const pushEnvKey: InjectionKey<PushEnv> = Symbol('pushEnv')

const STORAGE_KEY = 'p-gar:push-subscription'

export function urlBase64ToUint8Array(value: string): Uint8Array<ArrayBuffer> {
  const base64 = (value + '='.repeat((4 - (value.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/')
  const raw = atob(base64)
  const out = new Uint8Array(raw.length)
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i)
  return out
}

export const browserPushEnv: PushEnv = {
  isIos() {
    return /iPad|iPhone|iPod/.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
  },
  isStandalone() {
    return (navigator as Navigator & { standalone?: boolean }).standalone === true || window.matchMedia?.('(display-mode: standalone)').matches === true
  },
  isSupported() { return 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window },
  permission() { return Notification.permission },
  requestPermission() { return Notification.requestPermission() },
  registration() { return navigator.serviceWorker.ready as Promise<PushRegistrationLike> },
  readStored() {
    try {
      const raw = localStorage.getItem(STORAGE_KEY)
      const v = raw ? JSON.parse(raw) : null
      return v && Number.isInteger(v.id) && typeof v.public_key === 'string' ? { id: v.id, public_key: v.public_key } : null
    } catch { return null }
  },
  writeStored(value) { try { localStorage.setItem(STORAGE_KEY, JSON.stringify(value)) } catch { /* 保存できなくても動く */ } },
  clearStored() { try { localStorage.removeItem(STORAGE_KEY) } catch { /* 同上 */ } },
}
