import { fetchEnterpriseAssistantConversation, sendEnterpriseAssistantMessage } from '~/services/billing'
import type { EnterpriseAssistantFields, EnterpriseAssistantReply, EnterpriseAssistantStage } from '~/types/api/billing'
import { assistantStorageKey, emptyAssistantFields, normalizeAssistantFields } from '~/utils/enterprise-assistant'

export interface AssistantChatMessage {
  id: number
  role: 'user' | 'assistant'
  text: string
  /** A visitor message the server did not take (network, rate limit): offered for retry. */
  failed?: boolean
}

/**
 * Why the chat cannot go on as usual. `unavailable` and `limit_reached` hand over to the form
 * (prefilled); `rate_limited` and `error` keep the message for a retry; `expired` means a stale
 * conversation was replaced by a new one.
 */
export type AssistantIssue = 'unavailable' | 'limit_reached' | 'rate_limited' | 'expired' | 'error'

/**
 * «مساعد بافو» on /enterprise. The server keeps the transcript, the fields and the stage: the page
 * sends only the conversation id and the visitor's text (`POST /enterprise-assistant/messages`) and
 * renders what comes back. The conversation id is kept per tab and language (sessionStorage), so a
 * reload resumes it (`GET …/conversations/{id}`); storage failures are ignored.
 *
 *   const chat = useEnterpriseAssistant()
 *   await chat.send('الشركة الوطنية للتطوير')
 *   chat.stage.value === 'confirming' && await chat.confirm(t('enterprise.assistant.confirm_message'))
 */
export function useEnterpriseAssistant() {
  const locale = useAppLocale()
  const { message: errorText } = useErrorMessage()

  const conversationId = ref<string | null>(null)
  const messages = ref<AssistantChatMessage[]>([])
  const fields = ref<EnterpriseAssistantFields>(emptyAssistantFields())
  const stage = ref<EnterpriseAssistantStage>('collecting')
  const leadId = ref<string | null>(null)
  const turnsLeft = ref<number | null>(null)
  const busy = ref(false)
  const issue = ref<AssistantIssue | null>(null)
  const issueMessage = ref<string | null>(null)
  /** The last reply was a fallback (the model could not answer): the form is suggested. */
  const suggestForm = ref(false)
  let sequence = 0

  const sent = computed(() => stage.value === 'confirmed')
  /** The chat can take no more messages: sent, or handed over to the form. */
  const closed = computed(() => sent.value || issue.value === 'unavailable' || issue.value === 'limit_reached')
  const lastAssistantText = computed(() => [...messages.value].reverse().find(entry => entry.role === 'assistant')?.text ?? '')

  function storage(): Storage | null {
    try {
      return import.meta.client ? window.sessionStorage : null
    }
    catch {
      return null
    }
  }

  function remember(id: string): void {
    try {
      storage()?.setItem(assistantStorageKey(locale.value), id)
    }
    catch { /* private mode or blocked storage: the chat still works, without resume */ }
  }

  function forget(): void {
    try {
      storage()?.removeItem(assistantStorageKey(locale.value))
    }
    catch { /* ignored */ }
  }

  function storedId(): string | null {
    try {
      return storage()?.getItem(assistantStorageKey(locale.value)) ?? null
    }
    catch {
      return null
    }
  }

  function push(role: AssistantChatMessage['role'], text: string): AssistantChatMessage {
    const entry: AssistantChatMessage = { id: ++sequence, role, text }
    messages.value.push(entry)
    // The reactive copy, so later changes (failed) render.
    return messages.value[messages.value.length - 1] ?? entry
  }

  function apply(reply: EnterpriseAssistantReply): void {
    if (reply.conversation_id) {
      conversationId.value = reply.conversation_id
      remember(reply.conversation_id)
    }
    fields.value = normalizeAssistantFields(reply.fields)
    stage.value = reply.stage
    leadId.value = reply.lead_id
    turnsLeft.value = reply.turns_left
    suggestForm.value = reply.fallback
    push('assistant', reply.reply)
    if (reply.stage === 'confirmed') forget()
  }

  /** Sends a visitor message; false when it was not taken (see `issue`). */
  async function send(text: string): Promise<boolean> {
    const message = text.trim()
    if (!message || busy.value || closed.value) return false
    return deliver(push('user', message))
  }

  /** «أؤكد إرسال الطلب»: the confirmation is an ordinary visitor message; the server decides. */
  function confirm(text: string): Promise<boolean> {
    return stage.value === 'confirming' ? send(text) : Promise.resolve(false)
  }

  async function retry(id: number): Promise<boolean> {
    const entry = messages.value.find(item => item.id === id && item.failed)
    if (!entry || busy.value || closed.value) return false
    return deliver(entry)
  }

  async function deliver(entry: AssistantChatMessage, renewed = false): Promise<boolean> {
    busy.value = true
    issue.value = null
    issueMessage.value = null
    entry.failed = false
    try {
      apply(await sendEnterpriseAssistantMessage(
        conversationId.value ? { conversation_id: conversationId.value, message: entry.text } : { message: entry.text },
      ))
      return true
    }
    catch (error) {
      const code = error instanceof ApiError ? error.code : null
      const status = error instanceof ApiError ? error.status : null
      if (code === 'assistant_unavailable' || code === 'maintenance') {
        issue.value = 'unavailable'
        entry.failed = true
      }
      else if (code === 'assistant_turn_limit_reached') {
        issue.value = 'limit_reached'
        entry.failed = true
      }
      else if (code === 'invalid_state_transition') {
        // Already sent (another tab, a double click): show the stored outcome.
        messages.value = messages.value.filter(item => item.id !== entry.id)
        await resume(conversationId.value)
      }
      else if (status === 404 && conversationId.value && !renewed) {
        // The conversation expired (or belongs to another network): start a new one with this message.
        const text = entry.text
        reset()
        const renewedOk = await deliver(push('user', text), true)
        if (renewedOk) issue.value = 'expired'
        return renewedOk
      }
      else if (status === 429) {
        issue.value = 'rate_limited'
        entry.failed = true
      }
      else {
        issue.value = 'error'
        issueMessage.value = errorText(error)
        entry.failed = true
      }
      return false
    }
    finally {
      busy.value = false
    }
  }

  /** Reloads a conversation of this tab (or the given one); a stale id is dropped. */
  async function resume(id: string | null = storedId()): Promise<boolean> {
    if (!id) return false
    try {
      const conversation = await fetchEnterpriseAssistantConversation(id)
      conversationId.value = conversation.id
      fields.value = normalizeAssistantFields(conversation.fields)
      stage.value = conversation.stage
      leadId.value = conversation.lead_id
      turnsLeft.value = conversation.turns_left
      messages.value = conversation.messages.map(item => ({ id: ++sequence, role: item.role, text: item.text }))
      if (conversation.stage === 'confirmed') forget()
      return true
    }
    catch {
      forget()
      return false
    }
  }

  function reset(): void {
    forget()
    conversationId.value = null
    messages.value = []
    fields.value = emptyAssistantFields()
    stage.value = 'collecting'
    leadId.value = null
    turnsLeft.value = null
    issue.value = null
    issueMessage.value = null
    suggestForm.value = false
  }

  return {
    conversationId: readonly(conversationId),
    messages,
    fields: readonly(fields),
    stage: readonly(stage),
    leadId: readonly(leadId),
    turnsLeft: readonly(turnsLeft),
    busy: readonly(busy),
    issue: readonly(issue),
    issueMessage: readonly(issueMessage),
    suggestForm: readonly(suggestForm),
    sent,
    closed,
    lastAssistantText,
    send,
    confirm,
    retry,
    resume,
    reset,
  }
}
