import { describe, expect, it, vi } from 'vitest'
const { get, create } = vi.hoisted(() => { const get = vi.fn(); return { get, create: vi.fn(() => ({ get })) } })
vi.mock('axios', () => ({ default: { create } }))
import { orchidAdapter } from '@/api/orchid'

describe('洋蘭 adapter', () => {
  it('Cookie を伴う一覧 GET の応答を返す', async () => {
    const response = { as_of: '2026-12-03T00:00:00+09:00', items: [] }
    get.mockResolvedValueOnce({ data: response })
    expect(await orchidAdapter.getCareProposals()).toEqual(response)
    expect(create).toHaveBeenCalledWith({ baseURL: 'http://localhost', withCredentials: true })
    expect(get).toHaveBeenCalledWith('/api/orchid/care-proposals')
  })
})
