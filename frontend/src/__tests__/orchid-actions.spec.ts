// @vitest-environment jsdom
import { flushPromises, mount } from '@vue/test-utils'
import { describe, expect, it, vi } from 'vitest'
import { orchidAdapterKey } from '@/api/orchid'
import OrchidView from '@/views/OrchidView.vue'
import type { OrchidItem, Proposal } from '@/types/orchid'

const makeItem = (): OrchidItem => {
  const base: Proposal = { action: '実施する', status: '', due_on: null, reasons: [], unconfirmed: [], uncertainty: null, urgency: null, evidence: {} }
  return { plant: { id: 9, name: '胡蝶蘭', category: 'phalaenopsis' }, zone: { id: 1, name: '室内', environment: 'indoor' }, urgency: null, proposals: {
    watering: { ...base, action: '今日水やり', next_check_on: null },
    fertilizing: { ...base, status: '次の水やり時に施肥' },
    repotting: { ...base, status: '適期' },
    movement: { ...base, status: '室内へ移動', destination_candidates: [{ id: 2, name: '温室' }], calculated_at: null },
  } }
}
const adapter = (overrides: Record<string, unknown> = {}) => ({
  getCareProposals: vi.fn().mockResolvedValue({ as_of: 'now', items: [makeItem()] }),
  recordFertilization: vi.fn().mockResolvedValue({}), recordRepotting: vi.fn().mockResolvedValue({}),
  recordMovement: vi.fn().mockResolvedValue({}), recordWatering: vi.fn().mockResolvedValue({}),
  recordMoistureCheck: vi.fn().mockResolvedValue({}), ...overrides,
})
const mountView = (api: ReturnType<typeof adapter>) => mount(OrchidView, { global: { provide: { [orchidAdapterKey as symbol]: api } } })

describe('orchid action UI', () => {
  it('shows per-plant actions only for implementation candidates and never shows high urgency', async () => {
    const data = makeItem(); data.proposals.fertilizing.status = '確認'; data.proposals.repotting.status = '経過観察'; data.urgency = 'high'
    const api = adapter({ getCareProposals: vi.fn().mockResolvedValue({ as_of: 'now', items: [data] }) })
    const wrapper = mountView(api); await flushPromises()
    expect(wrapper.findAll('button').map(b => b.text())).toContain('まだ湿っていた')
    expect(wrapper.findAll('button').map(b => b.text())).not.toContain('一括')
    expect(wrapper.text()).not.toContain('緊急度 高')
    expect(wrapper.findAll('section')[1]!.text()).not.toContain('後で確認')
    expect(wrapper.findAll('button').filter(b => b.text() === '実施を記録')).toHaveLength(1)
  })

  it('sends moisture check in one tap and refetches the list', async () => {
    const record = vi.fn().mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce({})
    const api = adapter({ recordMoistureCheck: record }); const wrapper = mountView(api); await flushPromises()
    const button = wrapper.get('button[aria-label="胡蝶蘭:まだ湿っていた"]')
    await button.trigger('click'); await flushPromises(); await button.trigger('click'); await flushPromises()
    expect(record).toHaveBeenCalledWith(9, { client_uuid: expect.any(String) })
    expect(record.mock.calls[0]).toEqual(record.mock.calls[1])
    expect(api.getCareProposals).toHaveBeenCalledTimes(2)
  })

  it('uses getRandomValues to make a UUID when randomUUID is unavailable', async () => {
    const getRandomValues = vi.fn((bytes: Uint8Array) => { bytes.fill(1); return bytes })
    vi.stubGlobal('crypto', { getRandomValues })
    try {
      const api = adapter(); const wrapper = mountView(api); await flushPromises()
      await wrapper.get('button[aria-label="胡蝶蘭:まだ湿っていた"]').trigger('click'); await flushPromises()
      const payload = (api.recordMoistureCheck as ReturnType<typeof vi.fn>).mock.calls[0]?.[1]
      expect(getRandomValues).toHaveBeenCalledTimes(1)
      expect(payload.client_uuid).toMatch(/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-8[0-9a-f]{3}-[0-9a-f]{12}$/)
    } finally { vi.unstubAllGlobals() }
  })

  it('sends the selected work fields and retains the same UUID on retry', async () => {
    const record = vi.fn().mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce({})
    const api = adapter({ recordFertilization: record }); const wrapper = mountView(api); await flushPromises()
    await wrapper.get('button[aria-label="胡蝶蘭:施肥を記録"]').trigger('click')
    await wrapper.get('select[aria-label="施肥製品"]').setValue('hyponex_orchid')
    await wrapper.get('input[aria-label="量"]').setValue('1ml')
    await wrapper.get('form').trigger('submit'); await flushPromises()
    expect(record).toHaveBeenCalledTimes(1)
    await wrapper.get('button[aria-label="送信を再試行"]').trigger('click'); await flushPromises()
    expect(record).toHaveBeenCalledTimes(2)
    expect(record.mock.calls[0]).toEqual(record.mock.calls[1])
    expect(record.mock.calls[0]?.[1]).toMatchObject({ product_key: 'hyponex_orchid', quantity: '1ml', worked_at: expect.stringMatching(/\+09:00$/), client_uuid: expect.any(String) })
  })

  it('records repotting with editable JST time and optional memo', async () => {
    const api = adapter(); const wrapper = mountView(api); await flushPromises()
    await wrapper.get('button[aria-label="胡蝶蘭:植え替えを記録"]').trigger('click')
    const time = wrapper.get('input[aria-label="実施日時"]')
    expect(time.element.value).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/)
    await time.setValue('2026-12-06T20:30')
    await wrapper.get('form').trigger('submit'); await flushPromises()
    expect(api.recordRepotting).toHaveBeenCalledWith(9, expect.objectContaining({ worked_at: '2026-12-06T20:30:00+09:00' }))
    expect(api.getCareProposals).toHaveBeenCalledTimes(2)
  })

  it('requires product, quantity and other product name while enforcing the date range', async () => {
    const wrapper = mountView(adapter()); await flushPromises()
    await wrapper.get('button[aria-label="胡蝶蘭:施肥を記録"]').trigger('click')
    await wrapper.get('select[aria-label="施肥製品"]').setValue('other')
    expect(wrapper.get('select[aria-label="施肥製品"]').attributes('required')).toBeDefined()
    expect(wrapper.get('input[aria-label="製品名"]').attributes('required')).toBeDefined()
    expect(wrapper.get('input[aria-label="量"]').attributes('required')).toBeDefined()
    const date = wrapper.get('input[aria-label="実施日時"]')
    expect(date.attributes('required')).toBeDefined()
    expect(date.attributes('min')).toBeDefined(); expect(date.attributes('max')).toBeDefined()
  })

  it('sends movement only to a listed destination and formats JST time', async () => {
    const api = adapter(); const wrapper = mountView(api); await flushPromises()
    await wrapper.get('button[aria-label="胡蝶蘭:移動を記録"]').trigger('click')
    const destination = wrapper.get('select[aria-label="移動先"]')
    expect(destination.findAll('option').map(option => option.text())).toEqual(['選択してください', '温室'])
    await destination.setValue('2')
    await wrapper.get('input[aria-label="実施日時"]').setValue('2026-12-06T20:30')
    await wrapper.get('form').trigger('submit'); await flushPromises()
    expect(api.recordMovement).toHaveBeenCalledWith(9, { zone_id: 2, moved_at: '2026-12-06 20:30:00' })
  })

  it('shows a separate GET retry after a saved POST and preserves temporary defer state across GET', async () => {
    const get = vi.fn().mockResolvedValueOnce({ as_of: 'now', items: [makeItem()] }).mockRejectedValueOnce(new Error()).mockResolvedValueOnce({ as_of: 'now', items: [makeItem()] })
    const api = adapter({ getCareProposals: get }); const wrapper = mountView(api); await flushPromises()
    await wrapper.get('button[aria-label="胡蝶蘭:施肥を後で確認"]').trigger('click')
    expect(wrapper.text()).toContain('後で確認中')
    await wrapper.get('button[aria-label="胡蝶蘭:まだ湿っていた"]').trigger('click'); await flushPromises()
    expect(wrapper.text()).toContain('記録は保存されました')
    expect(wrapper.findAll('button').map(b => b.text())).toContain('一覧を再取得')
    expect(api.recordMoistureCheck).toHaveBeenCalledTimes(1)
    await wrapper.get('button').trigger('click'); await flushPromises()
    expect(wrapper.text()).toContain('後で確認中')
    expect(api.recordMoistureCheck).toHaveBeenCalledTimes(1)
    await wrapper.get('button[aria-label="胡蝶蘭:施肥を元に戻す"]').trigger('click')
    expect(wrapper.text()).not.toContain('後で確認中')
  })

  it('does not persist defer state to browser storage and discards it when leaving the screen', async () => {
    const makeStorage = () => ({ length: 0, clear: vi.fn(), getItem: vi.fn(), key: vi.fn(), removeItem: vi.fn(), setItem: vi.fn() })
    const local = makeStorage(); const session = makeStorage()
    const cookieSet = vi.fn(); const indexedOpen = vi.fn()
    const cookieDescriptor = Object.getOwnPropertyDescriptor(document, 'cookie')
    const directControl = makeStorage()
    directControl.setItem('control', 'detected')
    expect(directControl.setItem).toHaveBeenCalledTimes(1)
    vi.stubGlobal('localStorage', local); vi.stubGlobal('sessionStorage', session)
    vi.stubGlobal('indexedDB', { open: indexedOpen })
    Object.defineProperty(document, 'cookie', { configurable: true, get: () => '', set: cookieSet })
    try {
      const api = adapter(); const wrapper = mountView(api); await flushPromises()
      await wrapper.get('button[aria-label="胡蝶蘭:施肥を見送り"]').trigger('click')
      expect(wrapper.text()).toContain('見送り中')
      expect(local.setItem).not.toHaveBeenCalled(); expect(session.setItem).not.toHaveBeenCalled()
      expect(cookieSet).not.toHaveBeenCalled(); expect(indexedOpen).not.toHaveBeenCalled()
      wrapper.unmount()
      const reopened = mountView(adapter()); await flushPromises()
      expect(reopened.text()).not.toContain('見送り中')
    } finally {
      vi.unstubAllGlobals()
      if (cookieDescriptor) Object.defineProperty(document, 'cookie', cookieDescriptor)
      else delete (document as Partial<Document>).cookie
    }
  })


  it('shows watering actions from the real proposal shape without status', async () => {
    const data = makeItem(); delete (data.proposals.watering as Partial<Proposal>).status
    const wrapper = mountView(adapter({ getCareProposals: vi.fn().mockResolvedValue({ as_of: 'now', items: [data] }) })); await flushPromises()
    const buttons = wrapper.findAll('button').map(button => button.text())
    expect(buttons).toContain('水やりを記録'); expect(buttons).toContain('後で確認'); expect(buttons).toContain('見送り')
  })

  it('uses a fixed JST initial datetime and a shared inclusive range on all four work forms', async () => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-06T15:30:00.000Z'))
    try {
      const wrapper = mountView(adapter()); await flushPromises()
      const actions = ['水やり', '施肥', '植え替え', '移動']
      for (const action of actions) {
        await wrapper.get(`button[aria-label="胡蝶蘭:${action}を記録"]`).trigger('click')
        const time = wrapper.get('input[aria-label="実施日時"]')
        expect(time.attributes('type')).toBe('datetime-local')
        expect(time.element.value).toBe('2026-12-07T00:30')
        expect(time.attributes('min')).toBe('2026-11-07T00:30')
        expect(time.attributes('max')).toBe('2026-12-07T00:35')
        await wrapper.get('[role="dialog"] button[type="button"]').trigger('click')
      }
    } finally { vi.useRealTimers() }
  })

  it('does not submit a datetime before the lower boundary', async () => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-06T15:30:00.000Z'))
    try {
      const api = adapter(); const wrapper = mountView(api); await flushPromises()
      await wrapper.get('button[aria-label="胡蝶蘭:水やりを記録"]').trigger('click')
      await wrapper.get('input[aria-label="実施日時"]').setValue('2026-11-07T00:29')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(api.recordWatering).not.toHaveBeenCalled()
      expect(wrapper.get('[role="dialog"]').exists()).toBe(true)
      await wrapper.get('input[aria-label="実施日時"]').setValue('2026-11-07T00:30')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(api.recordWatering).toHaveBeenCalledWith(9, expect.objectContaining({ worked_at: '2026-11-07T00:30:00+09:00' }))
    } finally { vi.useRealTimers() }
  })

  it('rejects a datetime after the upper boundary and accepts the boundary', async () => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-06T15:30:00.000Z'))
    try {
      const api = adapter(); const wrapper = mountView(api); await flushPromises()
      await wrapper.get('button[aria-label="胡蝶蘭:移動を記録"]').trigger('click')
      await wrapper.get('select[aria-label="移動先"]').setValue('2')
      const time = wrapper.get('input[aria-label="実施日時"]')
      await time.setValue('2026-12-07T00:36')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(api.recordMovement).not.toHaveBeenCalled()
      expect(wrapper.get('[role="dialog"]').exists()).toBe(true)
      await time.setValue('2026-12-07T00:35')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(api.recordMovement).toHaveBeenCalledWith(9, { zone_id: 2, moved_at: '2026-12-07 00:35:00' })
    } finally { vi.useRealTimers() }
  })

  it('sends the allowed boundaries for fertilizing and repotting as JST instants', async () => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-06T15:30:00.000Z'))
    try {
      const api = adapter(); const wrapper = mountView(api); await flushPromises()
      await wrapper.get('button[aria-label="胡蝶蘭:施肥を記録"]').trigger('click')
      await wrapper.get('select[aria-label="施肥製品"]').setValue('hyponex_orchid')
      await wrapper.get('input[aria-label="量"]').setValue('1ml')
      await wrapper.get('input[aria-label="実施日時"]').setValue('2026-11-07T00:30')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(api.recordFertilization).toHaveBeenCalledWith(9, expect.objectContaining({ worked_at: '2026-11-07T00:30:00+09:00' }))
      await wrapper.get('button[aria-label="胡蝶蘭:植え替えを記録"]').trigger('click')
      await wrapper.get('input[aria-label="実施日時"]').setValue('2026-12-07T00:35')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(api.recordRepotting).toHaveBeenCalledWith(9, expect.objectContaining({ worked_at: '2026-12-07T00:35:00+09:00' }))
    } finally { vi.useRealTimers() }
  })

  it('shows the worked_at 422 message and lets the user correct it without changing UUID or refreshing', async () => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-06T15:30:00.000Z'))
    try {
      const error = Object.assign(new Error('validation failed'), { response: { status: 422, data: { errors: { worked_at: ['サーバー日時エラー'] } } } })
      const record = vi.fn().mockRejectedValueOnce(error).mockResolvedValueOnce({})
      const api = adapter({ recordWatering: record }); const wrapper = mountView(api); await flushPromises()
      await wrapper.get('button[aria-label="胡蝶蘭:水やりを記録"]').trigger('click')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(wrapper.get('[role="alert"]').text()).toContain('サーバー日時エラー')
      expect(wrapper.get('[role="dialog"]').exists()).toBe(true)
      expect(wrapper.get('input[aria-label="実施日時"]').attributes('disabled')).toBeUndefined()
      expect(api.getCareProposals).toHaveBeenCalledTimes(1)
      const rejectedUuid = record.mock.calls[0]?.[1].client_uuid
      await wrapper.get('input[aria-label="実施日時"]').setValue('2026-12-07T00:31')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(record).toHaveBeenCalledTimes(2)
      expect(record.mock.calls[1]?.[1].client_uuid).toBe(rejectedUuid)
      expect(api.getCareProposals).toHaveBeenCalledTimes(2)
    } finally { vi.useRealTimers() }
  })

  it('shows the moved_at 422 message without refreshing or closing the form', async () => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-06T15:30:00.000Z'))
    try {
      const error = Object.assign(new Error('validation failed'), { response: { status: 422, data: { errors: { moved_at: ['サーバー移動日時エラー'] } } } })
      const api = adapter({ recordMovement: vi.fn().mockRejectedValue(error) }); const wrapper = mountView(api); await flushPromises()
      await wrapper.get('button[aria-label="胡蝶蘭:移動を記録"]').trigger('click')
      await wrapper.get('select[aria-label="移動先"]').setValue('2')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(wrapper.get('[role="alert"]').text()).toContain('サーバー移動日時エラー')
      expect(wrapper.get('[role="dialog"]').exists()).toBe(true)
      expect(api.getCareProposals).toHaveBeenCalledTimes(1)
      expect(api.recordMovement).toHaveBeenCalledTimes(1)
    } finally { vi.useRealTimers() }
  })

  it('rounds minute-precision bounds inward and refreshes them before submission', async () => {
    vi.useFakeTimers(); vi.setSystemTime(new Date('2026-12-06T15:30:37.000Z'))
    try {
      const api = adapter(); const wrapper = mountView(api); await flushPromises()
      await wrapper.get('button[aria-label="胡蝶蘭:水やりを記録"]').trigger('click')
      const time = wrapper.get('input[aria-label="実施日時"]')
      expect(time.attributes('min')).toBe('2026-11-07T00:31')
      expect(time.attributes('max')).toBe('2026-12-07T00:35')
      await time.setValue('2026-11-07T00:31')
      vi.setSystemTime(new Date('2026-12-06T15:31:07.000Z'))
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(time.attributes('min')).toBe('2026-11-07T00:32')
      expect(api.recordWatering).not.toHaveBeenCalled()
      await time.setValue('2026-11-07T00:32')
      await wrapper.get('form').trigger('submit'); await flushPromises()
      expect(api.recordWatering).toHaveBeenCalledWith(9, expect.objectContaining({ worked_at: '2026-11-07T00:32:00+09:00' }))
    } finally { vi.useRealTimers() }
  })

  it('sends fertilization with exactly the adjudicated fields and no memo', async () => {
    const api = adapter(); const wrapper = mountView(api); await flushPromises()
    await wrapper.get('button[aria-label="胡蝶蘭:施肥を記録"]').trigger('click')
    expect(wrapper.find('input[aria-label="メモ"]').exists()).toBe(false)
    await wrapper.get('select[aria-label="施肥製品"]').setValue('hyponex_orchid')
    await wrapper.get('input[aria-label="量"]').setValue('1ml')
    await wrapper.get('input[aria-label="実施日時"]').setValue('2026-12-06T20:30')
    await wrapper.get('form').trigger('submit'); await flushPromises()
    expect(api.recordFertilization).toHaveBeenCalledWith(9, {
      worked_at: '2026-12-06T20:30:00+09:00', product_key: 'hyponex_orchid', quantity: '1ml', client_uuid: expect.any(String),
    })
  })

  it('keeps moisture 409 distinct when the follow-up GET also fails', async () => {
    const conflict = Object.assign(new Error('conflict'), { response: { status: 409 } })
    const get = vi.fn().mockResolvedValueOnce({ as_of: 'now', items: [makeItem()] }).mockRejectedValueOnce(new Error('offline'))
    const api = adapter({ getCareProposals: get, recordMoistureCheck: vi.fn().mockRejectedValue(conflict) })
    const wrapper = mountView(api); await flushPromises()
    await wrapper.get('button[aria-label="胡蝶蘭:まだ湿っていた"]').trigger('click'); await flushPromises()
    expect(api.recordMoistureCheck).toHaveBeenCalledWith(9, { client_uuid: expect.any(String) })
    expect(wrapper.text()).toContain('一覧を再取得'); expect(wrapper.text()).not.toContain('記録は保存されました')
  })

  it('keeps 409 distinct from success and refreshes existing results', async () => {
    const conflict = Object.assign(new Error('conflict'), { response: { status: 409 } })
    const api = adapter({ recordWatering: vi.fn().mockRejectedValue(conflict) }); const wrapper = mountView(api); await flushPromises()
    await wrapper.get('button[aria-label="胡蝶蘭:水やりを記録"]').trigger('click')
    await wrapper.get('input[aria-label="実施日時"]').setValue('2026-12-06T20:30')
    await wrapper.get('form').trigger('submit'); await flushPromises()
    expect(api.recordWatering).toHaveBeenCalledWith(9, expect.objectContaining({ worked_at: '2026-12-06T20:30:00+09:00', client_uuid: expect.any(String) }))
    expect(wrapper.text()).toContain('既存の記録を確認')
    expect(api.getCareProposals).toHaveBeenCalledTimes(2)
    expect(wrapper.text()).not.toContain('記録しました')
  })
})
