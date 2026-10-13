<script setup lang="ts">
import { BarChart3, ChartLine, FileBarChart, Table2 } from '@lucide/vue'
import { fetchReportData } from '~/services/bidding'
import type { ReportData } from '~/types/api/bidding'
import type { IssuerCompetition } from '~/types/api/competitions'
import type { ChoiceOption } from '~/types/ui'

/**
 * W45 Result report · `/dashboard/competitions/{id}/report` (issuer, after the first close;
 * FEEDBACK_R1 §15.2): `GET …/report/data` in three views, «جدول الملخص», «رسم الأعمدة» and «الخط
 * الزمني», switched with a segmented control remembered on this device (`localStorage.bafo_report_view`).
 * The PDF button stays on the page. Before the close the server answers 409 `report_not_available`.
 */
const ctx = useCompetitionContext()
const { t } = useI18n()

const competition = computed(() => (ctx.competition.value?.viewer_role === 'issuer' ? ctx.competition.value as IssuerCompetition : null))
useSeoMeta({ title: () => t('competitions.report.title') })

function storage(): Storage | null {
  try {
    return import.meta.client ? window.localStorage : null
  }
  catch {
    return null
  }
}

const view = ref<ReportView>('summary')
onMounted(() => {
  view.value = readReportView(storage())
})
const viewModel = computed<ReportView | null>({
  get: () => view.value,
  set: (value) => {
    if (!value) return
    view.value = value
    writeReportView(storage(), value)
  },
})
const viewOptions = computed<ChoiceOption<ReportView>[]>(() => [
  { value: 'summary', label: t('competitions.report.views.summary'), icon: Table2 },
  { value: 'bars', label: t('competitions.report.views.bars'), icon: BarChart3 },
  { value: 'timeline', label: t('competitions.report.views.timeline'), icon: ChartLine },
])

const data = ref<ReportData | null>(null)
const loading = ref(false)
const loadError = ref<unknown>(null)
const notAvailable = ref(false)

async function load(): Promise<void> {
  const id = competition.value?.id
  if (!id) return
  loading.value = true
  loadError.value = null
  notAvailable.value = false
  try {
    data.value = await fetchReportData(id)
  }
  catch (error) {
    if (error instanceof ApiError && (error.code === 'report_not_available' || error.status === 409)) notAvailable.value = true
    else loadError.value = error
  }
  finally {
    loading.value = false
  }
}

watch(() => competition.value?.id, (id) => {
  if (id) void load()
}, { immediate: true })
</script>

<template>
  <div
    v-if="competition"
    class="flex flex-col gap-5"
    data-testid="report-page"
  >
    <div class="flex flex-wrap items-center justify-between gap-3">
      <UiSegmented
        v-model="viewModel"
        :options="viewOptions"
        :label="t('competitions.report.views.label')"
        name="report-view"
        size="sm"
      />
      <CompetitionsIssuerReportButton :competition-id="competition.id" />
    </div>

    <div
      v-if="loading && !data"
      class="flex flex-col gap-3"
      aria-busy="true"
      :aria-label="t('common.loading')"
    >
      <UiSkeleton class="h-24 w-full" />
      <UiSkeleton class="h-64 w-full" />
    </div>
    <UiCard
      v-else-if="notAvailable"
      padding="none"
    >
      <UiEmptyState
        :icon="FileBarChart"
        :title="t('competitions.report.not_available_title')"
        :description="t('competitions.report.not_available_body')"
      />
    </UiCard>
    <UiCard
      v-else-if="loadError && !data"
      padding="none"
    >
      <UiErrorState
        :error="loadError"
        @retry="load"
      />
    </UiCard>
    <UiCard v-else-if="data">
      <ReportSummary
        v-if="view === 'summary'"
        :data="data"
      />
      <ReportBarChart
        v-else-if="view === 'bars'"
        :data="data"
      />
      <ReportTimelineChart
        v-else
        :data="data"
      />
    </UiCard>
    <p class="text-xs text-fg-muted">
      {{ t('common.prices_exclude_vat') }}
    </p>
  </div>
</template>
