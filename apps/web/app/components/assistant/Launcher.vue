<script setup lang="ts">
import { Bot, MessageCircleQuestion, RotateCcw, X } from '@lucide/vue'

/**
 * «مساعد بافو» floating launcher, mounted once in app.vue (client only) so it is on every page:
 * the landing, the public pages and the dashboard. It shows when the server has the assistant on
 * (`features.assistant`), except on /enterprise (that page embeds the quote assistant), behind a
 * blocking dashboard gate, or on pages that opt out (`definePageMeta({ assistant: false })`).
 * `assistant: 'raised'` lifts it above an end-side sticky action bar (wizard, organization form).
 *
 * Wide screens: a non-modal panel at the bottom end corner (the page stays usable). Phones: the
 * panel fills the screen. Esc closes it and focus returns to the launcher.
 */
const { t } = useI18n()
const route = useRoute()
const appConfig = useAppConfigStore()
const auth = useAuthStore()
const chat = useHelpAssistant()

const open = ref(false)
const panel = ref<{ focus: () => void, scrollToEnd: () => void } | null>(null)
const small = ref(false)
const launcher = ref<HTMLElement | null>(null)
const panelId = useId()

const blockedGates = new Set(['account_inactive', 'organization_suspended'])
const visible = computed(() => appConfig.assistantEnabled
  && route.meta.assistant !== false
  && !/^\/(ar|en)\/enterprise\/?$/.test(route.path)
  && !blockedGates.has(String(auth.gate ?? '')))
// The setup wizard steps are children of the competition page, so their sticky bar is matched by path.
const raised = computed(() => route.meta.assistant === 'raised' || /\/dashboard\/competitions\/[^/]+\/setup(\/|$)/.test(route.path))

async function toggle(): Promise<void> {
  open.value = !open.value
  if (open.value) {
    await nextTick()
    panel.value?.scrollToEnd()
    panel.value?.focus()
  }
}

function close(): void {
  open.value = false
  nextTick(() => launcher.value?.focus())
}

function newChat(): void {
  chat.reset()
  nextTick(() => panel.value?.focus())
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape' && open.value) {
    event.stopPropagation()
    close()
  }
}

/** On phones the panel covers the page: close it when a link in a reply opens another page. */
function onNavigate(): void {
  if (import.meta.client && window.matchMedia('(max-width: 639px)').matches) close()
}

// A new session (sign in, sign out, another account) never sees the previous conversation: a
// sign-out removes every customer transcript of the tab, and each session has its own key.
watch(() => auth.isAuthenticated, (signedIn, wasSignedIn) => {
  if (wasSignedIn && !signedIn) chat.forgetCustomer()
  chat.restore()
})

// Phones: the panel covers the screen, so it is modal there (page scroll locked). Wide screens:
// non-modal, the page stays usable beside it.
let query: MediaQueryList | null = null
function onMedia(): void {
  small.value = query?.matches === true
}
watch([open, small, visible], ([isOpen, isSmall, isVisible]) => {
  if (!import.meta.client) return
  document.body.classList.toggle('overflow-hidden', isOpen && isSmall && isVisible)
  // Room under the page content so the launcher never covers the last buttons on phones.
  document.documentElement.classList.toggle('has-help-launcher', isVisible)
})

onMounted(() => {
  query = window.matchMedia('(max-width: 639px)')
  onMedia()
  query.addEventListener('change', onMedia)
})

onBeforeUnmount(() => {
  query?.removeEventListener('change', onMedia)
  document.body.classList.remove('overflow-hidden')
  document.documentElement.classList.remove('has-help-launcher')
})
</script>

<template>
  <div
    v-if="visible"
    data-testid="help-assistant"
  >
    <section
      v-show="open"
      :id="panelId"
      role="dialog"
      :aria-modal="small ? 'true' : 'false'"
      :aria-label="t('assistant.title')"
      class="fixed inset-0 z-40 flex flex-col overflow-hidden bg-surface shadow-lg sm:inset-auto sm:end-4 sm:bottom-20 sm:h-[min(36rem,calc(100dvh-7rem))] sm:w-[24rem] sm:rounded-lg sm:border sm:border-line"
      :class="raised ? 'sm:bottom-36 sm:h-[min(36rem,calc(100dvh-11rem))]' : ''"
      data-testid="help-assistant-panel"
      @keydown="onKeydown"
    >
      <header class="flex items-center justify-between gap-2 border-b border-line bg-surface-muted px-4 py-3">
        <div class="flex min-w-0 items-center gap-2.5">
          <span
            class="flex size-9 shrink-0 items-center justify-center rounded-full bg-primary text-primary-fg"
            aria-hidden="true"
          >
            <Bot :size="18" />
          </span>
          <div class="min-w-0">
            <h2 class="text-sm font-bold text-fg">
              {{ t('assistant.title') }}
            </h2>
            <p class="truncate text-xs text-fg-muted">
              {{ t('assistant.subtitle') }}
            </p>
          </div>
        </div>
        <div class="flex shrink-0 items-center gap-1">
          <UiIconButton
            v-if="chat.messages.value.length > 0"
            :icon="RotateCcw"
            :label="t('assistant.new_chat')"
            size="sm"
            :disabled="chat.busy.value"
            data-testid="help-assistant-reset"
            @click="newChat"
          />
          <UiIconButton
            :icon="X"
            :label="t('assistant.close')"
            size="sm"
            data-testid="help-assistant-close"
            @click="close"
          />
        </div>
      </header>
      <AssistantChat
        ref="panel"
        @navigate="onNavigate"
      />
    </section>

    <button
      v-show="!open"
      ref="launcher"
      type="button"
      class="fixed end-4 bottom-4 z-40 inline-flex items-center gap-2 rounded-full bg-primary px-4 py-3 text-sm font-semibold text-primary-fg shadow-lg hover:opacity-95 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
      :class="raised ? 'bottom-24' : ''"
      :aria-expanded="open"
      :aria-controls="panelId"
      data-testid="help-assistant-open"
      @click="toggle"
    >
      <MessageCircleQuestion
        :size="20"
        aria-hidden="true"
      />
      <span class="hidden sm:inline">{{ t('assistant.open') }}</span>
      <span class="sr-only sm:hidden">{{ t('assistant.open') }}</span>
    </button>
  </div>
</template>
