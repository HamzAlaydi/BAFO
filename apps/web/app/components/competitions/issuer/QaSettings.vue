<script setup lang="ts">
import { CalendarClock } from '@lucide/vue'
import { updateQaWindow } from '~/services/competitions'
import type { CompetitionStatus, QaWindow } from '~/types/api/competitions'

/**
 * «تبقى غرفة الأسئلة مفتوحة حتى» (FEEDBACK_R1 §9.3, D-R1-08), for users with
 * `permissions.can_manage_qa` (the company owner or admin): the competition's close (the default; it
 * follows every extension) or a set date, from now up to 14 days after the close (`PUT …/qa`). The
 * same card is in the W18 board and in wizard step 4 for drafts. 422 `qa_closes_at_invalid` shows the
 * server's latest allowed date (`details.max`).
 */
const props = defineProps<{
  competitionId: string
  status: CompetitionStatus
  qa: QaWindow | null | undefined
  /** The effective close (or the scheduled close of a draft). */
  closeAt: string | null
}>()
const emit = defineEmits<{ updated: [qa: QaWindow] }>()

const { t } = useI18n()
const toast = useToast()
const { message } = useErrorMessage()
const { formatDeadline } = useDate()
const clock = useServerTime()

type Mode = 'close' | 'date'
const mode = ref<Mode>(props.qa?.closes_at ? 'date' : 'close')
const date = ref<string | null>(props.qa?.closes_at ?? null)
const busy = ref(false)
const error = ref<string | null>(null)

watch(() => props.qa?.closes_at ?? null, (value) => {
  mode.value = value ? 'date' : 'close'
  date.value = value
})

const nowIso = computed(() => new Date(clock.now()).toISOString())
const maxIso = computed(() => qaMaxClosesAt(props.closeAt) ?? undefined)
const editable = computed(() => ['draft', 'scheduled', 'live', 'closed', 'bafo_round'].includes(props.status))

const modeOptions = computed(() => [
  { value: 'close' as const, label: t('qa.settings.until_close') },
  { value: 'date' as const, label: t('qa.settings.until_date') },
])
const modeModel = computed<Mode | null>({
  get: () => mode.value,
  set: (value) => {
    if (!value) return
    mode.value = value
    error.value = null
    if (value === 'date' && !date.value) date.value = props.closeAt
  },
})

const dirty = computed(() => {
  const saved = props.qa?.closes_at ?? null
  return mode.value === 'close' ? saved !== null : date.value !== saved
})

const dateError = computed(() => {
  if (mode.value !== 'date' || !date.value) return null
  const at = Date.parse(date.value)
  if (at <= clock.now()) return t('qa.settings.after_now')
  if (maxIso.value && at > Date.parse(maxIso.value)) return t('qa.settings.max_error', { max: formatDeadline(maxIso.value) })
  return null
})

async function save(): Promise<void> {
  if (busy.value || dateError.value) return
  if (mode.value === 'date' && !date.value) {
    error.value = t('validation.required')
    return
  }
  busy.value = true
  error.value = null
  try {
    const updated = await updateQaWindow(props.competitionId, mode.value === 'date' ? date.value : null)
    emit('updated', updated)
    toast.success(t('qa.settings.saved'))
  }
  catch (cause) {
    if (cause instanceof ApiError && cause.code === 'qa_closes_at_invalid') {
      const max = cause.detailString('max')
      error.value = max ? t('qa.settings.max_error', { max: formatDeadline(max) }) : message(cause)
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
  <UiCard
    v-if="editable"
    :title="t('qa.settings.title')"
    :description="t('qa.settings.description')"
    data-testid="qa-settings"
  >
    <form
      class="flex flex-col gap-4"
      novalidate
      @submit.prevent="save"
    >
      <UiSegmented
        v-model="modeModel"
        :options="modeOptions"
        :label="t('qa.settings.open_until')"
        size="sm"
      />
      <UiDateTimePicker
        v-if="mode === 'date'"
        v-model="date"
        :label="t('qa.settings.date_label')"
        :hint="maxIso ? t('qa.settings.date_hint', { max: formatDeadline(maxIso) }) : t('common.datetime.hint')"
        :min="nowIso"
        :max="maxIso"
        :error="dateError"
        required
      />
      <div
        v-else-if="qa?.effective_closes_at"
        class="flex items-start gap-2 text-sm text-fg-muted"
      >
        <CalendarClock
          :size="16"
          class="mt-0.5 shrink-0"
          aria-hidden="true"
        />
        <p class="flex min-w-0 flex-col">
          <span>{{ t('qa.settings.follows_close') }}</span>
          <UiDateTime
            :value="qa.effective_closes_at"
            format="deadline"
            class="font-semibold text-fg"
          />
        </p>
      </div>
      <UiAlert
        v-if="error"
        tone="danger"
        role="alert"
      >
        {{ error }}
      </UiAlert>
      <div class="flex justify-end">
        <UiButton
          type="submit"
          size="sm"
          variant="secondary"
          :loading="busy"
          :disabled="!dirty || Boolean(dateError)"
        >
          {{ t('common.actions.save') }}
        </UiButton>
      </div>
    </form>
  </UiCard>
</template>
