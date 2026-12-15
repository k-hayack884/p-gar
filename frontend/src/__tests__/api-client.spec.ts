import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

const create = vi.hoisted(() => vi.fn(() => ({ get: vi.fn(), post: vi.fn(), delete: vi.fn() })))
vi.mock('axios', () => ({ default: { create, isAxiosError: () => false } }))

beforeEach(() => { vi.resetModules(); create.mockClear() })
afterEach(() => { vi.unstubAllEnvs() })

describe('api client の baseURL', () => {
  it('VITE_API_BASE_URL が未設定なら従来どおり http://localhost', async () => {
    vi.stubEnv('VITE_API_BASE_URL', undefined as unknown as string)
    const { createApiClient } = await import('@/api/client')
    createApiClient()
    expect(create).toHaveBeenCalledWith({ baseURL: 'http://localhost', withCredentials: true })
  })

  it('空文字なら相対パス（同一オリジン）として扱う', async () => {
    vi.stubEnv('VITE_API_BASE_URL', '')
    const { createApiClient } = await import('@/api/client')
    createApiClient()
    expect(create).toHaveBeenCalledWith({ baseURL: '', withCredentials: true })
  })

  it('環境変数の値で上書きできる', async () => {
    vi.stubEnv('VITE_API_BASE_URL', 'https://example.test')
    const { createApiClient } = await import('@/api/client')
    createApiClient()
    expect(create).toHaveBeenCalledWith({ baseURL: 'https://example.test', withCredentials: true })
  })

  it.each([
    ['@/stores/auth', () => import('@/stores/auth')],
    ['@/api/orchid', () => import('@/api/orchid')],
    ['@/api/push', () => import('@/api/push')],
  ])('%s も同じ設定を使う（環境変数の上書きが全箇所に届く）', async (_name, load) => {
    vi.stubEnv('VITE_API_BASE_URL', '')
    await load()
    expect(create).toHaveBeenCalledTimes(1)
    expect(create).toHaveBeenCalledWith({ baseURL: '', withCredentials: true })
  })
})
