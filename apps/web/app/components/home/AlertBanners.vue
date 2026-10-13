<script setup lang="ts">
import { startTrial } from '~/services/billing'
import type { HomeAlert, HomeAlertCode } from '~/types/api/competitions'

/**
 * Global banners under the top bar, from `GET /home` `alerts` (SCREENS §2.3). Loaded once per
 * session by the dashboard layout; dismissible for the browser session. Never red.
 *
 * `invitations_waiting_plan` (FEEDBACK_R1 §7.1, first in the list): «لديكم {count} دعوة بانتظار
 * الاشتراك» with the free trial when the organisation can still start it (else subscribe), and a link
 * to the waiting invitations.
 */
const { t } = useI18n()
const auth = useAuthStore()
const home = useHomeStore()
const toast = useToast()
const { message } = useErrorMessage()
const startingTrial = ref(false)

const WARNING_CODES: HomeAlertCode[] = ['subscription_expiring', 'subscription_expired']

function text(alert: HomeAlert): string {
  if (alert.code === 'subscription_expiring') {
    const days = Number(alert.params.days_left ?? 0)
    return t('home.alerts.subscription_expiring', { days_left: days }, days)
  }
  if (alert.code === 'invitations_waiting_plan') {
    const count = Number(alert.params.count ?? 0)
    return t('home.alerts.invitations_waiting_plan', { count }, count)
  }
  return t(`home.alerts.${alert.code}`)
}

async function beginTrial(): Promise<void> {
  startingTrial.value = true
  try {
    await startTrial()
    toast.success(t('home.alerts.trial_started'))
    await Promise.all([auth.fetchMe(), home.load()])
  }
  catch (error) {
    toast.error(message(error))
  }
  finally {
    startingTrial.value = false
  }
}
</script>

<template>
  <div v-if="home.alerts.length > 0">
    <UiBanner
      v-for="alert in home.alerts"
      :key="alert.code"
      :tone="WARNING_CODES.includes(alert.code) ? 'warning' : 'info'"
      dismissible
      @dismiss="home.dismiss(alert.code)"
    >
      {{ text(alert) }}
      <template #action>
        <span
          v-if="alert.code === 'invitations_waiting_plan'"
          class="flex flex-wrap gap-2"
          data-testid="alert-invitations-waiting"
        >
          <UiButton
            v-if="auth.can('billing.purchase') && auth.organization?.trial_available"
            size="sm"
            variant="secondary"
            :loading="startingTrial"
            @click="beginTrial"
          >
            {{ t('invitations.plan_cta.start_trial') }}
          </UiButton>
          <UiButton
            v-else-if="auth.can('billing.purchase')"
            size="sm"
            variant="secondary"
            :to="{ path: '/dashboard/billing/plans', query: { return: '/dashboard/participating' } }"
          >
            {{ t('invitations.plan_cta.subscribe') }}
          </UiButton>
          <UiButton
            size="sm"
            variant="ghost"
            to="/dashboard/participating"
          >
            {{ t('home.alerts.actions.view_invitations') }}
          </UiButton>
        </span>
        <UiButton
          v-else-if="alert.code === 'trial_available' && auth.can('billing.purchase')"
          size="sm"
          variant="secondary"
          :loading="startingTrial"
          @click="beginTrial"
        >
          {{ t('home.alerts.actions.start_trial') }}
        </UiButton>
        <UiButton
          v-else-if="alert.code === 'billing_profile_incomplete'"
          size="sm"
          variant="secondary"
          :to="{ path: '/dashboard/organization' }"
        >
          {{ t('home.alerts.actions.complete_profile') }}
        </UiButton>
        <UiButton
          v-else-if="alert.code === 'subscription_expiring' && auth.can('billing.purchase')"
          size="sm"
          variant="secondary"
          to="/dashboard/billing/plans"
        >
          {{ t('home.alerts.actions.renew') }}
        </UiButton>
        <UiButton
          v-else-if="alert.code === 'subscription_expired' || alert.code === 'plan_required'"
          size="sm"
          variant="secondary"
          to="/dashboard/billing/plans"
        >
          {{ t('home.alerts.actions.view_plans') }}
        </UiButton>
      </template>
    </UiBanner>
  </div>
</template>
