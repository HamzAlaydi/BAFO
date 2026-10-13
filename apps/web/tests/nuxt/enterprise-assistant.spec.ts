import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import { defineComponent, h } from 'vue'
import { makeAppConfig } from '../fixtures/api'
import type { EnterpriseAssistantFields, EnterpriseAssistantReply } from '~/types/api/billing'
import { emptyAssistantFields } from '~/utils/enterprise-assistant'
import AssistantChat from '~/components/enterprise/AssistantChat.vue'
import EnterprisePage from '~/pages/enterprise.vue'

/**
 * «مساعد بافو» on W44 `/enterprise`: the chat composable (server-side state, only the id and the text
 * leave the browser), the chat component (keyboard, live region, confirmation, sent state, handover)
 * and the page (assistant by default when available, the form one click away and as the fallback).
 */
const billing = vi.hoisted(() => ({
  sendEnterpriseAssistantMessage: vi.fn(),
  fetchEnterpriseAssistantConversation: vi.fn(),
  submitEnterpriseLead: vi.fn(),
  fetchPlans: vi.fn(),
}))
vi.mock('~/services/billing', () => billing)

const CONVERSATION = '01j9conv000000000000000001'
const LEAD = '01j9lead000000000000000001'

const t = (key: string, params: Record<string, unknown> = {}) => useNuxtApp().$i18n.t(key, params)

async function flush(): Promise<void> {
  for (let i = 0; i < 8; i++) await new Promise(resolve => setTimeout(resolve, 0))
}

async function withSetup<T>(composable: () => T): Promise<{ result: T, unmount: () => void }> {
  let result!: T
  const wrapper = await mountSuspended(defineComponent({
    setup() {
      result = composable()
      return () => h('div')
    },
  }))
  return { result, unmount: () => wrapper.unmount() }
}

function fields(overrides: Partial<EnterpriseAssistantFields> = {}): EnterpriseAssistantFields {
  return { ...emptyAssistantFields(), ...overrides }
}

function reply(overrides: Partial<EnterpriseAssistantReply> = {}): EnterpriseAssistantReply {
  return {
    conversation_id: CONVERSATION,
    reply: 'شكراً. ما اسم مسؤول التواصل؟',
    fields: fields({ company_name: 'الشركة الوطنية' }),
    stage: 'collecting',
    lead_id: null,
    turns_left: 29,
    fallback: false,
    ...overrides,
  }
}

const apiError = (status: number | null, code: string) => new ApiError({ status, code, message: code, errors: {} })

beforeEach(() => {
  for (const fn of Object.values(billing)) fn.mockReset()
  window.sessionStorage.clear()
  useAppConfigStore().config = null
})

afterEach(() => {
  useAppConfigStore().config = null
})

describe('useEnterpriseAssistant', () => {
  it('sends only the conversation id and the text, and renders the server state', async () => {
    billing.sendEnterpriseAssistantMessage
      .mockResolvedValueOnce(reply())
      .mockResolvedValueOnce(reply({ reply: 'ما البريد؟', fields: fields({ company_name: 'الشركة الوطنية', contact_name: 'خالد' }), turns_left: 28 }))
    const { result: chat, unmount } = await withSetup(() => useEnterpriseAssistant())

    expect(await chat.send('  الشركة الوطنية  ')).toBe(true)
    expect(await chat.send('خالد')).toBe(true)
    expect(await chat.send('   ')).toBe(false)

    expect(billing.sendEnterpriseAssistantMessage.mock.calls).toEqual([
      [{ message: 'الشركة الوطنية' }],
      [{ conversation_id: CONVERSATION, message: 'خالد' }],
    ])
    expect(chat.messages.value.map(entry => [entry.role, entry.text])).toEqual([
      ['user', 'الشركة الوطنية'],
      ['assistant', 'شكراً. ما اسم مسؤول التواصل؟'],
      ['user', 'خالد'],
      ['assistant', 'ما البريد؟'],
    ])
    expect(chat.fields.value.contact_name).toBe('خالد')
    expect(chat.turnsLeft.value).toBe(28)
    expect(window.sessionStorage.getItem('bafo_enterprise_assistant_ar')).toBe(CONVERSATION)
    unmount()
  })

  it('resumes the conversation of the tab and drops a stale one', async () => {
    window.sessionStorage.setItem('bafo_enterprise_assistant_ar', CONVERSATION)
    billing.fetchEnterpriseAssistantConversation.mockResolvedValueOnce({
      id: CONVERSATION,
      locale: 'ar',
      stage: 'confirming',
      fields: fields({ company_name: 'الشركة الوطنية' }),
      lead_id: null,
      turns_left: 18,
      messages: [{ role: 'user', text: 'الشركة الوطنية', at: null }, { role: 'assistant', text: 'هذا ملخص طلبكم', at: null }],
    })
    const { result: chat, unmount } = await withSetup(() => useEnterpriseAssistant())

    expect(await chat.resume()).toBe(true)
    expect(billing.fetchEnterpriseAssistantConversation).toHaveBeenCalledWith(CONVERSATION)
    expect(chat.stage.value).toBe('confirming')
    expect(chat.messages.value).toHaveLength(2)

    billing.fetchEnterpriseAssistantConversation.mockRejectedValueOnce(apiError(404, 'not_found'))
    expect(await chat.resume()).toBe(false)
    expect(window.sessionStorage.getItem('bafo_enterprise_assistant_ar')).toBeNull()
    unmount()
  })

  it('confirms only from the summary and closes the chat once the lead exists', async () => {
    billing.sendEnterpriseAssistantMessage
      .mockResolvedValueOnce(reply({ stage: 'confirming', reply: 'هذا ملخص طلبكم' }))
      .mockResolvedValueOnce(reply({ stage: 'confirmed', reply: 'تم إرسال طلبكم', lead_id: LEAD }))
    const { result: chat, unmount } = await withSetup(() => useEnterpriseAssistant())

    expect(await chat.confirm('أؤكد')).toBe(false)
    await chat.send('الشركة الوطنية، خالد، k@x.sa')
    expect(await chat.confirm('أؤكد إرسال الطلب')).toBe(true)

    expect(chat.sent.value).toBe(true)
    expect(chat.leadId.value).toBe(LEAD)
    expect(await chat.send('one more')).toBe(false)
    expect(window.sessionStorage.getItem('bafo_enterprise_assistant_ar')).toBeNull()
    unmount()
  })

  it('hands over to the form when the assistant is unavailable or the conversation is full', async (ctx) => {
    for (const [code, issue] of [['assistant_unavailable', 'unavailable'], ['assistant_turn_limit_reached', 'limit_reached']] as const) {
      billing.sendEnterpriseAssistantMessage.mockRejectedValueOnce(apiError(code === 'assistant_unavailable' ? 503 : 409, code))
      const { result: chat, unmount } = await withSetup(() => useEnterpriseAssistant())

      expect(await chat.send('الشركة الوطنية'), ctx.task.name).toBe(false)
      expect(chat.issue.value).toBe(issue)
      expect(chat.closed.value).toBe(true)
      unmount()
    }
  })

  it('keeps a rate-limited message for a retry', async () => {
    billing.sendEnterpriseAssistantMessage
      .mockRejectedValueOnce(apiError(429, 'too_many_requests'))
      .mockResolvedValueOnce(reply())
    const { result: chat, unmount } = await withSetup(() => useEnterpriseAssistant())

    expect(await chat.send('الشركة الوطنية')).toBe(false)
    expect(chat.issue.value).toBe('rate_limited')
    const failed = chat.messages.value[0]!
    expect(failed.failed).toBe(true)

    expect(await chat.retry(failed.id)).toBe(true)
    expect(chat.messages.value.map(entry => entry.role)).toEqual(['user', 'assistant'])
    expect(chat.messages.value[0]?.failed).toBe(false)
    expect(chat.issue.value).toBeNull()
    unmount()
  })

  it('starts a new conversation when the stored one has expired', async () => {
    billing.sendEnterpriseAssistantMessage
      .mockResolvedValueOnce(reply())
      .mockRejectedValueOnce(apiError(404, 'not_found'))
      .mockResolvedValueOnce(reply({ conversation_id: '01j9conv000000000000000002' }))
    const { result: chat, unmount } = await withSetup(() => useEnterpriseAssistant())

    await chat.send('الشركة الوطنية')
    expect(await chat.send('خالد')).toBe(true)

    expect(billing.sendEnterpriseAssistantMessage.mock.calls[2]).toEqual([{ message: 'خالد' }])
    expect(chat.issue.value).toBe('expired')
    expect(chat.conversationId.value).toBe('01j9conv000000000000000002')
    expect(chat.messages.value.map(entry => entry.text)).toEqual(['خالد', 'شكراً. ما اسم مسؤول التواصل؟'])
    unmount()
  })
})

describe('the chat', () => {
  it('greets, sends with Enter, keeps Shift+Enter for new lines, and announces the reply', async () => {
    let resolve!: (value: EnterpriseAssistantReply) => void
    billing.sendEnterpriseAssistantMessage.mockReturnValueOnce(new Promise(done => (resolve = done)))
    const wrapper = await mountSuspended(AssistantChat)
    await flush()

    expect(wrapper.get('[data-testid="assistant-log"]').text()).toContain(t('enterprise.assistant.greeting'))
    expect(wrapper.get('[data-testid="assistant-log"]').attributes('role')).toBe('log')
    expect(wrapper.get('[data-testid="assistant-summary"]').text()).toContain(t('enterprise.assistant.summary_empty'))

    const input = wrapper.get('[data-testid="assistant-input"]')
    await input.setValue('الشركة')
    await input.trigger('keydown', { key: 'Enter', shiftKey: true })
    expect(billing.sendEnterpriseAssistantMessage).not.toHaveBeenCalled()

    await input.setValue('الشركة الوطنية')
    await input.trigger('keydown', { key: 'Enter' })
    await flush()
    expect(billing.sendEnterpriseAssistantMessage).toHaveBeenCalledWith({ message: 'الشركة الوطنية' })
    expect(wrapper.find('[data-testid="assistant-typing"]').exists()).toBe(true)
    expect((input.element as HTMLTextAreaElement).value).toBe('')

    resolve(reply({ fields: fields({ company_name: 'الشركة الوطنية', procurement_value_minor: 500_000_000, procurement_value_period: 'annual' }) }))
    await flush()

    expect(wrapper.find('[data-testid="assistant-typing"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="assistant-announcer"]').text()).toBe('شكراً. ما اسم مسؤول التواصل؟')
    const summary = wrapper.get('[data-testid="assistant-summary"]')
    expect(summary.get('[data-field="company_name"]').text()).toContain('الشركة الوطنية')
    expect(summary.get('[data-field="procurement_value_minor"]').text()).toContain('5,000,000.00')
    expect(summary.get('[data-field="procurement_value_minor"]').text()).toContain(t('enterprise.form.period.annual'))
    wrapper.unmount()
  })

  it('offers the confirmation on the summary and shows the reference once sent', async () => {
    billing.sendEnterpriseAssistantMessage
      .mockResolvedValueOnce(reply({ stage: 'confirming', reply: 'هذا ملخص طلبكم' }))
      .mockResolvedValueOnce(reply({ stage: 'confirmed', reply: 'تم إرسال طلبكم', lead_id: LEAD }))
    const wrapper = await mountSuspended(AssistantChat, { attachTo: document.body })
    await flush()

    await wrapper.get('[data-testid="assistant-input"]').setValue('كل التفاصيل')
    await wrapper.get('[data-testid="assistant-composer"]').trigger('submit')
    await flush()

    await wrapper.get('[data-testid="assistant-confirm-button"]').trigger('click')
    await flush()

    expect(billing.sendEnterpriseAssistantMessage).toHaveBeenLastCalledWith({ conversation_id: CONVERSATION, message: t('enterprise.assistant.confirm_message') })
    const sent = wrapper.get('[data-testid="assistant-sent"]')
    expect(sent.text()).toContain(t('enterprise.assistant.sent_title'))
    expect(wrapper.get('[data-testid="assistant-reference"]').text()).toBe(LEAD.toUpperCase())
    expect(document.activeElement).toBe(sent.element)
    expect(wrapper.find('[data-testid="assistant-composer"]').exists()).toBe(false)
    expect(wrapper.emitted('sent')).toEqual([[LEAD]])
    wrapper.unmount()
  })

  it('hands over with the gathered fields when the assistant goes down', async () => {
    billing.sendEnterpriseAssistantMessage
      .mockResolvedValueOnce(reply())
      .mockRejectedValueOnce(apiError(503, 'assistant_unavailable'))
    const wrapper = await mountSuspended(AssistantChat)
    await flush()

    for (const text of ['الشركة الوطنية', 'خالد']) {
      await wrapper.get('[data-testid="assistant-input"]').setValue(text)
      await wrapper.get('[data-testid="assistant-composer"]').trigger('submit')
      await flush()
    }

    expect(wrapper.emitted('handover')).toEqual([['unavailable', fields({ company_name: 'الشركة الوطنية' })]])
    expect(wrapper.get('[data-testid="assistant-input"]').attributes('disabled')).toBeDefined()
    wrapper.unmount()
  })
})

describe('W44 with the assistant', () => {
  it('opens on the assistant when the server has one, and the form keeps what the chat gathered', async () => {
    useAppConfigStore().config = makeAppConfig({ features: { ...makeAppConfig().features, enterprise_assistant: true } })
    billing.sendEnterpriseAssistantMessage.mockResolvedValueOnce(reply({
      fields: fields({ company_name: 'الشركة الوطنية', email: 'k@national.example', erp_system: 'odoo' }),
    }))
    billing.submitEnterpriseLead.mockResolvedValue({ id: LEAD })
    const wrapper = await mountSuspended(EnterprisePage, { attachTo: document.body })
    await flush()

    expect(wrapper.find('[data-testid="enterprise-mode"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="assistant-chat"]').isVisible()).toBe(true)
    expect(wrapper.get('[data-testid="enterprise-form"]').isVisible()).toBe(false)

    await wrapper.get('[data-testid="assistant-input"]').setValue('الشركة الوطنية')
    await wrapper.get('[data-testid="assistant-composer"]').trigger('submit')
    await flush()
    await wrapper.get('[data-testid="assistant-prefer-form"]').trigger('click')
    await flush()

    const form = wrapper.get('[data-testid="enterprise-form"]')
    expect(form.isVisible()).toBe(true)
    expect(wrapper.get('[data-testid="enterprise-form-notice"]').text()).toBe(t('enterprise.form.prefilled'))
    expect((form.get('input[type="email"]').element as HTMLInputElement).value).toBe('k@national.example')
    expect((form.get('input[autocomplete="organization"]').element as HTMLInputElement).value).toBe('الشركة الوطنية')

    await form.trigger('submit')
    await flush()
    expect(billing.submitEnterpriseLead).toHaveBeenCalledWith(expect.objectContaining({
      company_name: 'الشركة الوطنية',
      email: 'k@national.example',
      erp_system: 'odoo',
    }))
    wrapper.unmount()
  })

  it('falls back to the prefilled form when the assistant is unavailable', async () => {
    useAppConfigStore().config = makeAppConfig({ features: { ...makeAppConfig().features, enterprise_assistant: true } })
    billing.sendEnterpriseAssistantMessage.mockRejectedValueOnce(apiError(503, 'assistant_unavailable'))
    const wrapper = await mountSuspended(EnterprisePage, { attachTo: document.body })
    await flush()

    await wrapper.get('[data-testid="assistant-input"]').setValue('الشركة الوطنية')
    await wrapper.get('[data-testid="assistant-composer"]').trigger('submit')
    await flush()

    expect(wrapper.find('[data-testid="assistant-chat"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="enterprise-mode"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="enterprise-form"]').isVisible()).toBe(true)
    expect(wrapper.get('[data-testid="enterprise-form-notice"]').text()).toBe(t('enterprise.assistant.unavailable'))
    wrapper.unmount()
  })

  it('shows the form only when the server has no assistant', async () => {
    useAppConfigStore().config = makeAppConfig({ features: { ...makeAppConfig().features, enterprise_assistant: false } })
    const wrapper = await mountSuspended(EnterprisePage, { attachTo: document.body })
    await flush()

    expect(wrapper.find('[data-testid="assistant-chat"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="enterprise-mode"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="enterprise-form"]').isVisible()).toBe(true)
    expect(billing.fetchEnterpriseAssistantConversation).not.toHaveBeenCalled()
    wrapper.unmount()
  })
})
