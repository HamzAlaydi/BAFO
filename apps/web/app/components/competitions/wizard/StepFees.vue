<script setup lang="ts">
import { fetchSponsorship, fetchSponsorshipQuote, updateSponsorship } from '~/services/billing'
import { listInvitations, updateInvitation } from '~/services/competitions'
import type { Sponsorship, SponsorshipMode, SponsorshipQuote } from '~/types/api/billing'
import type { Invitation, IssuerCompetition } from '~/types/api/competitions'
import type { TableColumn } from '~/types/ui'

/**
 * «تغطية رسوم المشاركة» in wizard step 4 (SCREENS W15 `fees`, R4, ARCHITECTURE §13.5, FEEDBACK_R1 §14),
 * shown only when the organisation and the platform allow covering fees (S10):
 *
 * - core: one switch «تغطية رسوم المشاركة للمدعوين» (`PUT …/sponsorship {mode: all | none}`) with the
 *   pass price; with `advanced_rules` the three modes (none, all, selected) and the optional cap
 *   (1–200), as before;
 * - the server quote per invitation (coverage and reason), with a switch per row in `selected` mode
 *   (`PATCH …/invitations/{id} {sponsored}`);
 * - a coupon or voucher (with the `coupons` flag, or when the organisation holds an active voucher,
 *   D-R1-16), and the order summary (passes to buy × unit price, discount, VAT, total).
 *
 * Money is only ever the server's quote; controls show the server state (no optimistic toggles).
 * Payment happens at publish (step 5, **Pay and publish**).
 */
const props = defineProps<{ competition: IssuerCompetition }>()
const emit = defineEmits<{ changed: [] }>()

const { t } = useI18n()
const editor = useCompetitionEditorStore()
const features = useFeatures()
const money = useMoney()
const { message } = useErrorMessage()
const couponVisible = useCouponFieldVisible()
/** The three modes and the cap need `advanced_rules`; core has the single switch (FEEDBACK_R1 §14). */
const advanced = computed(() => features.enabled('advanced_rules'))

const sponsorship = ref<Sponsorship | null>(null)
const quote = ref<SponsorshipQuote | null>(null)
const invitations = ref<Invitation[]>([])
const loading = ref(true)
const loadError = ref<unknown>(null)
const busy = ref(false)
const error = ref<string | null>(null)
const cap = ref<number | null>(null)
const rowBusy = ref<string | null>(null)

/**
 * The quote and the invitations together: the rows come from the quote and each row's switch from
 * the invitations, so both must include invitees added on this page after the section loaded
 * (otherwise their switch never shows the saved state).
 */
async function loadQuote(): Promise<void> {
  const [nextQuote, list] = await Promise.all([
    fetchSponsorshipQuote(props.competition.id, editor.couponCode),
    listInvitations(props.competition.id),
  ])
  quote.value = nextQuote
  invitations.value = list.invitations
}

async function load(): Promise<void> {
  loadError.value = null
  try {
    const [current] = await Promise.all([fetchSponsorship(props.competition.id), loadQuote()])
    sponsorship.value = current
    cap.value = current.max_passes
  }
  catch (cause) {
    loadError.value = cause
  }
  finally {
    loading.value = false
  }
}

onMounted(load)

// The page reloads the competition after invitees are added or removed above this section.
watch(() => props.competition, async () => {
  if (loading.value || !sponsorship.value) return
  try {
    await loadQuote()
  }
  catch (cause) {
    error.value = message(cause)
  }
})

watch(() => editor.couponCode, async () => {
  try {
    await loadQuote()
  }
  catch (cause) {
    error.value = message(cause)
  }
})

const modeOptions = computed(() => (['none', 'all', 'selected'] as const).map(value => ({
  value,
  title: t(`sponsorship.mode.${value}.title`),
  description: t(`sponsorship.mode.${value}.description`),
})))

async function save(mode: SponsorshipMode, maxPasses: number | null): Promise<void> {
  busy.value = true
  error.value = null
  try {
    sponsorship.value = await updateSponsorship(props.competition.id, { mode, max_passes: mode === 'none' ? null : maxPasses })
    cap.value = sponsorship.value.max_passes
    await loadQuote()
    emit('changed')
  }
  catch (cause) {
    error.value = message(cause)
  }
  finally {
    busy.value = false
  }
}

/** Controlled by the server state: the cards change only after the `PUT` succeeds. */
const mode = computed<SponsorshipMode | null>({
  get: () => sponsorship.value?.mode ?? null,
  set: (value) => {
    if (value && value !== sponsorship.value?.mode && !busy.value) void save(value, cap.value)
  },
})

/** Core switch: on = cover every invitee without a plan (`all`), off = `none`. */
const coverAll = computed<boolean>({
  get: () => (sponsorship.value?.mode ?? 'none') !== 'none',
  set: (value) => {
    if (busy.value) return
    const next: SponsorshipMode = value ? 'all' : 'none'
    if (next !== sponsorship.value?.mode) void save(next, null)
  },
})
const coverHint = computed(() => (sponsorship.value
  ? t('sponsorship.fees.cover_switch_hint', { price: money.format(sponsorship.value.unit_price_minor) })
  : ''))

const capError = computed(() => (cap.value !== null && (cap.value < 1 || cap.value > 200) ? t('sponsorship.fees.cap_range', { min: 1, max: 200 }) : null))
const capDirty = computed(() => (sponsorship.value?.max_passes ?? null) !== cap.value)

async function toggleRow(invitationId: string, sponsored: boolean): Promise<void> {
  rowBusy.value = invitationId
  error.value = null
  try {
    const updated = await updateInvitation(props.competition.id, invitationId, { sponsored })
    invitations.value = invitations.value.some(item => item.id === updated.id)
      ? invitations.value.map(item => (item.id === updated.id ? updated : item))
      : [...invitations.value, updated]
    await loadQuote()
    emit('changed')
  }
  catch (cause) {
    error.value = message(cause)
  }
  finally {
    rowBusy.value = null
  }
}

const requested = (invitationId: string | null) => invitations.value.find(item => item.id === invitationId)?.sponsored_requested ?? false

const columns = computed<TableColumn[]>(() => {
  const list: TableColumn[] = [
    { key: 'invitee', label: t('invitations.issuer.table.invitee'), primary: true },
    { key: 'coverage', label: t('invitations.issuer.table.coverage') },
    { key: 'reason', label: t('sponsorship.fees.reason_label') },
  ]
  if (sponsorship.value?.mode === 'selected') list.push({ key: 'cover', label: t('invitations.issuer.picker.cover_fees'), align: 'end' })
  return list
})

type QuoteLine = SponsorshipQuote['lines'][number]
const asLine = (row: unknown) => row as QuoteLine
</script>

<template>
  <div class="flex flex-col gap-6">
    <div
      v-if="loading"
      class="flex flex-col gap-3"
    >
      <UiSkeleton class="h-24 w-full" />
      <UiSkeleton class="h-40 w-full" />
    </div>
    <UiCard
      v-else-if="loadError"
      padding="none"
    >
      <UiErrorState
        :error="loadError"
        @retry="load"
      />
    </UiCard>
    <template v-else-if="sponsorship">
      <UiAlert
        v-if="!sponsorship.enabled"
        tone="warning"
      >
        {{ t('errors.sponsorship_not_enabled') }}
      </UiAlert>

      <template v-if="advanced">
        <CompetitionsWizardChoiceCards
          v-model="mode"
          :options="modeOptions"
          :legend="t('sponsorship.fees.mode_legend')"
          :columns="3"
          :disabled="busy || !sponsorship.enabled"
        />

        <p class="-mt-4 text-sm text-fg-muted">
          {{ t('sponsorship.fees.unit_price') }}
          <UiAmount
            :minor="sponsorship.unit_price_minor"
            class="font-semibold text-fg"
          />
          · {{ t('common.prices_exclude_vat') }}
        </p>
      </template>
      <UiCard
        v-else
        padding="sm"
        data-testid="cover-fees-card"
      >
        <UiSwitch
          v-model="coverAll"
          :label="t('sponsorship.fees.cover_switch')"
          :description="coverHint"
          :disabled="busy || !sponsorship.enabled"
        />
        <p
          v-if="sponsorship.mode === 'selected'"
          class="mt-3 text-sm text-fg-muted"
        >
          {{ t('sponsorship.fees.selected_kept') }}
        </p>
      </UiCard>

      <div
        v-if="advanced && sponsorship.mode !== 'none'"
        class="flex flex-wrap items-end gap-3"
      >
        <div class="w-full max-w-xs">
          <CompetitionsWizardNumberField
            v-model="cap"
            :label="t('sponsorship.fees.cap_label')"
            :hint="t('sponsorship.fees.cap_hint')"
            :error="capError"
            :disabled="busy"
          />
        </div>
        <UiButton
          variant="secondary"
          :loading="busy"
          :disabled="!capDirty || Boolean(capError)"
          @click="save(sponsorship.mode, cap)"
        >
          {{ t('sponsorship.fees.cap_apply') }}
        </UiButton>
      </div>

      <UiAlert
        v-if="error"
        tone="danger"
      >
        {{ error }}
      </UiAlert>

      <template v-if="sponsorship.mode !== 'none' && quote">
        <UiTable
          :columns="columns"
          :rows="quote.lines"
          :row-key="row => row.invitation_id ?? row.email"
          :caption="t('sponsorship.fees.table_caption')"
          :empty-title="t('sponsorship.fees.no_invitations')"
        >
          <template #cell-invitee="{ row }">
            <span class="flex min-w-0 flex-col">
              <bdi class="truncate font-semibold text-fg">{{ asLine(row).email }}</bdi>
              <span
                v-if="asLine(row).organization_name"
                class="text-xs text-fg-muted"
              >{{ asLine(row).organization_name }}</span>
            </span>
          </template>
          <template #cell-coverage="{ row }">
            <CompetitionsIssuerCoverageChip :coverage="asLine(row).coverage" />
          </template>
          <template #cell-reason="{ row }">
            {{ asLine(row).reason ? t(`sponsorship.fees.reasons.${asLine(row).reason}`) : '—' }}
          </template>
          <template #cell-cover="{ row }">
            <UiSwitch
              v-if="asLine(row).invitation_id"
              :model-value="requested(asLine(row).invitation_id)"
              :label="t('invitations.issuer.picker.cover_fees')"
              :disabled="rowBusy !== null"
              @update:model-value="value => toggleRow(asLine(row).invitation_id ?? '', value)"
            />
          </template>
        </UiTable>

        <div class="grid gap-6 md:grid-cols-2">
          <UiCard
            v-if="couponVisible"
            :title="t('sponsorship.fees.coupon.title')"
            padding="sm"
          >
            <BillingCouponField
              v-model:code="editor.couponCode"
              :context="{ purpose: 'sponsorship', competition_id: competition.id }"
            />
          </UiCard>
          <UiCard
            :title="t('sponsorship.fees.summary.title')"
            padding="sm"
          >
            <CompetitionsIssuerQuoteSummary :quote="quote" />
            <p
              v-if="quote.passes_to_buy === 0"
              class="mt-3 text-sm text-fg-muted"
            >
              {{ t('sponsorship.fees.nothing_to_buy') }}
            </p>
          </UiCard>
        </div>
      </template>

      <p class="rounded-md bg-surface-muted p-4 text-sm text-fg-muted">
        {{ t('sponsorship.fees.policy') }}
      </p>
    </template>
  </div>
</template>
