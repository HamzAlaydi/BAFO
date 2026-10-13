<script setup lang="ts">
import { extendCompetition } from '~/services/competitions'
import type { IssuerCompetition } from '~/types/api/competitions'
import { EXTEND_PICKS, EXTEND_REASON_CHIPS, extendPickClose, minExtendClose, type ExtendPick, type ExtendReasonChip } from '~/utils/extend-picks'

/**
 * Manual extension (SCREENS W14/W19 `ExtendDialog`, ARCHITECTURE §7.17, FEEDBACK_R1 §8.2): while
 * scheduled or live. Quick picks «+30 دقيقة», «+ساعة», «+يوم» from the effective close, or «مخصص»
 * with the Riyadh picker; the new close must be at least 5 minutes after the effective close. Reason
 * chips «طلب المتنافسين وقتاً إضافياً», «تحديث المستندات», «أخرى» fill the reason text (5–1000), which
 * participants and invitees are told; «أخرى» needs the issuer's own words. `extend_invalid` shows the
 * server's earliest allowed close (`details.min_new_close_at`).
 */
const props = defineProps<{ competition: IssuerCompetition, effectiveCloseAt?: string | null }>()
const emit = defineEmits<{ extended: [competition: IssuerCompetition] }>()
const open = defineModel<boolean>('open', { default: false })

const { t } = useI18n()
const { message } = useErrorMessage()
const { formatDeadline } = useDate()

const REASON_MIN = 5
const REASON_MAX = 1000

const pick = ref<ExtendPick>('one_hour')
const newCloseAt = ref<string | null>(null)
const reasonChip = ref<ExtendReasonChip | null>(null)
const reason = ref('')
const busy = ref(false)
const error = ref<string | null>(null)
const attempted = ref(false)
const serverMin = ref<string | null>(null)

const currentClose = computed(() => props.effectiveCloseAt ?? props.competition.schedule.effective_close_at ?? props.competition.schedule.scheduled_close_at)
const minIso = computed(() => serverMin.value ?? minExtendClose(currentClose.value) ?? undefined)

const pickOptions = computed(() => EXTEND_PICKS.map(value => ({ value, label: t(`competitions.issuer.extend.picks.${value}`) })))
const pickModel = computed<ExtendPick | null>({
  get: () => pick.value,
  set: (value) => {
    if (!value) return
    pick.value = value
    const close = extendPickClose(currentClose.value, value)
    if (close) newCloseAt.value = close
    else newCloseAt.value ??= minExtendClose(currentClose.value)
    serverMin.value = null
  },
})

function chooseReason(chip: ExtendReasonChip): void {
  reasonChip.value = chip
  reason.value = chip === 'other' ? '' : t(`competitions.issuer.extend.reason_chips.${chip}`)
}

const closeError = computed(() => {
  if (serverMin.value) return t('competitions.issuer.extend.min_error', { time: formatDeadline(serverMin.value) })
  if (!attempted.value) return null
  if (!newCloseAt.value) return t('validation.required')
  if (minIso.value && Date.parse(newCloseAt.value) < Date.parse(minIso.value)) {
    return t('competitions.issuer.extend.min_error', { time: formatDeadline(minIso.value) })
  }
  return null
})
const reasonError = computed(() => {
  if (!attempted.value) return null
  const length = reason.value.trim().length
  if (reasonChip.value === 'other' && length === 0) return t('competitions.issuer.extend.reason_other_required')
  return length < REASON_MIN ? t('competitions.issuer.extend.reason_short', { min: REASON_MIN }) : null
})

watch(open, (value) => {
  if (!value) return
  pick.value = 'one_hour'
  newCloseAt.value = extendPickClose(currentClose.value, 'one_hour') ?? minExtendClose(currentClose.value)
  reasonChip.value = null
  reason.value = ''
  error.value = null
  attempted.value = false
  serverMin.value = null
}, { immediate: true })

watch(newCloseAt, (value) => {
  serverMin.value = null
  // A hand-edited time no longer matches the quick pick.
  if (value && pick.value !== 'custom' && value !== extendPickClose(currentClose.value, pick.value)) pick.value = 'custom'
})

async function confirm(): Promise<void> {
  attempted.value = true
  if (closeError.value || reasonError.value || !newCloseAt.value) return
  busy.value = true
  error.value = null
  try {
    const updated = await extendCompetition(props.competition.id, { new_close_at: newCloseAt.value, reason: reason.value.trim() })
    emit('extended', updated)
    open.value = false
  }
  catch (cause) {
    if (cause instanceof ApiError && cause.code === 'extend_invalid') {
      serverMin.value = cause.detailString('min_new_close_at')
      if (!serverMin.value) error.value = message(cause)
    }
    else {
      error.value = message(cause)
    }
  }
  finally {
    busy.value = false
  }
}
</script>

<template>
  <UiConfirmDialog
    v-model:open="open"
    :title="t('competitions.issuer.extend.title')"
    :description="t('competitions.issuer.extend.description')"
    :confirm-label="t('competitions.issuer.extend.confirm')"
    :busy="busy"
    :error="error"
    @confirm="confirm"
  >
    <div
      class="flex flex-col gap-4"
      data-testid="extend-dialog"
    >
      <p
        v-if="currentClose"
        class="text-sm text-fg-muted"
      >
        {{ t('competitions.issuer.extend.current') }}
        <UiDateTime
          :value="currentClose"
          format="deadline"
          class="font-semibold text-fg"
        />
      </p>
      <UiSegmented
        v-model="pickModel"
        :options="pickOptions"
        :label="t('competitions.issuer.extend.picks.label')"
        size="sm"
        block
      />
      <UiDateTimePicker
        v-model="newCloseAt"
        :label="t('competitions.issuer.extend.new_close')"
        :hint="t('competitions.issuer.extend.new_close_hint')"
        :error="closeError"
        :min="minIso"
        required
      />
      <fieldset class="flex flex-col gap-2">
        <legend class="mb-1 text-sm font-semibold text-fg">
          {{ t('competitions.issuer.extend.reason_chips.label') }}
        </legend>
        <div class="flex flex-wrap gap-2">
          <button
            v-for="chip in EXTEND_REASON_CHIPS"
            :key="chip"
            type="button"
            class="inline-flex min-h-9 items-center rounded-full border px-3 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            :class="reasonChip === chip ? 'border-primary bg-primary-soft text-primary-soft-fg' : 'border-line bg-surface text-fg hover:bg-surface-muted'"
            :aria-pressed="reasonChip === chip ? 'true' : 'false'"
            @click="chooseReason(chip)"
          >
            {{ t(`competitions.issuer.extend.reason_chips.${chip}`) }}
          </button>
        </div>
      </fieldset>
      <UiTextarea
        v-model="reason"
        :label="t('competitions.issuer.extend.reason')"
        :hint="t('competitions.issuer.extend.reason_hint')"
        :error="reasonError"
        :maxlength="REASON_MAX"
        :rows="3"
        required
      />
    </div>
  </UiConfirmDialog>
</template>
