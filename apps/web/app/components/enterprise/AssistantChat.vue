<script setup lang="ts">
import { Bot, CircleCheck, FileText, RotateCcw, Send, Sparkles } from '@lucide/vue'
import type { EnterpriseAssistantFields } from '~/types/api/billing'
import { ASSISTANT_COUNTER_FROM, ASSISTANT_MESSAGE_MAX } from '~/utils/enterprise-assistant'

/**
 * «مساعد بافو» chat on W44 `/enterprise`: the static greeting, the conversation, the typing indicator,
 * the confirmation step and the sent state, with «ما جمعناه حتى الآن» beside it.
 *
 * Accessibility: the log is `role="log"`; new assistant replies are announced once through a polite
 * live region (the visitor's own messages are not re-read). Enter sends, Shift+Enter adds a line
 * (never while an IME is composing). Focus stays in the composer while chatting and moves to the
 * outcome when the request is sent.
 *
 * Emits `use-form` (the visitor prefers the form, or wants to edit the summary there) and `handover`
 * (the assistant is unavailable or the conversation hit its limit), both with the fields so far, so
 * the page can prefill the form; `sent` with the lead reference.
 */
const emit = defineEmits<{
  'use-form': [fields: EnterpriseAssistantFields]
  'handover': [reason: 'unavailable' | 'limit_reached', fields: EnterpriseAssistantFields]
  'sent': [leadId: string]
}>()

const { t } = useI18n()
const chat = useEnterpriseAssistant()
const { messages, fields, stage, leadId, turnsLeft, busy, issue, issueMessage, suggestForm, sent, closed } = chat

const draft = ref('')
const input = ref<HTMLTextAreaElement | null>(null)
const log = ref<HTMLElement | null>(null)
const outcome = ref<HTMLElement | null>(null)
const announcement = ref('')
const inputId = useId()
const hintId = useId()

const remaining = computed(() => ASSISTANT_MESSAGE_MAX - draft.value.length)
const canSend = computed(() => draft.value.trim() !== '' && !busy.value && !closed.value)
const showTurnsLeft = computed(() => turnsLeft.value !== null && turnsLeft.value <= 5 && !sent.value)

const issueText = computed(() => {
  switch (issue.value) {
    case 'rate_limited': return t('enterprise.assistant.rate_limited')
    case 'expired': return t('enterprise.assistant.expired')
    case 'error': return t('enterprise.assistant.error')
    default: return null
  }
})

function snapshot(): EnterpriseAssistantFields {
  return { ...fields.value }
}

/** A message the server did not take stays in the log with a retry button. */
async function submit(): Promise<void> {
  if (!canSend.value) return
  const text = draft.value
  draft.value = ''
  await nextTick()
  resize()
  await chat.send(text)
}

async function confirmRequest(): Promise<void> {
  await chat.confirm(t('enterprise.assistant.confirm_message'))
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) return
  event.preventDefault()
  void submit()
}

/** Grows with the text up to about six lines. */
function resize(): void {
  const element = input.value
  if (!element) return
  element.style.height = 'auto'
  element.style.height = `${Math.min(element.scrollHeight, 168)}px`
}

function scrollToEnd(): void {
  const element = log.value
  if (element) element.scrollTop = element.scrollHeight
}

defineExpose({
  focus: () => input.value?.focus(),
  /** The fields gathered so far (to prefill the form when the visitor switches). */
  fields: snapshot,
})

watch(() => [messages.value.length, busy.value], () => nextTick(scrollToEnd))

watch(() => messages.value.length, (length, previous) => {
  const latest = messages.value[length - 1]
  if (length > (previous ?? 0) && latest?.role === 'assistant') announcement.value = latest.text
})

watch(issue, (value) => {
  if (value === 'unavailable' || value === 'limit_reached') emit('handover', value, snapshot())
})

watch(sent, async (value) => {
  if (!value) return
  if (leadId.value) emit('sent', leadId.value)
  await nextTick()
  outcome.value?.focus()
})

onMounted(() => {
  void chat.resume()
})
</script>

<template>
  <div
    class="grid gap-6 lg:grid-cols-[minmax(0,1fr)_19rem] lg:items-start"
    data-testid="assistant-chat"
  >
    <section
      class="flex flex-col overflow-hidden rounded-lg border border-line bg-surface shadow-xs"
      aria-labelledby="assistant-title"
    >
      <header class="flex flex-wrap items-center justify-between gap-3 border-b border-line bg-surface-muted px-4 py-3">
        <div class="flex min-w-0 items-center gap-3">
          <span
            class="flex size-10 shrink-0 items-center justify-center rounded-full bg-primary text-primary-fg"
            aria-hidden="true"
          >
            <Bot :size="20" />
          </span>
          <div class="min-w-0">
            <h3
              id="assistant-title"
              class="flex flex-wrap items-center gap-2 text-base font-bold text-fg"
            >
              {{ t('enterprise.assistant.title') }}
              <UiBadge
                tone="info"
                size="sm"
                :icon="Sparkles"
              >
                {{ t('enterprise.assistant.badge') }}
              </UiBadge>
            </h3>
            <p class="text-xs text-fg-muted">
              {{ t('enterprise.assistant.subtitle') }}
            </p>
          </div>
        </div>
        <UiButton
          v-if="!sent"
          variant="secondary"
          size="sm"
          :icon="FileText"
          data-testid="assistant-prefer-form"
          @click="emit('use-form', snapshot())"
        >
          {{ t('enterprise.assistant.prefer_form') }}
        </UiButton>
      </header>

      <div
        ref="log"
        class="max-h-[30rem] min-h-[18rem] overflow-y-auto px-4 py-5 sm:px-5"
        role="log"
        aria-live="off"
        :aria-label="t('enterprise.assistant.log_label')"
        :aria-busy="busy"
        tabindex="0"
        data-testid="assistant-log"
      >
        <ol class="flex flex-col gap-3">
          <li class="flex max-w-[85%] flex-col items-start gap-1 self-start">
            <p class="rounded-2xl rounded-ss-sm border border-line bg-surface-muted px-4 py-2.5 text-[0.9375rem] leading-relaxed text-fg">
              <span class="sr-only">{{ t('enterprise.assistant.title') }}: </span>{{ t('enterprise.assistant.greeting') }}
            </p>
          </li>
          <li
            v-for="entry in messages"
            :key="entry.id"
            class="flex max-w-[85%] flex-col gap-1"
            :class="entry.role === 'user' ? 'items-end self-end' : 'items-start self-start'"
            :data-role="entry.role"
          >
            <p
              class="rounded-2xl px-4 py-2.5 text-[0.9375rem] leading-relaxed break-words whitespace-pre-line"
              :class="entry.role === 'user'
                ? 'rounded-se-sm bg-primary text-primary-fg'
                : 'rounded-ss-sm border border-line bg-surface-muted text-fg'"
            >
              <span class="sr-only">{{ entry.role === 'user' ? t('enterprise.assistant.you') : t('enterprise.assistant.title') }}: </span><EnterpriseBidiText :text="entry.text" />
            </p>
            <p
              v-if="entry.failed"
              class="flex items-center gap-2 text-xs text-danger"
            >
              {{ t('enterprise.assistant.failed') }}
              <UiButton
                v-if="!closed"
                variant="link"
                size="sm"
                :icon="RotateCcw"
                :disabled="busy"
                @click="chat.retry(entry.id)"
              >
                {{ t('enterprise.assistant.retry') }}
              </UiButton>
            </p>
          </li>
          <li
            v-if="busy"
            class="self-start"
            data-testid="assistant-typing"
          >
            <span class="inline-flex items-center gap-1.5 rounded-2xl rounded-ss-sm border border-line bg-surface-muted px-4 py-3">
              <span class="sr-only">{{ t('enterprise.assistant.typing') }}</span>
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
        data-testid="assistant-announcer"
      >
        {{ announcement }}
      </p>

      <div
        v-if="stage === 'confirming' && !busy && !closed"
        class="flex flex-col gap-3 border-t border-line bg-primary-soft/40 px-4 py-3 sm:flex-row sm:items-center sm:justify-between"
        data-testid="assistant-confirm"
      >
        <p class="text-sm text-fg">
          {{ t('enterprise.assistant.confirm_hint') }}
        </p>
        <div class="flex flex-wrap gap-2">
          <UiButton
            variant="secondary"
            size="sm"
            :icon="FileText"
            @click="emit('use-form', snapshot())"
          >
            {{ t('enterprise.assistant.edit_in_form') }}
          </UiButton>
          <UiButton
            size="sm"
            :icon="CircleCheck"
            data-testid="assistant-confirm-button"
            @click="confirmRequest"
          >
            {{ t('enterprise.assistant.confirm') }}
          </UiButton>
        </div>
      </div>

      <div
        v-if="issueText"
        class="px-4 pt-3"
      >
        <UiAlert
          :tone="issue === 'expired' ? 'info' : 'warning'"
          role="alert"
          data-testid="assistant-issue"
        >
          {{ issueText }}
          <template v-if="issue === 'error' && issueMessage">
            <span class="sr-only"> ({{ issueMessage }})</span>
          </template>
        </UiAlert>
      </div>
      <p
        v-if="suggestForm && !closed"
        class="px-4 pt-3 text-sm text-fg-muted"
      >
        {{ t('enterprise.assistant.fallback_hint') }}
      </p>

      <div
        v-if="sent"
        ref="outcome"
        class="flex flex-col items-center gap-3 border-t border-line px-4 py-8 text-center"
        role="status"
        tabindex="-1"
        data-testid="assistant-sent"
      >
        <span
          class="inline-flex size-12 items-center justify-center rounded-full bg-primary-soft text-primary-soft-fg"
          aria-hidden="true"
        >
          <CircleCheck :size="24" />
        </span>
        <p class="text-lg font-bold text-fg">
          {{ t('enterprise.assistant.sent_title') }}
        </p>
        <p class="max-w-md text-fg-muted">
          {{ t('enterprise.assistant.sent_body') }}
        </p>
        <p
          v-if="leadId"
          class="text-sm text-fg-muted"
        >
          {{ t('enterprise.assistant.reference') }}:
          <bdi
            class="font-mono font-semibold text-fg"
            data-testid="assistant-reference"
          >{{ leadId.toUpperCase() }}</bdi>
        </p>
        <UiButton
          to="/"
          variant="secondary"
        >
          {{ t('enterprise.form.back_home') }}
        </UiButton>
      </div>

      <form
        v-else
        class="flex flex-col gap-2 border-t border-line p-3 sm:p-4"
        novalidate
        data-testid="assistant-composer"
        @submit.prevent="submit"
      >
        <label
          :for="inputId"
          class="sr-only"
        >{{ t('enterprise.assistant.input_label') }}</label>
        <div class="flex items-end gap-2">
          <textarea
            :id="inputId"
            ref="input"
            v-model="draft"
            rows="1"
            :maxlength="ASSISTANT_MESSAGE_MAX"
            :placeholder="t('enterprise.assistant.input_placeholder')"
            :aria-describedby="hintId"
            :disabled="closed"
            enterkeyhint="send"
            autocomplete="off"
            class="max-h-42 min-h-11 flex-1 resize-none rounded-md border border-line-strong bg-surface px-3 py-2.5 text-[0.9375rem] text-fg placeholder:text-fg-subtle focus-visible:border-ring focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-ring disabled:opacity-55"
            data-testid="assistant-input"
            @keydown="onKeydown"
            @input="resize"
          />
          <UiIconButton
            type="submit"
            variant="primary"
            size="lg"
            :icon="Send"
            flip-icon
            :label="t('enterprise.assistant.send')"
            :disabled="!canSend"
            data-testid="assistant-send"
          />
        </div>
        <p
          :id="hintId"
          class="flex flex-wrap justify-between gap-x-4 gap-y-1 text-xs text-fg-muted"
        >
          <span>{{ t('enterprise.assistant.input_hint') }}</span>
          <span
            v-if="remaining <= ASSISTANT_MESSAGE_MAX - ASSISTANT_COUNTER_FROM"
            class="tabular-nums"
          >{{ t('enterprise.assistant.chars_left', { count: remaining }) }}</span>
          <span v-else-if="showTurnsLeft">{{ t('enterprise.assistant.turns_left', { count: turnsLeft ?? 0 }) }}</span>
        </p>
      </form>
      <p class="border-t border-line bg-surface-muted px-4 py-2.5 text-xs text-fg-muted">
        {{ t('enterprise.assistant.ai_note') }}
      </p>
    </section>

    <aside class="lg:sticky lg:top-24">
      <EnterpriseAssistantSummary :fields="fields" />
    </aside>
  </div>
</template>
