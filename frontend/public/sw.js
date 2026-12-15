// Web Push 用 Service Worker。通知の文言は固定で、payload からは期限日・tag・url だけを読む。
const TITLE = '移動が必要です'
const DUE_PATTERN = /^\d{4}-\d{2}-\d{2}$/
const FALLBACK_TAG = 'move_required'

function readPayload(event) {
  try {
    const data = event.data ? event.data.json() : null
    return data && typeof data === 'object' ? data : {}
  } catch {
    return {}
  }
}

function safePath(url) {
  return typeof url === 'string' && url.startsWith('/') && !url.startsWith('//') && !url.includes('\\') ? url : '/'
}

function buildNotification(payload) {
  const due = typeof payload.due_on === 'string' && DUE_PATTERN.test(payload.due_on) ? payload.due_on : null
  const tag = typeof payload.tag === 'string' && payload.tag !== '' && payload.tag.length <= 64 ? payload.tag : FALLBACK_TAG
  return {
    title: TITLE,
    options: {
      body: due ? `確認期限: ${due}` : '確認期限: アプリで確認してください',
      tag,
      icon: '/icons/icon-192.png',
      data: { url: safePath(payload.url) },
    },
  }
}

self.addEventListener('install', () => self.skipWaiting())
// 以前の workbox が作った precache だけを消す。それ以外のキャッシュ名には触れない。
const OLD_PRECACHE = /^(workbox-precache|precache-)/

async function removeOldPrecache() {
  try {
    if (!self.caches) return
    const names = await self.caches.keys()
    await Promise.all(names.filter((name) => OLD_PRECACHE.test(name)).map((name) => self.caches.delete(name)))
  } catch {
    // 掃除に失敗しても有効化は止めない
  }
}

self.addEventListener('activate', (event) => event.waitUntil(removeOldPrecache().then(() => self.clients.claim())))

self.addEventListener('push', (event) => {
  const { title, options } = buildNotification(readPayload(event))
  event.waitUntil(self.registration.showNotification(title, options))
})

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const url = safePath(event.notification.data && event.notification.data.url)
  event.waitUntil(self.clients.openWindow(url))
})
