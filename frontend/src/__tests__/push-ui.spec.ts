// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { orchidAdapterKey } from '@/api/orchid'
import { pushAdapterKey, type PushAdapter } from '@/api/push'
import { browserPushEnv, pushEnvKey, urlBase64ToUint8Array, type PushEnv, type PushSubscriptionLike } from '@/lib/pushEnv'
import PushResetBanner from '@/components/push/PushResetBanner.vue'
import PushSettingsPanel from '@/components/push/PushSettingsPanel.vue'
import OrchidView from '@/views/OrchidView.vue'
import type { StoredPushSubscription } from '@/types/push'

const KEY = 'BNcRdreALRFXTkOOUHK1EtK2wtaz5Ry4YfYCA_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM'
const OTHER_KEY = 'BOtherKeyAfterRotation_0QTpQtUbVlUls0VJXg7A8u-Ts1XbjhazAkj7I99e8QcYP7DkM'
// Controller の応答の形（PushSubscriptionController::store）
const stored201 = { id: 7, active: true, created_at: '2026-12-15T15:00:00+09:00' }

function fakeSub(): PushSubscriptionLike & { unsubscribe: ReturnType<typeof vi.fn> } {
  return {
    endpoint: 'https://push.example.com/abc',
    toJSON: () => ({ endpoint: 'https://push.example.com/abc', keys: { p256dh: 'P256', auth: 'AUTH' }, expirationTime: null } as never),
    unsubscribe: vi.fn().mockResolvedValue(true),
  }
}
function setup(over: { env?: Partial<PushEnv>, existing?: PushSubscriptionLike | null, stored?: StoredPushSubscription | null, api?: Partial<PushAdapter> } = {}) {
  let stored = over.stored ?? null
  let current = over.existing ?? null
  const created = fakeSub()
  const subscribe = vi.fn().mockImplementation(async () => { current = created; return created })
  const getSubscription = vi.fn().mockImplementation(async () => current)
  const env: PushEnv = {
    isIos: () => false, isStandalone: () => false, isSupported: () => true,
    permission: () => 'granted', requestPermission: vi.fn().mockResolvedValue('granted'),
    registration: async () => ({ pushManager: { getSubscription, subscribe } }),
    readStored: () => stored, writeStored: v => { stored = v }, clearStored: () => { stored = null },
    ...over.env,
  }
  const api: PushAdapter = {
    getPublicKey: vi.fn().mockResolvedValue(KEY),
    subscribe: vi.fn().mockResolvedValue(stored201),
    unsubscribe: vi.fn().mockResolvedValue(undefined),
    ...over.api,
  }
  const provide = { [pushEnvKey as symbol]: env, [pushAdapterKey as symbol]: api }
  return { env, api, subscribe, created, provide, getStored: () => stored }
}
const mountPanel = async (s: ReturnType<typeof setup>) => { const w = mount(PushSettingsPanel, { global: { provide: s.provide } }); await flushPromises(); return w }
const button = (w: ReturnType<typeof mount>, label: string) => w.findAll('button').find(b => b.text() === label)!

describe('push settings panel', () => {
  it('subscribes with the public key and posts only endpoint and keys', async () => {
    const s = setup({ env: { permission: () => 'default' } })
    let granted = false
    s.env.requestPermission = vi.fn().mockImplementation(async () => { granted = true; return 'granted' })
    const w = await mountPanel(s)
    await button(w, '購読する').trigger('click'); await flushPromises()
    expect(granted).toBe(true)
    expect(s.api.getPublicKey).toHaveBeenCalledTimes(1)
    const opts = s.subscribe.mock.calls[0]![0]
    expect(opts.userVisibleOnly).toBe(true)
    expect(Array.from(opts.applicationServerKey as Uint8Array)).toEqual(Array.from(urlBase64ToUint8Array(KEY)))
    expect(s.api.subscribe).toHaveBeenCalledWith({ endpoint: 'https://push.example.com/abc', keys: { p256dh: 'P256', auth: 'AUTH' } })
    expect(s.getStored()).toEqual({ id: 7, public_key: KEY })
    expect(w.text()).toContain('通知は有効です')
    expect(button(w, '購読する').attributes('disabled')).toBeDefined()
    expect(button(w, '解除する').attributes('disabled')).toBeUndefined()
  })

  it('asks for permission before any network call', async () => {
    const order: string[] = []
    const s = setup({ env: { permission: () => 'default' }, api: { getPublicKey: vi.fn().mockImplementation(async () => { order.push('key'); return KEY }) } })
    s.env.requestPermission = vi.fn().mockImplementation(async () => { order.push('permission'); return 'granted' })
    const w = await mountPanel(s)
    await button(w, '購読する').trigger('click'); await flushPromises()
    expect(order).toEqual(['permission', 'key'])
  })

  it('does not subscribe when permission is refused', async () => {
    const s = setup({ env: { permission: () => 'default' } })
    s.env.requestPermission = vi.fn().mockResolvedValue('denied')
    const w = await mountPanel(s)
    await button(w, '購読する').trigger('click'); await flushPromises()
    expect(s.api.subscribe).not.toHaveBeenCalled()
    expect(w.text()).toContain('ブロックされています')
    expect(button(w, '購読する').attributes('disabled')).toBeDefined()
  })

  it('shows a retryable error when the API rejects', async () => {
    const s = setup({ api: { subscribe: vi.fn().mockRejectedValue(new Error('503')) } })
    const w = await mountPanel(s)
    await button(w, '購読する').trigger('click'); await flushPromises()
    expect(w.text()).toContain('購読に失敗しました')
    expect(s.getStored()).toBeNull()
    expect(button(w, '購読する').attributes('disabled')).toBeUndefined()
  })

  it('treats an inactive subscription response as a failure and stores nothing', async () => {
    const s = setup({ api: { subscribe: vi.fn().mockResolvedValue({ ...stored201, active: false }) } })
    const w = await mountPanel(s)
    await button(w, '購読する').trigger('click'); await flushPromises()
    expect(w.text()).toContain('購読に失敗しました')
    expect(s.getStored()).toBeNull()
    expect(w.text()).not.toContain('通知は有効です')
    expect(button(w, '購読する').attributes('disabled')).toBeUndefined()
  })

  it('unsubscribes through DELETE by stored id and drops the browser subscription', async () => {
    const existing = fakeSub()
    const s = setup({ existing, stored: { id: 7, public_key: KEY } })
    const w = await mountPanel(s)
    expect(w.text()).toContain('通知は有効です')
    await button(w, '解除する').trigger('click'); await flushPromises()
    expect(s.api.unsubscribe).toHaveBeenCalledWith(7)
    expect(existing.unsubscribe).toHaveBeenCalled()
    expect(s.getStored()).toBeNull()
    expect(w.text()).not.toContain('通知は有効です')
  })

  it('keeps the subscription when DELETE fails', async () => {
    const existing = fakeSub()
    const s = setup({ existing, stored: { id: 7, public_key: KEY }, api: { unsubscribe: vi.fn().mockRejectedValue(new Error('500')) } })
    const w = await mountPanel(s)
    await button(w, '解除する').trigger('click'); await flushPromises()
    expect(existing.unsubscribe).not.toHaveBeenCalled()
    expect(s.getStored()).toEqual({ id: 7, public_key: KEY })
    expect(w.text()).toContain('解除に失敗しました')
  })
})

describe('iOS install guard', () => {
  const ios = { isIos: () => true, isStandalone: () => false, isSupported: () => false }
  it('disables subscribe in a Safari tab and shows the steps', async () => {
    const s = setup({ env: ios })
    const w = await mountPanel(s)
    expect(button(w, '購読する').attributes('disabled')).toBeDefined()
    const guide = w.get('[data-testid="ios-guide"]').text()
    for (const step of ['共有ボタン', 'ホーム画面に追加', 'ホーム画面のアイコンから開く']) expect(guide).toContain(step)
    await button(w, '購読する').trigger('click'); await flushPromises()
    expect(s.api.subscribe).not.toHaveBeenCalled()
    expect(s.api.getPublicKey).not.toHaveBeenCalled()
  })
  it('enables subscribe once installed to the home screen', async () => {
    const w = await mountPanel(setup({ env: { isIos: () => true, isStandalone: () => true } }))
    expect(w.find('[data-testid="ios-guide"]').exists()).toBe(false)
    expect(button(w, '購読する').attributes('disabled')).toBeUndefined()
  })
  it('does not show the guide on non-iOS unsupported browsers', async () => {
    const w = await mountPanel(setup({ env: { isSupported: () => false } }))
    expect(w.find('[data-testid="ios-guide"]').exists()).toBe(false)
    expect(w.text()).toContain('通知を使えません')
  })
})

describe('re-setup banner', () => {
  const mountBanner = async (s: ReturnType<typeof setup>) => { const w = mount(PushResetBanner, { global: { provide: s.provide } }); await flushPromises(); return w }

  it('appears when the public key differs from the one saved at subscribe time, and resubscribes', async () => {
    const old = fakeSub()
    const s = setup({ existing: old, stored: { id: 7, public_key: OTHER_KEY } })
    const w = await mountBanner(s)
    expect(w.text()).toContain('通知の再設定が必要です')
    await button(w, '再購読する').trigger('click'); await flushPromises()
    expect(old.unsubscribe).toHaveBeenCalled()
    expect(s.api.unsubscribe).toHaveBeenCalledWith(7)
    expect(s.subscribe).toHaveBeenCalledTimes(1)
    expect(s.getStored()).toEqual({ id: 7, public_key: KEY })
    expect(w.find('[role="alert"]').exists()).toBe(false)
  })

  it('appears when the subscription has expired in the browser', async () => {
    const s = setup({ existing: null, stored: { id: 7, public_key: KEY } })
    const w = await mountBanner(s)
    expect(w.text()).toContain('通知の再設定が必要です')
    await button(w, '再購読する').trigger('click'); await flushPromises()
    expect(s.subscribe).toHaveBeenCalledTimes(1)
    expect(w.find('[role="alert"]').exists()).toBe(false)
  })

  it('stays hidden when the key matches, or nothing was ever subscribed', async () => {
    expect((await mountBanner(setup({ existing: fakeSub(), stored: { id: 7, public_key: KEY } }))).find('[role="alert"]').exists()).toBe(false)
    const none = setup()
    expect((await mountBanner(none)).find('[role="alert"]').exists()).toBe(false)
    expect(none.api.getPublicKey).not.toHaveBeenCalled()
  })

  it('stays hidden when the key lookup fails', async () => {
    const s = setup({ existing: fakeSub(), stored: { id: 7, public_key: KEY }, api: { getPublicKey: vi.fn().mockRejectedValue(new Error('503')) } })
    expect((await mountBanner(s)).find('[role="alert"]').exists()).toBe(false)
  })

  it('is mounted on the orchid page and does not break it when push is unsupported', async () => {
    const s = setup({ env: { isSupported: () => false }, stored: { id: 7, public_key: OTHER_KEY } })
    const orchid = { getCareProposals: vi.fn().mockResolvedValue({ as_of: 'now', items: [] }) }
    const w = mount(OrchidView, { global: { provide: { ...s.provide, [orchidAdapterKey as symbol]: orchid } } })
    await flushPromises()
    expect(w.text()).toContain('洋蘭はありません')
    expect(w.text()).not.toContain('通知の再設定が必要です')
    expect(s.api.getPublicKey).not.toHaveBeenCalled()
  })

  it('shows the banner on the orchid page when the key was rotated', async () => {
    const s = setup({ existing: fakeSub(), stored: { id: 7, public_key: OTHER_KEY } })
    const orchid = { getCareProposals: vi.fn().mockResolvedValue({ as_of: 'now', items: [] }) }
    const w = mount(OrchidView, { global: { provide: { ...s.provide, [orchidAdapterKey as symbol]: orchid } } })
    await flushPromises()
    expect(w.text()).toContain('通知の再設定が必要です')
  })
})

describe('browserPushEnv', () => {
  it('works when localStorage throws', () => {
    const boom = { getItem: () => { throw new Error('blocked') }, setItem: () => { throw new Error('blocked') }, removeItem: () => { throw new Error('blocked') } }
    vi.stubGlobal('localStorage', boom)
    try {
      // 陽性対照: 差し替えが効いていて、素の呼び出しは実際に例外になる
      expect(() => localStorage.getItem('x')).toThrow('blocked')
      expect(browserPushEnv.readStored()).toBeNull()
      expect(() => browserPushEnv.writeStored({ id: 1, public_key: 'k' })).not.toThrow()
      expect(() => browserPushEnv.clearStored()).not.toThrow()
    } finally { vi.unstubAllGlobals() }
  })
  it('round-trips the stored subscription and rejects malformed values', () => {
    const data = new Map<string, string>()
    vi.stubGlobal('localStorage', { getItem: (k: string) => data.get(k) ?? null, setItem: (k: string, v: string) => data.set(k, v), removeItem: (k: string) => data.delete(k) })
    try {
      browserPushEnv.writeStored({ id: 3, public_key: 'abc' })
      expect(browserPushEnv.readStored()).toEqual({ id: 3, public_key: 'abc' })
      data.set('p-gar:push-subscription', '{"id":"x"}')
      expect(browserPushEnv.readStored()).toBeNull()
      data.set('p-gar:push-subscription', 'not json')
      expect(browserPushEnv.readStored()).toBeNull()
    } finally { vi.unstubAllGlobals() }
  })
  it('detects iPhone, iPadOS desktop-class UA, and standalone mode', () => {
    const ua = vi.spyOn(navigator, 'userAgent', 'get')
    ua.mockReturnValue('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15')
    expect(browserPushEnv.isIos()).toBe(true)
    ua.mockReturnValue('Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15')
    expect(browserPushEnv.isIos()).toBe(false)
    vi.spyOn(navigator, 'platform', 'get').mockReturnValue('MacIntel')
    Object.defineProperty(navigator, 'maxTouchPoints', { value: 5, configurable: true })
    expect(browserPushEnv.isIos()).toBe(true)
    vi.stubGlobal('matchMedia', (q: string) => ({ matches: q === '(display-mode: standalone)' }))
    expect(browserPushEnv.isStandalone()).toBe(true)
    vi.unstubAllGlobals(); vi.restoreAllMocks()
    Reflect.deleteProperty(navigator, 'maxTouchPoints')
  })
})
