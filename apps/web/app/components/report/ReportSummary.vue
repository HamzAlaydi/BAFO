<script setup lang="ts">
import type { ReportData, ReportRankingRow } from '~/types/api/bidding'
import type { TableColumn } from '~/types/ui'

/**
 * «جدول الملخص» (FEEDBACK_R1 §15.2): the summary tiles (offers, participants with offers, joined,
 * improvement against the start price, best-offer improvements, extensions), then the final ranking:
 * rank, name and alias, final amount with the logo chevron, first amount, improvement %, offers and
 * when the final amount was reached (Riyadh time). Everything comes from `GET …/report/data`.
 */
const props = defineProps<{ data: ReportData }>()
const { t } = useI18n()

const tiles = computed(() => {
  const s = props.data.summary
  return [
    { key: 'offers', value: String(s.offers_count) },
    { key: 'with_offers', value: String(s.participants_with_offers) },
    { key: 'joined', value: String(s.participants_joined) },
    { key: 'improvement', value: s.improvement_vs_start_bps !== null ? formatBpsPercent(s.improvement_vs_start_bps, { signed: true }) : '—' },
    { key: 'best_improvements', value: String(s.best_improvements_count) },
    { key: 'extensions', value: String(s.extension_count) },
  ]
})

const columns = computed<TableColumn[]>(() => [
  { key: 'rank', label: t('competitions.report.table.rank'), numeric: true },
  { key: 'participant', label: t('competitions.report.table.participant'), primary: true, class: 'min-w-44' },
  { key: 'amount', label: t('competitions.report.table.final_amount'), numeric: true },
  { key: 'first', label: t('competitions.report.table.first_amount'), numeric: true },
  { key: 'change', label: t('competitions.report.table.improvement'), numeric: true },
  { key: 'offers', label: t('competitions.report.table.offers'), numeric: true },
  { key: 'reached', label: t('competitions.report.table.reached_at') },
])

const row = (value: unknown) => value as ReportRankingRow
</script>

<template>
  <div
    class="flex flex-col gap-5"
    data-testid="report-summary"
  >
    <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-6">
      <div
        v-for="tile in tiles"
        :key="tile.key"
        class="rounded-lg border border-line bg-surface p-4"
      >
        <dt class="text-xs text-fg-muted">
          {{ t(`competitions.report.summary.${tile.key}`) }}
        </dt>
        <dd class="mt-1 text-xl font-semibold text-fg">
          <bdi class="tabular-nums">{{ tile.value }}</bdi>
        </dd>
      </div>
    </dl>

    <UiTable
      :columns="columns"
      :rows="data.final_ranking"
      row-key="participant_id"
      :caption="t('competitions.report.table.caption')"
      stack-below="lg"
      :empty-title="t('competitions.report.empty')"
    >
      <template #cell-rank="{ row: r }">
        <span class="tabular-nums">{{ row(r).rank ?? '—' }}</span>
      </template>
      <template #cell-participant="{ row: r }">
        <span class="flex min-w-0 flex-col">
          <span class="flex flex-wrap items-center gap-2 font-semibold text-fg">
            {{ row(r).organization.name }}
            <UiBadge
              v-if="row(r).awarded"
              tone="primary"
              size="sm"
            >
              {{ t('competitions.report.awarded') }}
            </UiBadge>
          </span>
          <span class="text-xs text-fg-muted">{{ t('offers.participant_alias', { number: row(r).alias_no }) }}</span>
        </span>
      </template>
      <template #cell-amount="{ row: r }">
        <span
          v-if="row(r).amount_minor !== null"
          class="inline-flex items-center gap-1.5"
        >
          <CompetitionsPriceChevron
            :direction="data.direction"
            :is-best="row(r).is_best"
            size="sm"
          />
          <UiAmount :minor="row(r).amount_minor" />
        </span>
        <span v-else>—</span>
      </template>
      <template #cell-first="{ row: r }">
        <UiAmount
          v-if="row(r).first_amount_minor !== null"
          :minor="row(r).first_amount_minor"
        />
        <span v-else>—</span>
      </template>
      <template #cell-change="{ row: r }">
        <bdi
          v-if="row(r).change_ratio_bps !== null"
          class="tabular-nums"
        >{{ formatBpsPercent(row(r).change_ratio_bps ?? 0, { signed: true }) }}</bdi>
        <span v-else>—</span>
      </template>
      <template #cell-offers="{ row: r }">
        <span class="tabular-nums">{{ row(r).offers_count }}</span>
      </template>
      <template #cell-reached="{ row: r }">
        <UiDateTime
          v-if="row(r).reached_at"
          :value="row(r).reached_at"
          format="datetime"
        />
        <span v-else>—</span>
      </template>
    </UiTable>
  </div>
</template>
