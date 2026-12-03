// @vitest-environment jsdom
import { mount, flushPromises } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory } from 'vue-router'
import { createAppRouter } from '@/router'
import { orchidAdapterKey } from '@/api/orchid'
import OrchidView from '@/views/OrchidView.vue'
import OrchidList from '@/components/orchid/OrchidList.vue'
import UrgencyBadge from '@/components/orchid/UrgencyBadge.vue'
import type { OrchidItem, Proposal } from '@/types/orchid'

const proposal: Proposal = { action: '確認する', due_on: null, reasons: [{ type: 'test', text: '理由' }], uncertainty: '系統の基準は不明', unconfirmed: ['category'], urgency: null, evidence: {} }
const item = (id: number, name: string): OrchidItem => ({ plant: { id, name, category: null }, zone: null, urgency: 'medium', proposals: { watering: { ...proposal, next_check_on: null }, fertilizing: proposal, repotting: proposal, movement: { ...proposal, calculated_at: null, destination_candidates: [] } } })

describe('洋蘭一覧', () => {
  it('API の同順位を含む順を維持し不確かさと未確認を表示する', () => {
    const wrapper = mount(OrchidList, { props: { items: [item(2, '二番'), item(1, '一番')] } })
    expect(wrapper.findAll('h2').map(h => h.text())).toEqual(['二番', '一番'])
    expect(wrapper.text()).toContain('系統の基準は不明')
    expect(wrapper.text()).toContain('category')
    expect(wrapper.text()).not.toContain('確認済み')
  })
  it.each([['high', '緊急度 高'], ['medium', '緊急度 中'], ['low', '緊急度 低'], [null, '緊急度なし']] as const)('緊急度 %s を文字で表示する', (urgency, expected) => {
    expect(mount(UrgencyBadge, { props: { urgency } }).text()).toContain(expected)
  })
  it('読み込みと空を区別する', async () => {
    let resolve!: (value: { as_of: string; items: OrchidItem[] }) => void
    const getCareProposals = vi.fn(() => new Promise<{ as_of: string; items: OrchidItem[] }>(r => { resolve = r }))
    const wrapper = mount(OrchidView, { global: { provide: { [orchidAdapterKey as symbol]: { getCareProposals } } } })
    expect(wrapper.text()).toContain('読み込み中')
    resolve({ as_of: '2026-12-03T00:00:00+09:00', items: [] }); await flushPromises()
    expect(wrapper.text()).toContain('洋蘭はありません')
  })
  it('取得失敗から再試行する', async () => {
    const getCareProposals = vi.fn().mockRejectedValueOnce(new Error()).mockResolvedValueOnce({ as_of: 'now', items: [item(1, '蘭')] })
    const wrapper = mount(OrchidView, { global: { provide: { [orchidAdapterKey as symbol]: { getCareProposals } } } })
    await flushPromises(); expect(wrapper.text()).toContain('取得に失敗')
    await wrapper.get('button').trigger('click'); await flushPromises()
    expect(getCareProposals).toHaveBeenCalledTimes(2); expect(wrapper.text()).toContain('蘭')
  })
  it('未認証では一覧へ入れない', async () => {
    setActivePinia(createPinia()); const router = createAppRouter(createMemoryHistory())
    await router.push('/orchids'); expect(router.currentRoute.value.name).toBe('login')
  })
})
