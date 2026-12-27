<script setup lang="ts">
import { RotateCcw, Send } from '@lucide/vue'
import { HELP_ASSISTANT_COUNTER_FROM, HELP_ASSISTANT_MESSAGE_MAX, helpAssistantReplyText, renderHelpAssistantReply } from '~/utils/assistant'

/**
 * The conversation with «مساعد بافو»: greeting and suggested questions, the log (replies rendered
 * as safe Markdown with same-site links opened by the router), the typing indicator, and the
 * composer. Accessibility follows the enterprise chat: `role="log"`, new replies announced once in
 * a polite live region, Enter sends and Shift+Enter adds a line (never while an IME composes).
 */
const emit = defineEmits<{ navigate: [] }>()

const { t } = useI18n()
const locale = useAppLocale()
const router = useRouter()
const chat = useHelpAssistant()
const { messages, busy, issue, signedIn } = chat

const draft = ref('')
const input = ref<HTMLTextAreaElement | null>(null)
const log = ref<HTMLElement | null>(null)
const announcement = ref('')
const inputId = useId()
const hintId = useId()

const remaining = computed(() => HELP_ASSISTANT_MESSAGE_MAX - draft.value.length)
const canSend = computed(() => draft.value.trim() !== '' && !busy.value)
const suggestions = computed(() => signedIn.value
  ? ['my_invitations', 'my_plan', 'create_competition', 'join_invitation']
  : ['create_competition', 'tender_vs_auction', 'plans', 'join_invitation'])
const issueText = computed(() => (issue.value ? t(`assistant.${issue.value}`) : null))

const RENDERED_LINK = /<a href="([^"]*)" data-assistant-link="">([\s\S]*?)<\/a>/g

/** Safe Markdown; a link to a page that does not exist stays plain text (never the 404 page). */
function html(text: string): string {
  return renderHelpAssistantReply(text, locale.value).replace(RENDERED_LINK, (match, href: string, label: string) =>
    router.resolve(href.replace(/&amp;/g, '&')).matched.length > 0 ? match : label)
}

async function submit(text?: string): Promise<void> {
  const content = (text ?? draft.value).trim()
  if (content === '' || busy.value) return
  if (text === undefined) draft.value = ''
  await nextTick()
  resize()
  // Focus stays in the dialog (a clicked suggestion disappears once the conversation starts).
  input.value?.focus()
  await chat.send(content)
}

function retry(id: number): void {
  input.value?.focus()
  void chat.retry(id)
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) return
  event.preventDefault()
  void submit()
}

/** Same-site links in replies open with the router (the panel stays usable on wide screens). */
function onLogClick(event: MouseEvent): void {
  const anchor = (event.target as HTMLElement | null)?.closest('a[data-assistant-link]')
  if (!anchor || event.metaKey || event.ctrlKey || event.shiftKey || event.button !== 0) return
  const href = anchor.getAttribute('href')
  if (!href) return
  event.preventDefault()
  void router.push(href)
  emit('navigate')
}

function resize(): void {
  const element = input.value
  if (!element) return
  element.style.height = 'auto'
  element.style.height = `${Math.min(element.scrollHeight, 144)}px`
}

function scrollToEnd(): void {
  const element = log.value
  if (element) element.scrollTop = element.scrollHeight
}

defineExpose({ focus: () => input.value?.focus(), scrollToEnd })

watch(() => [messages.value.length, busy.value], () => nextTick(scrollToEnd))

watch(() => messages.value.length, (length, previous) => {
  const latest = messages.value[length - 1]
  if (length > (previous ?? 0) && latest?.role === 'assistant') announcement.value = helpAssistantReplyText(latest.text)
})

onMounted(() => {
  chat.restore()
  nextTick(scrollToEnd)
})
</script>

<template>
  <div
    class="flex min-h-0 flex-1 flex-col"
    data-testid="help-assistant-chat"
  >
    <div
      ref="log"
      class="min-h-0 flex-1 overflow-y-auto px-4 py-4"
      role="log"
      aria-live="off"
      :aria-label="t('assistant.log_label')"
      :aria-busy="busy"
      tabindex="0"
      data-testid="help-assistant-log"
      @click="onLogClick"
    >
      <ol class="flex flex-col gap-3">
        <li class="flex max-w-[90%] flex-col items-start gap-1 self-start">
          <p class="rounded-2xl rounded-ss-sm border border-line bg-surface-muted px-3.5 py-2.5 text-sm leading-relaxed text-fg">
            <span class="sr-only">{{ t('assistant.title') }}: </span>{{ signedIn ? t('assistant.greeting_customer') : t('assistant.greeting_guest') }}
          </p>
        </li>
        <li
          v-if="messages.length === 0"
          class="flex flex-col gap-2"
          data-testid="help-assistant-suggestions"
        >
          <p class="text-xs font-semibold text-fg-muted">
            {{ t('assistant.suggestions_label') }}
          </p>
          <div class="flex flex-wrap gap-2">
            <button
              v-for="key in suggestions"
              :key="key"
              type="button"
              class="rounded-full border border-line-strong bg-surface px-3 py-1.5 text-start text-xs font-medium text-fg hover:bg-surface-muted focus-visible:outline-2 focus-visible:outline-ring disabled:opacity-55"
              :disabled="busy"
              @click="submit(t(`assistant.suggestion.${key}`))"
            >
              {{ t(`assistant.suggestion.${key}`) }}
            </button>
          </div>
        </li>
        <li
          v-for="entry in messages"
          :key="entry.id"
          class="flex max-w-[90%] flex-col gap-1"
          :class="entry.role === 'user' ? 'items-end self-end' : 'items-start self-start'"
          :data-role="entry.role"
        >
          <p
            v-if="entry.role === 'user'"
            class="rounded-2xl rounded-se-sm bg-primary px-3.5 py-2.5 text-sm leading-relaxed break-words whitespace-pre-line text-primary-fg"
          >
            <span class="sr-only">{{ t('assistant.you') }}: </span><EnterpriseBidiText :text="entry.text" />
          </p>
          <div
            v-else
            class="help-assistant-reply rounded-2xl rounded-ss-sm border border-line bg-surface-muted px-3.5 py-2.5 text-sm leading-relaxed break-words text-fg"
            data-testid="help-assistant-reply"
          >
            <span class="sr-only">{{ t('assistant.title') }}: </span>
            <!-- eslint-disable-next-line vue/no-v-html -- renderHelpAssistantReply: html:false, same-site links only -->
            <div v-html="html(entry.text)" />
          </div>
          <p
            v-if="entry.failed"
            class="flex items-center gap-2 text-xs text-danger"
          >
            {{ t('assistant.failed') }}
            <UiButton
              variant="link"
              size="sm"
              :icon="RotateCcw"
              :disabled="busy"
              @click="retry(entry.id)"
            >
              {{ t('assistant.retry') }}
            </UiButton>
          </p>
        </li>
        <li
          v-if="busy"
          class="self-start"
          data-testid="help-assistant-typing"
        >
          <span class="inline-flex items-center gap-1.5 rounded-2xl rounded-ss-sm border border-line bg-surface-muted px-4 py-3">
            <span class="sr-only">{{ t('assistant.typing') }}</span>
            <span
              v-for="dot in 3"
              :key="dot"
              class="size-1.5 rounded-full bg-fg-muted motion-safe:animate-bounce"
              :style="{ animationDelay: `${(dot - 1) * 150}ms` }"
              aria-hidden="true"
            />
          </span>
        </li>
      </ol>
    </div>

    <p
      class="sr-only"
      aria-live="polite"
      aria-atomic="true"
    >
      {{ announcement }}
    </p>

    <div
      v-if="issueText"
      class="px-4 pb-2"
    >
      <UiAlert
        tone="warning"
        role="alert"
        data-testid="help-assistant-issue"
      >
        {{ issueText }}
      </UiAlert>
    </div>

    <form
      class="flex flex-col gap-1.5 border-t border-line p-3"
      novalidate
      @submit.prevent="submit()"
    >
      <label
        :for="inputId"
        class="sr-only"
      >{{ t('assistant.input_label') }}</label>
      <div class="flex items-end gap-2">
        <textarea
          :id="inputId"
          ref="input"
          v-model="draft"
          rows="1"
          :maxlength="HELP_ASSISTANT_MESSAGE_MAX"
          :placeholder="t('assistant.input_placeholder')"
          :aria-describedby="hintId"
          enterkeyhint="send"
          autocomplete="off"
          class="max-h-36 min-h-11 flex-1 resize-none rounded-md border border-line-strong bg-surface px-3 py-2.5 text-sm text-fg placeholder:text-fg-subtle focus-visible:border-ring focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-ring"
          data-testid="help-assistant-input"
          @keydown="onKeydown"
          @input="resize"
        />
        <UiIconButton
          type="submit"
          variant="primary"
          size="lg"
          :icon="Send"
          flip-icon
          :label="t('assistant.send')"
          :disabled="!canSend"
          data-testid="help-assistant-send"
        />
      </div>
      <p
        :id="hintId"
        class="flex flex-wrap justify-between gap-x-4 text-[0.6875rem] text-fg-muted"
      >
        <span>{{ t('assistant.input_hint') }}</span>
        <span
          v-if="remaining <= HELP_ASSISTANT_MESSAGE_MAX - HELP_ASSISTANT_COUNTER_FROM"
          class="tabular-nums"
        >{{ t('assistant.chars_left', { count: remaining }) }}</span>
      </p>
    </form>
    <p class="border-t border-line bg-surface-muted px-4 py-2 text-[0.6875rem] text-fg-muted">
      {{ t('assistant.ai_note') }}
    </p>
  </div>
</template>

<style scoped>
.help-assistant-reply :deep(p) { margin: 0; }
.help-assistant-reply :deep(p + p),
.help-assistant-reply :deep(ul),
.help-assistant-reply :deep(ol) { margin-top: 0.5rem; }
.help-assistant-reply :deep(ul) { list-style: disc; padding-inline-start: 1.25rem; }
.help-assistant-reply :deep(ol) { list-style: decimal; padding-inline-start: 1.25rem; }
.help-assistant-reply :deep(li + li) { margin-top: 0.25rem; }
.help-assistant-reply :deep(a) { color: var(--color-primary); font-weight: 600; text-decoration: underline; text-underline-offset: 2px; }
.help-assistant-reply :deep(strong) { font-weight: 700; }
</style>
