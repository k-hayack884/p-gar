import { describe, expect, it, vi } from 'vitest'
const { get, post, create } = vi.hoisted(() => { const get = vi.fn(); const post = vi.fn(); return { get, post, create: vi.fn(() => ({ get, post })) } })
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

  it('uses the plant-scoped POST contracts for each record type', async () => {
    post.mockResolvedValue({ data: { ok: true } })
    const payload = { worked_at: '2026-12-06T18:30:00+09:00' }
    await orchidAdapter.recordFertilization(7, payload)
    await orchidAdapter.recordRepotting(7, payload)
    await orchidAdapter.recordMovement(7, { zone_id: 3, moved_at: '2026-12-06 18:30:00' })
    await orchidAdapter.recordWatering(7, { ...payload, client_uuid: 'uuid' })
    await orchidAdapter.recordMoistureCheck(7, { client_uuid: 'uuid' })
    expect(post.mock.calls.map(([url]) => url)).toEqual([
      '/api/orchid/plants/7/fertilizations', '/api/orchid/plants/7/repottings',
      '/api/orchid/plants/7/moves', '/api/orchid/plants/7/waterings', '/api/orchid/plants/7/moisture-checks',
    ])
    expect(post).toHaveBeenNthCalledWith(3, '/api/orchid/plants/7/moves', { zone_id: 3, moved_at: '2026-12-06 18:30:00' })
  })
})
