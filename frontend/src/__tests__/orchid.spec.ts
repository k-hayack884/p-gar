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
import OrchidRow from '@/components/orchid/OrchidRow.vue'
import HomeView from '@/views/HomeView.vue'
import { useAuthStore } from '@/stores/auth'
import type { OrchidItem, Proposal } from '@/types/orchid'

const proposal: Proposal = { action: '確認する', due_on: null, reasons: [{ type: 'test', text: '理由' }], uncertainty: '系統の基準は不明', unconfirmed: ['category'], urgency: null, evidence: {} }
const newProposal = (): Proposal => ({ ...proposal, reasons: proposal.reasons.map(reason => ({ ...reason })), unconfirmed: [...proposal.unconfirmed], evidence: { ...proposal.evidence } })
const item = (id: number, name: string): OrchidItem => ({ plant: { id, name, category: null }, zone: null, urgency: 'medium', proposals: { watering: { ...newProposal(), next_check_on: null }, fertilizing: newProposal(), repotting: newProposal(), movement: { ...newProposal(), calculated_at: null, destination_candidates: [] } } })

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
  it.each([['high', '▲'], ['medium', '◆'], ['low', '●'], [null, '○']] as const)('緊急度 %s に形を表示する', (urgency, shape) => {
    expect(mount(UrgencyBadge, { props: { urgency } }).text()).toContain(shape)
  })
  it('未確認項目が空なら未確認も確認済みも表示しない', () => {
    const data = item(1, '蘭')
    for (const p of Object.values(data.proposals)) p.unconfirmed = []
    const text = mount(OrchidRow, { props: { item: data } }).text()
    expect(text).not.toContain('未確認')
    expect(text).not.toContain('確認済み')
  })
  it('株の緊急度が null のとき緊急度なしを表示する', () => {
    const data = item(1, '蘭'); data.urgency = null
    const wrapper = mount(OrchidRow, { props: { item: data } })
    expect(wrapper.findComponent(UrgencyBadge).text()).toContain('緊急度なし')
  })
  it('株のバッジを提案より前に株の緊急度で表示する', () => {
    const data = item(1, '蘭')
    const wrapper = mount(OrchidRow, { props: { item: data } })
    const article = wrapper.get('article').element
    const sections = wrapper.findAll('section')
    const badges = wrapper.findAllComponents(UrgencyBadge)
    const plantBadges = badges.filter(badge => !sections.some(section => section.element.contains(badge.element)))
    expect(plantBadges).toHaveLength(1)
    expect(plantBadges[0]!.text()).toContain('◆ 緊急度 中')
    expect(article.compareDocumentPosition(plantBadges[0]!.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
    expect(plantBadges[0]!.element.compareDocumentPosition(sections[0]!.element) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy()
  })
  it('系統と置き場が null のとき代替表示し水やり確認だけは株ごとに出す', () => {
    const wrapper = mount(OrchidRow, { props: { item: item(1, '蘭') } })
    expect(wrapper.text()).toContain('系統: 不明')
    expect(wrapper.text()).toContain('置き場: 未設定')
    expect(wrapper.findAll('button').map(button => button.text())).toEqual(['まだ湿っていた'])
  })
  it.each(['watering', 'fertilizing', 'repotting', 'movement'] as const)('提案 %s の緊急度を行内に表示する', (key) => {
    for (const [urgency, expected] of [['medium', '◆ 緊急度 中'], ['low', '● 緊急度 低'], [null, '○ 緊急度なし']] as const) {
      const data = item(1, '蘭'); data.proposals[key].urgency = urgency
      const wrapper = mount(OrchidRow, { props: { item: data } })
      const keys = Object.keys(data.proposals)
      expect(wrapper.findAll('section')[keys.indexOf(key)]!.text()).toContain(expected)
    }
  })
  it('異なる提案の緊急度を各セクションに表示する', () => {
    const data = item(1, '蘭')
    data.proposals.watering.urgency = 'medium'
    data.proposals.fertilizing.urgency = 'low'
    data.proposals.repotting.urgency = null
    data.proposals.movement.urgency = 'medium'
    const sections = mount(OrchidRow, { props: { item: data } }).findAll('section')
    expect(sections.map(section => section.getComponent(UrgencyBadge).text())).toEqual(['◆ 緊急度 中', '● 緊急度 低', '○ 緊急度なし', '◆ 緊急度 中'])
  })
  it('ホームの洋蘭リンクから一覧へ遷移する', async () => {
    setActivePinia(createPinia()); useAuthStore().isAuthenticated = true
    const router = createAppRouter(createMemoryHistory()); await router.push('/'); await router.isReady()
    const wrapper = mount(HomeView, { global: { plugins: [router] } })
    const link = wrapper.get('a'); expect(link.attributes('href')).toBe('/orchids')
    await link.trigger('click'); await flushPromises()
    expect(router.currentRoute.value.name).toBe('orchids')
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
