import { sendHelpAssistantMessage } from '~/services/assistant'
import type { HelpAssistantTurn } from '~/types/api/assistant'
import { ApiError } from '~/utils/api-error'
import {
  forgetHelpAssistantCustomerTranscripts,
  HELP_ASSISTANT_HISTORY_MAX,
  HELP_ASSISTANT_HISTORY_MESSAGE_MAX,
  helpAssistantStorageKey,
} from '~/utils/assistant'

export interface HelpChatMessage {
  id: number
  role: 'user' | 'assistant'
  text: string
  /** A message the server did not take (network, rate limit, unavailable): offered for retry. */
  failed?: boolean
}

/** Why the last message got no answer. */
export type HelpChatIssue = 'unavailable' | 'rate_limited' | 'error'

/**
 * «مساعد بافو», the in-product help assistant (floating chat on every page). The browser keeps
 * the transcript and sends the visible turns back with each message; the server is stateless.
 *
 * Isolation between people on a shared browser: a customer transcript is keyed by a hash of the
 * sign-in session (sessionStorage, per tab and language), every customer transcript of the tab is
 * removed when the session ends, and a reply that comes back after the session or language changed
 * is dropped (generation counter). State is shared (`useState`) by the launcher and the panel.
 */
export function useHelpAssistant() {
  const locale = useAppLocale()
  const auth = useAuthStore()
  const token = useAuthToken()
  const route = useRoute()

  const messages = useState<HelpChatMessage[]>('help-assistant:messages', () => [])
  const busy = useState<boolean>('help-assistant:busy', () => false)
  const issue = useState<HelpChatIssue | null>('help-assistant:issue', () => null)
  const restoredKey = useState<string | null>('help-assistant:restored', () => null)
  const generation = useState<number>('help-assistant:generation', () => 0)
  /** How the server last answered (`customer` or `visitor`); null until the first answer of this transcript. */
  const mode = useState<'customer' | 'visitor' | null>('help-assistant:mode', () => null)

  const storageKey = computed(() => helpAssistantStorageKey(locale.value, auth.isAuthenticated ? (token.value ?? null) : null))

  function storage(): Storage | null {
    try {
      return import.meta.client ? window.sessionStorage : null
    }
    catch {
      return null
    }
  }

  function persist(): void {
    try {
      storage()?.setItem(storageKey.value, JSON.stringify({ mode: mode.value, messages: messages.value.filter(entry => !entry.failed).slice(-40) }))
    }
    catch {
      // storage full or blocked: the chat still works for this page view
    }
  }

  /** Removes every signed-in transcript of this tab (on sign-out, or when no session is left). */
  function forgetCustomer(): void {
    try {
      const store = storage()
      if (store) forgetHelpAssistantCustomerTranscripts(store)
    }
    catch {
      // ignored
    }
  }

  /** Loads the transcript of this tab, language and session (again whenever one of them changes). */
  function restore(): void {
    if (!auth.isAuthenticated) forgetCustomer()
    if (restoredKey.value === storageKey.value) return
    restoredKey.value = storageKey.value
    generation.value++
    issue.value = null
    busy.value = false
    try {
      const raw = storage()?.getItem(storageKey.value)
      const parsed = (raw ? JSON.parse(raw) : {}) as { mode?: unknown, messages?: unknown }
      const list = Array.isArray(parsed.messages) ? parsed.messages : []
      messages.value = list.filter((entry): entry is HelpChatMessage => typeof entry?.text === 'string' && typeof entry?.id === 'number' && (entry.role === 'user' || entry.role === 'assistant'))
      mode.value = parsed.mode === 'customer' || parsed.mode === 'visitor' ? parsed.mode : null
    }
    catch {
      messages.value = []
      mode.value = null
    }
  }

  function reset(): void {
    generation.value++
    messages.value = []
    issue.value = null
    busy.value = false
    mode.value = null
    try {
      storage()?.removeItem(storageKey.value)
    }
    catch {
      // ignored
    }
  }

  function nextId(): number {
    return messages.value.reduce((max, entry) => Math.max(max, entry.id), 0) + 1
  }

  /** The turns before `upTo` that the server takes back (answered, text only, capped). */
  function history(upTo: number): HelpAssistantTurn[] {
    return messages.value
      .filter(entry => entry.id < upTo && !entry.failed)
      .slice(-HELP_ASSISTANT_HISTORY_MAX)
      .map(entry => ({ role: entry.role, content: entry.text.slice(0, HELP_ASSISTANT_HISTORY_MESSAGE_MAX) }))
  }

  function pagePath(): string | undefined {
    const path = route.path.replace(/^\/(ar|en)(?=\/|$)/, '') || '/'
    return /^\/[\w\-./]*$/.test(path) ? path.slice(0, 200) : undefined
  }

  async function ask(entry: HelpChatMessage): Promise<void> {
    const started = generation.value
    const key = storageKey.value
    busy.value = true
    issue.value = null
    try {
      const result = await sendHelpAssistantMessage({ message: entry.text, history: history(entry.id), page: pagePath() })
      if (started !== generation.value || key !== storageKey.value) return
      mode.value = result.mode === 'customer' ? 'customer' : 'visitor'
      messages.value = [...messages.value.map(item => (item.id === entry.id ? { ...item, failed: false } : item)), { id: nextId(), role: 'assistant', text: result.reply }]
    }
    catch (error) {
      if (started !== generation.value || key !== storageKey.value) return
      messages.value = messages.value.map(item => (item.id === entry.id ? { ...item, failed: true } : item))
      const status = error instanceof ApiError ? error.status : 0
      const code = error instanceof ApiError ? error.code : null
      issue.value = status === 429
        ? 'rate_limited'
        : (code === 'assistant_unavailable' || code === 'maintenance' || status === 502 || status === 503 || status === 504) ? 'unavailable' : 'error'
    }
    finally {
      if (started === generation.value && key === storageKey.value) {
        busy.value = false
        persist()
      }
    }
  }

  async function send(text: string): Promise<void> {
    const content = text.trim()
    if (content === '' || busy.value) return
    const entry: HelpChatMessage = { id: nextId(), role: 'user', text: content }
    messages.value = [...messages.value, entry]
    await ask(entry)
  }

  /** Sends a failed message again, at the end of the conversation (its answer lands under it). */
  async function retry(id: number): Promise<void> {
    const failed = messages.value.find(message => message.id === id && message.failed)
    if (!failed || busy.value) return
    const entry: HelpChatMessage = { id: nextId(), role: 'user', text: failed.text }
    messages.value = [...messages.value.filter(message => message.id !== id), entry]
    await ask(entry)
  }

  return {
    messages: readonly(messages),
    busy: readonly(busy),
    issue: readonly(issue),
    /** Customer greeting and suggestions: as the server last answered, else from the session cookie. */
    signedIn: computed(() => (mode.value ?? (auth.isAuthenticated ? 'customer' : 'visitor')) === 'customer'),
    restore,
    reset,
    send,
    retry,
    forgetCustomer,
  }
}
