// @vitest-environment node
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it, vi } from 'vitest'

const source = readFileSync(fileURLToPath(new URL('../../public/sw.js', import.meta.url)), 'utf8')

function loadSw() {
  const listeners: Record<string, (event: unknown) => void> = {}
  const showNotification = vi.fn().mockResolvedValue(undefined)
  const openWindow = vi.fn().mockResolvedValue(undefined)
  const self = {
    addEventListener: (type: string, fn: (event: unknown) => void) => { listeners[type] = fn },
    registration: { showNotification },
    clients: { openWindow, claim: vi.fn() },
    skipWaiting: vi.fn(),
  }
  new Function('self', source)(self)
  return { listeners, showNotification, openWindow }
}
function push(sw: ReturnType<typeof loadSw>, data: unknown) {
  const waits: Promise<unknown>[] = []
  sw.listeners.push!({ data, waitUntil: (p: Promise<unknown>) => waits.push(p) })
  return waits
}
const payload = { v: 1, kind: 'move_required', due_on: '2026-12-20', tag: 'window:42', url: '/orchids' }

describe('sw.js push', () => {
  it('shows only the fixed text, due date, tag and url', async () => {
    const sw = loadSw()
    await Promise.all(push(sw, { json: () => payload }))
    expect(sw.showNotification).toHaveBeenCalledTimes(1)
    const [title, options] = sw.showNotification.mock.calls[0]!
    expect(title).toBe('移動が必要です')
    expect(options).toEqual({ body: '確認期限: 2026-12-20', tag: 'window:42', icon: '/icons/icon-192.png', data: { url: '/orchids' } })
  })

  it('does not echo stock, placement or temperature even when the payload carries them', async () => {
    const sw = loadSw()
    await Promise.all(push(sw, { json: () => ({ ...payload, plant: 'カトレア', placement: 'ベランダ', temperature: -3, body: '最低気温 -3℃', title: 'カトレア' }) }))
    const text = JSON.stringify(sw.showNotification.mock.calls[0])
    for (const leaked of ['カトレア', 'ベランダ', '-3', '気温']) expect(text).not.toContain(leaked)
  })

  it('rejects a due_on that is not a plain date', async () => {
    const sw = loadSw()
    await Promise.all(push(sw, { json: () => ({ ...payload, due_on: '株: カトレア 3℃' }) }))
    expect(sw.showNotification.mock.calls[0]![1].body).toBe('確認期限: アプリで確認してください')
  })

  it.each([
    ['json throws', { json: () => { throw new SyntaxError('bad') } }],
    ['no data', null],
    ['json is a string', { json: () => 'oops' }],
    ['json is null', { json: () => null }],
  ])('still shows the fixed notification when the payload is broken (%s)', async (_name, data) => {
    const sw = loadSw()
    await Promise.all(push(sw, data))
    expect(sw.showNotification).toHaveBeenCalledTimes(1)
    const [title, options] = sw.showNotification.mock.calls[0]!
    expect(title).toBe('移動が必要です')
    expect(options.body).toBe('確認期限: アプリで確認してください')
    expect(options.tag).toBe('move_required')
    expect(options.data).toEqual({ url: '/' })
  })

  it('falls back to a safe path for off-origin urls', async () => {
    const sw = loadSw()
    for (const url of ['https://evil.example/x', '//evil.example', '/\\evil.example', 42]) {
      await Promise.all(push(sw, { json: () => ({ ...payload, url }) }))
    }
    expect(sw.showNotification.mock.calls.map(c => c[1].data.url)).toEqual(['/', '/', '/', '/'])
  })

  it('opens payload.url on click and closes the notification', async () => {
    const sw = loadSw()
    const waits: Promise<unknown>[] = []
    const close = vi.fn()
    sw.listeners.notificationclick!({ notification: { close, data: { url: '/orchids' } }, waitUntil: (p: Promise<unknown>) => waits.push(p) })
    await Promise.all(waits)
    expect(close).toHaveBeenCalled()
    expect(sw.openWindow).toHaveBeenCalledWith('/orchids')
  })
})
