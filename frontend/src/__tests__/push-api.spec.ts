import { beforeEach, describe, expect, it, vi } from 'vitest'

const http = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() }))
vi.mock('axios', () => ({
  default: { create: () => http, isAxiosError: (e: unknown) => !!(e as { isAxiosError?: boolean })?.isAxiosError },
}))
import { pushAdapter } from '@/api/push'

beforeEach(() => { http.get.mockReset(); http.post.mockReset(); http.delete.mockReset() })

describe('push adapter', () => {
  it('reads public_key from GET /api/orchid/push/public-key', async () => {
    http.get.mockResolvedValue({ data: { public_key: 'BKey' } })
    expect(await pushAdapter.getPublicKey()).toBe('BKey')
    expect(http.get).toHaveBeenCalledWith('/api/orchid/push/public-key')
  })
  it('posts the subscription to /api/orchid/push/subscriptions and returns the controller shape', async () => {
    const body = { endpoint: 'https://push.example.com/abc', keys: { p256dh: 'P', auth: 'A' } }
    http.post.mockResolvedValue({ data: { id: 7, active: true, created_at: '2026-12-15T15:00:00+09:00' } })
    expect(await pushAdapter.subscribe(body)).toEqual({ id: 7, active: true, created_at: '2026-12-15T15:00:00+09:00' })
    expect(http.post).toHaveBeenCalledWith('/api/orchid/push/subscriptions', body)
  })
  it('deletes by id and treats 404 as already gone', async () => {
    http.delete.mockResolvedValueOnce({ data: {} })
    await pushAdapter.unsubscribe(7)
    expect(http.delete).toHaveBeenCalledWith('/api/orchid/push/subscriptions/7')
    http.delete.mockRejectedValueOnce({ isAxiosError: true, response: { status: 404 } })
    await expect(pushAdapter.unsubscribe(8)).resolves.toBeUndefined()
    http.delete.mockRejectedValueOnce({ isAxiosError: true, response: { status: 500 } })
    await expect(pushAdapter.unsubscribe(9)).rejects.toBeDefined()
  })
})
