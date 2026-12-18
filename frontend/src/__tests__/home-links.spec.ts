// @vitest-environment jsdom
import { flushPromises, mount, RouterLinkStub, type VueWrapper } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { orchidAdapterKey } from '@/api/orchid'
import OrchidView from '@/views/OrchidView.vue'
import PushSettingsView from '@/views/PushSettingsView.vue'

function expectLink(wrapper: VueWrapper, label: string, to: string) {
  const link = wrapper.findAllComponents(RouterLinkStub).find(link => link.text() === label)
  expect(link?.props('to')).toBe(to)
  expect(link?.isVisible()).toBe(true)
}

describe('ホームへ戻る', () => {
  it.each(['読み込み中', '取得に失敗', '洋蘭はありません'])('洋蘭で「%s」の表示中も戻れる', async message => {
    const getCareProposals = vi.fn()
    if (message === '取得に失敗') getCareProposals.mockRejectedValue(new Error())
    else getCareProposals.mockResolvedValue({ as_of: 'now', items: [] })

    const wrapper = mount(OrchidView, {
      global: {
        provide: { [orchidAdapterKey as symbol]: { getCareProposals } },
        stubs: { RouterLink: RouterLinkStub, PushResetBanner: true },
      },
    })
    if (message !== '読み込み中') await flushPromises()
    expect(wrapper.text()).toContain(message)
    expectLink(wrapper, 'ホームへ戻る', '/')
  })

  it('通知設定から洋蘭にもホームにも戻れる', () => {
    const wrapper = mount(PushSettingsView, {
      global: { stubs: { RouterLink: RouterLinkStub, PushSettingsPanel: true } },
    })
    expectLink(wrapper, '洋蘭へ戻る', '/orchids')
    expectLink(wrapper, 'ホームへ戻る', '/')
  })
})
