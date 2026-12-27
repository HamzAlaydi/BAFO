import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mountSuspended } from '@nuxt/test-utils/runtime'
import { makeAppConfig, makeTokenPayload } from '../fixtures/api'
import AssistantLauncher from '~/components/assistant/Launcher.vue'
import AssistantChat from '~/components/assistant/Chat.vue'
import { renderHelpAssistantReply } from '~/utils/assistant'

/**
 * «مساعد بافو», the in-product help assistant: the floating launcher (shown only when the server has
 * it on), the chat (transcript sent back, safe replies with same-site links, errors and retry), and
 * the reply renderer.
 */
const assistant = vi.hoisted(() => ({ sendHelpAssistantMessage: vi.fn() }))
vi.mock('~/services/assistant', () => assistant)

const t = (key: string, params: Record<string, unknown> = {}) => useNuxtApp().$i18n.t(key, params)
const apiError = (status: number | null, code: string) => new ApiError({ status, code, message: code, errors: {} })

async function flush(): Promise<void> {
  for (let i = 0; i < 8; i++) await new Promise(resolve => setTimeout(resolve, 0))
}

function enable(on = true): void {
  useAppConfigStore().config = makeAppConfig({ features: { ...makeAppConfig().features, assistant: on } })
}

function resetChatState(): void {
  useState('help-assistant:messages').value = []
  useState('help-assistant:restored').value = null
  useState('help-assistant:issue').value = null
  useState('help-assistant:mode').value = null
  useState('help-assistant:busy').value = false
}

beforeEach(() => {
  assistant.sendHelpAssistantMessage.mockReset()
  window.sessionStorage.clear()
  useAuthStore().clear()
  resetChatState()
  useAppConfigStore().config = null
})

afterEach(() => {
  useAppConfigStore().config = null
  useAuthStore().clear()
})

describe('the launcher', () => {
  it('stays hidden until the server has the assistant on', async () => {
    const off = await mountSuspended(AssistantLauncher, { route: '/ar' })
    expect(off.find('[data-testid="help-assistant"]').exists()).toBe(false)
    off.unmount()

    enable(false)
    const disabled = await mountSuspended(AssistantLauncher, { route: '/ar' })
    expect(disabled.find('[data-testid="help-assistant"]').exists()).toBe(false)
    disabled.unmount()

    enable()
    const on = await mountSuspended(AssistantLauncher, { route: '/ar' })
    expect(on.find('[data-testid="help-assistant-open"]').exists()).toBe(true)
    expect(on.find('[data-testid="help-assistant-open"]').text()).toContain(t('assistant.open'))
  })

  it('is not shown on /enterprise, which has its own assistant', async () => {
    enable()
    const wrapper = await mountSuspended(AssistantLauncher, { route: '/ar/enterprise' })
    expect(wrapper.find('[data-testid="help-assistant"]').exists()).toBe(false)
  })

  it('opens the panel with the greeting and suggested questions, and closes with Escape', async () => {
    enable()
    const wrapper = await mountSuspended(AssistantLauncher, { route: '/ar' })

    await wrapper.find('[data-testid="help-assistant-open"]').trigger('click')
    const panel = wrapper.find('[data-testid="help-assistant-panel"]')
    expect(panel.isVisible()).toBe(true)
    expect(panel.attributes('role')).toBe('dialog')
    expect(panel.text()).toContain(t('assistant.greeting_guest'))
    expect(wrapper.find('[data-testid="help-assistant-suggestions"]').text()).toContain(t('assistant.suggestion.tender_vs_auction'))

    await panel.trigger('keydown', { key: 'Escape' })
    await flush()
    expect(wrapper.find('[data-testid="help-assistant-panel"]').attributes('style')).toContain('display: none')
    expect(wrapper.find('[data-testid="help-assistant-open"]').attributes('style') ?? '').not.toContain('display: none')
  })
})

describe('the chat', () => {
  it('sends the message with the transcript and the page, and renders the reply with localized links', async () => {
    enable()
    assistant.sendHelpAssistantMessage
      .mockResolvedValueOnce({ reply: 'افتح [منافساتي](/dashboard/competitions) ثم اضغط **منافسة جديدة**.', mode: 'visitor' })
      .mockResolvedValueOnce({ reply: 'من صفحة الدعوات.', mode: 'visitor' })
    const wrapper = await mountSuspended(AssistantChat, { route: '/ar/legal/terms' })

    await wrapper.find('[data-testid="help-assistant-input"]').setValue('كيف أنشئ منافسة؟')
    await wrapper.find('form').trigger('submit')
    await flush()

    expect(assistant.sendHelpAssistantMessage).toHaveBeenCalledWith({ message: 'كيف أنشئ منافسة؟', history: [], page: '/legal/terms' })
    const reply = wrapper.find('[data-testid="help-assistant-reply"]')
    expect(reply.find('a').attributes('href')).toBe('/ar/dashboard/competitions')
    expect(reply.find('a').attributes()).toHaveProperty('data-assistant-link')
    expect(reply.find('strong').text()).toBe('منافسة جديدة')

    await wrapper.find('[data-testid="help-assistant-input"]').setValue('وكيف أدعو الموردين؟')
    await wrapper.find('[data-testid="help-assistant-input"]').trigger('keydown', { key: 'Enter' })
    await flush()

    expect(assistant.sendHelpAssistantMessage).toHaveBeenLastCalledWith({
      message: 'وكيف أدعو الموردين؟',
      history: [
        { role: 'user', content: 'كيف أنشئ منافسة؟' },
        { role: 'assistant', content: 'افتح [منافساتي](/dashboard/competitions) ثم اضغط **منافسة جديدة**.' },
      ],
      page: '/legal/terms',
    })
  })

  it('shows a link to a page that does not exist as plain text', async () => {
    enable()
    assistant.sendHelpAssistantMessage.mockResolvedValueOnce({ reply: 'راجع [صفحة غير موجودة](/dashboard/no-such-page) أو [الباقات](/dashboard/billing/plans).', mode: 'visitor' })
    const wrapper = await mountSuspended(AssistantChat, { route: '/ar' })

    await wrapper.find('[data-testid="help-assistant-input"]').setValue('سؤال')
    await wrapper.find('form').trigger('submit')
    await flush()

    const links = wrapper.findAll('[data-testid="help-assistant-reply"] a')
    expect(links.map(link => link.attributes('href'))).toEqual(['/ar/dashboard/billing/plans'])
    expect(wrapper.find('[data-testid="help-assistant-reply"]').text()).toContain('صفحة غير موجودة')
  })

  it('sends a failed message again at the end of the conversation', async () => {
    enable()
    assistant.sendHelpAssistantMessage
      .mockRejectedValueOnce(apiError(500, 'server_error'))
      .mockResolvedValueOnce({ reply: 'جواب ثانٍ.', mode: 'visitor' })
      .mockResolvedValueOnce({ reply: 'جواب أول.', mode: 'visitor' })
    const wrapper = await mountSuspended(AssistantChat, { route: '/ar' })

    await wrapper.find('[data-testid="help-assistant-input"]').setValue('سؤال أول')
    await wrapper.find('form').trigger('submit')
    await flush()
    await wrapper.find('[data-testid="help-assistant-input"]').setValue('سؤال ثانٍ')
    await wrapper.find('form').trigger('submit')
    await flush()
    await wrapper.findAll('button').find(button => button.text().includes(t('assistant.retry')))!.trigger('click')
    await flush()

    const roles = wrapper.findAll('[data-role]').map(item => `${item.attributes('data-role')}:${item.text().replace(/^.*?:\s*/, '')}`)
    expect(roles).toEqual(['user:سؤال ثانٍ', 'assistant:جواب ثانٍ.', 'user:سؤال أول', 'assistant:جواب أول.'])
  })

  it('sends a suggested question with one click', async () => {
    enable()
    assistant.sendHelpAssistantMessage.mockResolvedValueOnce({ reply: 'المناقصة تنازلية والمزايدة تصاعدية.', mode: 'visitor' })
    const wrapper = await mountSuspended(AssistantChat, { route: '/ar' })

    const suggestion = wrapper.findAll('[data-testid="help-assistant-suggestions"] button')[1]!
    await suggestion.trigger('click')
    await flush()

    expect(assistant.sendHelpAssistantMessage).toHaveBeenCalledWith(expect.objectContaining({ message: t('assistant.suggestion.tender_vs_auction') }))
    expect(wrapper.find('[data-testid="help-assistant-suggestions"]').exists()).toBe(false)
  })

  it('explains why there is no answer and keeps the message for a retry', async (context) => {
    enable()
    const cases: Array<[Error, string]> = [
      [apiError(503, 'assistant_unavailable'), 'assistant.unavailable'],
      [apiError(429, 'too_many_requests'), 'assistant.rate_limited'],
      [apiError(500, 'server_error'), 'assistant.error'],
    ]
    for (const [error, key] of cases) {
      resetChatState()
      assistant.sendHelpAssistantMessage.mockReset().mockRejectedValueOnce(error).mockResolvedValueOnce({ reply: 'تمام.', mode: 'visitor' })
      const wrapper = await mountSuspended(AssistantChat, { route: '/ar' })

      await wrapper.find('[data-testid="help-assistant-input"]').setValue('سؤال')
      await wrapper.find('form').trigger('submit')
      await flush()

      expect(wrapper.find('[data-testid="help-assistant-issue"]').text(), context.task.name).toContain(t(key))
      expect(wrapper.text()).toContain(t('assistant.failed'))

      await wrapper.findAll('button').find(button => button.text().includes(t('assistant.retry')))!.trigger('click')
      await flush()
      expect(wrapper.find('[data-testid="help-assistant-issue"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="help-assistant-reply"]').text()).toContain('تمام.')
      wrapper.unmount()
    }
  })

  it('keeps the conversation for the tab and language', async () => {
    enable()
    assistant.sendHelpAssistantMessage.mockResolvedValueOnce({ reply: 'أهلاً.', mode: 'visitor' })
    const first = await mountSuspended(AssistantChat, { route: '/ar' })
    await first.find('[data-testid="help-assistant-input"]').setValue('مرحبا')
    await first.find('form').trigger('submit')
    await flush()
    first.unmount()

    resetChatState()
    const second = await mountSuspended(AssistantChat, { route: '/ar' })
    expect(second.find('[data-testid="help-assistant-reply"]').text()).toContain('أهلاً.')
  })
})

describe('isolation between sessions on a shared browser', () => {
  it('never shows or sends one account\'s conversation to the next account signed in on the tab', async () => {
    enable()
    const auth = useAuthStore()
    auth.setSession(makeTokenPayload({}, 'token-of-account-a'))
    assistant.sendHelpAssistantMessage.mockResolvedValueOnce({ reply: 'عرضك الأخير 1,000 ريال.', mode: 'customer' })
    const launcher = await mountSuspended(AssistantLauncher, { route: '/ar' })
    await launcher.find('[data-testid="help-assistant-open"]').trigger('click')
    await launcher.find('[data-testid="help-assistant-input"]').setValue('ما عرضي الأخير؟')
    await launcher.find('form').trigger('submit')
    await flush()
    expect(launcher.find('[data-testid="help-assistant-reply"]').text()).toContain('1,000')

    auth.clear()
    await flush()
    expect(Object.keys(window.sessionStorage).filter(key => key.includes('.customer.'))).toEqual([])
    expect(launcher.find('[data-testid="help-assistant-reply"]').exists()).toBe(false)

    auth.setSession(makeTokenPayload({}, 'token-of-account-b'))
    await flush()
    expect(launcher.find('[data-testid="help-assistant-reply"]').exists()).toBe(false)

    assistant.sendHelpAssistantMessage.mockResolvedValueOnce({ reply: 'أهلاً.', mode: 'customer' })
    await launcher.find('[data-testid="help-assistant-input"]').setValue('مرحبا')
    await launcher.find('form').trigger('submit')
    await flush()
    expect(assistant.sendHelpAssistantMessage).toHaveBeenLastCalledWith(expect.objectContaining({ message: 'مرحبا', history: [] }))
  })

  it('drops a reply that arrives after the session ended', async () => {
    enable()
    const auth = useAuthStore()
    auth.setSession(makeTokenPayload({}, 'token-of-account-a'))
    let answer!: (value: unknown) => void
    assistant.sendHelpAssistantMessage.mockReturnValueOnce(new Promise((resolve) => {
      answer = resolve
    }))
    const launcher = await mountSuspended(AssistantLauncher, { route: '/ar' })
    await launcher.find('[data-testid="help-assistant-open"]').trigger('click')
    await launcher.find('[data-testid="help-assistant-input"]').setValue('ما باقتي؟')
    await launcher.find('form').trigger('submit')

    auth.clear()
    await flush()
    answer({ reply: 'باقتك برو.', mode: 'customer' })
    await flush()

    expect(launcher.find('[data-testid="help-assistant-reply"]').exists()).toBe(false)
    expect(JSON.stringify(window.sessionStorage)).not.toContain('باقتك برو')
  })

  it('greets as a customer only when the server answered as one', async () => {
    enable()
    useAuthStore().setSession(makeTokenPayload({}, 'stale-token'))
    assistant.sendHelpAssistantMessage.mockResolvedValueOnce({ reply: 'سجّل دخولك.', mode: 'visitor' })
    const wrapper = await mountSuspended(AssistantChat, { route: '/ar' })
    expect(wrapper.text()).toContain(t('assistant.greeting_customer'))

    await wrapper.find('[data-testid="help-assistant-input"]').setValue('ما باقتي؟')
    await wrapper.find('form').trigger('submit')
    await flush()

    expect(wrapper.text()).toContain(t('assistant.greeting_guest'))
  })
})

describe('renderHelpAssistantReply', () => {
  it('turns headings into bold text instead of raw Markdown', () => {
    const html = renderHelpAssistantReply('### الخطوات\n\n1. افتح الصفحة', 'ar')
    expect(html).toContain('<p><strong>الخطوات</strong></p>')
    expect(html).not.toContain('###')
  })

  it('keeps same-site links (with the language prefix) and drops anything else', () => {
    const html = renderHelpAssistantReply([
      '[الباقات](/dashboard/billing/plans)',
      '[English](/en/dashboard)',
      '[خارجي](https://evil.test/phish)',
      '[بريد](mailto:a@b.test)',
      '[نص](javascript:alert(1))',
      '<script>alert(1)</script>',
      '![صورة](https://evil.test/x.png)',
    ].join('\n\n'), 'ar')

    expect(html).toContain('href="/ar/dashboard/billing/plans"')
    expect(html).toContain('href="/en/dashboard"')
    expect(html).not.toContain('evil.test')
    expect(html).not.toContain('mailto:')
    expect(html).not.toContain('javascript:')
    expect(html).not.toContain('<script>')
    expect(html).not.toContain('<img')
  })

  it('uses the English prefix for an English page', () => {
    expect(renderHelpAssistantReply('[x](/dashboard)', 'en')).toContain('href="/en/dashboard"')
  })
})
