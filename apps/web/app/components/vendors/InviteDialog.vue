<script setup lang="ts">
import { Send } from '@lucide/vue'
import { inviteFromVendors, listIssuerCompetitions } from '~/services/competitions'
import type { InviteFromVendorsRequest, IssuerCompetitionListItem } from '~/types/api/competitions'

/**
 * «دعوة إلى منافسة…» from the supplier book (FEEDBACK_R1 §10.3): pick one of the issuer's draft,
 * scheduled or live competitions, then `POST …/invitations/from-vendors` with the selected suppliers,
 * tags or specialties. Duplicates and blocked suppliers are skipped, not refused; the toast reads
 * «أُضيف {created}، وتم تجاوز {skipped}». 422 `no_vendors_matched` and the other refusals show in place.
 */
const props = defineProps<{
  /** What to invite (at least one list is non-empty). */
  request: InviteFromVendorsRequest
  /** How many suppliers the request covers, when known (shown in the description). */
  count?: number | null
}>()
const emit = defineEmits<{ invited: [competitionId: string] }>()
const open = defineModel<boolean>('open', { default: false })

const { t } = useI18n()
const toast = useToast()
const { message } = useErrorMessage()

const competitions = ref<IssuerCompetitionListItem[]>([])
const loading = ref(false)
const loadError = ref<string | null>(null)
const selectedId = ref<string | null>(null)
const busy = ref(false)
const error = ref<string | null>(null)

async function load(): Promise<void> {
  loading.value = true
  loadError.value = null
  try {
    const page = await listIssuerCompetitions({ status: ['draft', 'scheduled', 'live'], sort: '-updated_at', per_page: 50 })
    competitions.value = page.items
    selectedId.value = page.items[0]?.id ?? null
  }
  catch (cause) {
    loadError.value = message(cause)
  }
  finally {
    loading.value = false
  }
}

watch(open, (value) => {
  if (!value) return
  error.value = null
  void load()
}, { immediate: true })

const options = computed(() => competitions.value.map(item => ({
  value: item.id,
  label: `${item.title} · ${t(`competitions.status.${item.status}`)}`,
})))

async function confirm(): Promise<void> {
  const id = selectedId.value
  if (!id || busy.value) return
  busy.value = true
  error.value = null
  try {
    const result = await inviteFromVendors(id, props.request)
    open.value = false
    toast.success(t('vendors.invite.result', { created: result.created, skipped: result.skipped.length }), {
      title: t('vendors.invite.done_title'),
    })
    emit('invited', id)
  }
  catch (cause) {
    error.value = message(cause)
  }
  finally {
    busy.value = false
  }
}
</script>

<template>
  <UiConfirmDialog
    v-model:open="open"
    :title="t('vendors.invite.title')"
    :description="count ? t('vendors.invite.description_count', { count }, count) : t('vendors.invite.description')"
    :confirm-label="t('vendors.invite.confirm')"
    :busy="busy"
    :confirm-disabled="!selectedId"
    :error="error"
    @confirm="confirm"
  >
    <div
      class="flex flex-col gap-4"
      data-testid="vendor-invite-dialog"
    >
      <UiSkeleton
        v-if="loading"
        class="h-11 w-full"
      />
      <UiAlert
        v-else-if="loadError"
        tone="danger"
      >
        {{ loadError }}
      </UiAlert>
      <template v-else-if="competitions.length > 0">
        <UiSelect
          v-model="selectedId"
          :options="options"
          :label="t('vendors.invite.competition_label')"
          required
        />
        <p class="flex items-start gap-2 text-sm text-fg-muted">
          <Send
            :size="16"
            class="mt-0.5 shrink-0"
            aria-hidden="true"
          />
          {{ t('vendors.invite.hint') }}
        </p>
      </template>
      <UiEmptyState
        v-else
        :title="t('vendors.invite.no_competitions')"
        compact
      >
        <UiButton
          to="/dashboard/competitions/new"
          size="sm"
        >
          {{ t('vendors.invite.create_competition') }}
        </UiButton>
      </UiEmptyState>
    </div>
  </UiConfirmDialog>
</template>
