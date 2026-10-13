<script setup lang="ts">
import { CreditCard, Hourglass } from '@lucide/vue'
import { startTrial } from '~/services/billing'
import type { AccessCta } from '~/types/api/competitions'

/**
 * The action offered to a `plan_required` invitee (FEEDBACK_R1 §7.1), chosen by the server's
 * `access.cta`: `start_trial` → «ابدأ الفترة التجريبية المجانية» (`POST /billing/trial`, then the
 * session is refreshed and `started` fires so the caller refetches and opens the join dialog);
 * `subscribe` → «اشترك الآن» to the plans page with `?return=` back to the competition. Without
 * `billing.purchase` it says to ask the company's account owner. Older servers send no `cta`: the
 * organisation's `trial_available` decides.
 */
const props = withDefaults(defineProps<{
  cta?: AccessCta | null
  /** The page to come back to after subscribing (`/dashboard/...`). */
  returnTo: string
  size?: 'sm' | 'md'
}>(), {
  cta: null,
  size: 'md',
})

const emit = defineEmits<{ started: [] }>()
const { t } = useI18n()
const auth = useAuthStore()
const toast = useToast()
const { message } = useErrorMessage()

const busy = ref(false)
const error = ref<string | null>(null)

const action = computed<AccessCta>(() => props.cta ?? (auth.organization?.trial_available ? 'start_trial' : 'subscribe'))
const canPurchase = computed(() => auth.can('billing.purchase'))
const plansTo = computed(() => ({ path: '/dashboard/billing/plans', query: { return: props.returnTo } }))

async function onStartTrial(): Promise<void> {
  if (busy.value) return
  busy.value = true
  error.value = null
  try {
    await startTrial()
    toast.success(t('billing.overview.trial.started'))
    await auth.fetchMe().catch(() => {})
    emit('started')
  }
  catch (cause) {
    error.value = message(cause)
    if (cause instanceof ApiError && cause.code === 'trial_not_available') auth.fetchMe().catch(() => {})
  }
  finally {
    busy.value = false
  }
}
</script>

<template>
  <div
    class="flex flex-col gap-2"
    data-testid="plan-cta"
    :data-cta="action"
  >
    <p
      v-if="!canPurchase"
      class="text-sm text-fg-muted"
      data-testid="plan-cta-ask-owner"
    >
      {{ t('invitations.plan_cta.ask_owner') }}
    </p>
    <UiButton
      v-else-if="action === 'start_trial'"
      :size="size"
      :icon="Hourglass"
      :loading="busy"
      data-testid="plan-cta-trial"
      @click="onStartTrial"
    >
      {{ t('invitations.plan_cta.start_trial') }}
    </UiButton>
    <UiButton
      v-else
      :size="size"
      :to="plansTo"
      :icon="CreditCard"
      data-testid="plan-cta-subscribe"
    >
      {{ t('invitations.plan_cta.subscribe') }}
    </UiButton>
    <UiAlert
      v-if="error"
      tone="danger"
      role="alert"
    >
      {{ error }}
    </UiAlert>
  </div>
</template>
