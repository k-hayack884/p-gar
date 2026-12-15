// @vitest-environment node
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it, vi } from 'vitest'

const source = readFileSync(fileURLToPath(new URL('../../public/sw.js', import.meta.url)), 'utf8')
const manifest = JSON.parse(readFileSync(fileURLToPath(new URL('../../public/manifest.webmanifest', import.meta.url)), 'utf8'))

function activate(keys: string[], caches?: object | null) {
  const listeners: Record<string, (event: unknown) => void> = {}
  const claim = vi.fn().mockResolvedValue(undefined)
  const del = vi.fn().mockResolvedValue(true)
  const self = {
    addEventListener: (type: string, fn: (event: unknown) => void) => { listeners[type] = fn },
    registration: { showNotification: vi.fn() },
    clients: { openWindow: vi.fn(), claim },
    skipWaiting: vi.fn(),
    caches: caches === null ? undefined : (caches ?? { keys: vi.fn().mockResolvedValue(keys), delete: del }),
  }
  new Function('self', source)(self)
  const waits: Promise<unknown>[] = []
  listeners.activate!({ waitUntil: (p: Promise<unknown>) => waits.push(p) })
  return { del, claim, done: Promise.all(waits) }
}

describe('sw.js activate の古い precache 除去', () => {
  it('workbox-precache・precache- で始まる名前だけ消す', async () => {
    const sw = activate(['workbox-precache-v2-https://x/', 'workbox-precache', 'precache-v1', 'my-app-data', 'runtime-precache-x', 'workbox-runtime'])
    await sw.done
    expect(sw.del.mock.calls.map(([name]) => name).sort()).toEqual(['precache-v1', 'workbox-precache', 'workbox-precache-v2-https://x/'])
    expect(sw.claim).toHaveBeenCalledTimes(1)
  })

  it('caches が無い環境でも claim は行う', async () => {
    const sw = activate([], null)
    await sw.done
    expect(sw.claim).toHaveBeenCalledTimes(1)
  })

  it('削除に失敗しても claim は行い、activate は失敗しない', async () => {
    const sw = activate([], { keys: vi.fn().mockRejectedValue(new Error('boom')), delete: vi.fn() })
    await expect(sw.done).resolves.toBeDefined()
    expect(sw.claim).toHaveBeenCalledTimes(1)
  })
})

describe('manifest は同一オリジンのルートで動く', () => {
  it('start_url と scope が / で、アイコンは絶対パスのオリジン相対', () => {
    expect(manifest.start_url).toBe('/')
    expect(manifest.scope).toBe('/')
    for (const icon of manifest.icons) expect(icon.src).toMatch(/^\/icons\//)
  })
})
