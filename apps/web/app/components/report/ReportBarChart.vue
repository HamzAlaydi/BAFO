<script setup lang="ts">
import type { ReportData, ReportRankingRow } from '~/types/api/bidding'

/**
 * «رسم الأعمدة» (FEEDBACK_R1 §15.2): the final amounts as horizontal bars, best first (a tender
 * ascending, an auction descending). The best bar is brand green, the others neutral grey, each row
 * with the logo chevron; bars grow from the start edge (right in Arabic) with a square baseline and a
 * 4 px rounded end, ≤ 24 px thick. Values sit at the bar tip in `<bdi>` with tabular figures; the axis
 * is in SAR with hairline gridlines. Each bar is focusable and shows its details on hover or focus.
 * A `<figure>` with a caption and a `<details>` data table as the text alternative. No chart library.
 */
const props = defineProps<{ data: ReportData }>()
const { t } = useI18n()
const money = useMoney()

/** Room after the longest bar for its value label. */
const LABEL_ROOM = '7.5rem'

const rows = computed(() => bestFirst(props.data.final_ranking.filter(row => row.amount_minor !== null), props.data.direction))
const scale = computed(() => barTicks(Math.max(0, ...rows.value.map(row => row.amount_minor ?? 0)) / 100, 4))

function fraction(row: ReportRankingRow): number {
  const max = scale.value.max
  return max > 0 ? Math.max(0, (row.amount_minor ?? 0) / 100 / max) : 0
}

const barLength = (f: number) => `calc((100% - ${LABEL_ROOM}) * ${f.toFixed(4)})`
const tickLabel = (riyals: number) => new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 1 }).format(riyals)

const active = ref<string | null>(null)

function describe(row: ReportRankingRow): string {
  const amount = row.amount_minor !== null ? money.format(row.amount_minor) : '—'
  const best = row.is_best ? t('offers.price_chevron.best') : t('offers.price_chevron.other')
  return t('competitions.report.bars.bar_label', { alias: row.alias_no, name: row.organization.name, amount, best })
}
</script>

<template>
  <figure
    class="flex flex-col gap-4"
    data-testid="report-bars"
  >
    <figcaption class="flex flex-wrap items-baseline justify-between gap-2">
      <span class="font-bold text-fg">{{ t('competitions.report.bars.title') }}</span>
      <span class="text-xs text-fg-muted">{{ t(`competitions.report.bars.order.${data.direction}`) }} · {{ t('competitions.report.axis_unit', { currency: money.currency.value }) }}</span>
    </figcaption>

    <UiEmptyState
      v-if="rows.length === 0"
      :title="t('competitions.report.empty')"
      compact
    />

    <div
      v-else
      class="grid grid-cols-[minmax(6rem,11rem)_minmax(0,1fr)] gap-x-3 sm:grid-cols-[minmax(8rem,14rem)_minmax(0,1fr)]"
    >
      <template
        v-for="row in rows"
        :key="row.participant_id"
      >
        <div class="flex min-h-11 min-w-0 items-center gap-1.5 py-1 text-sm">
          <CompetitionsPriceChevron
            :direction="data.direction"
            :is-best="row.is_best"
            size="sm"
          />
          <span class="flex min-w-0 flex-col leading-tight">
            <span class="truncate font-semibold text-fg">{{ row.organization.name }}</span>
            <span class="text-xs text-fg-muted">{{ t('offers.participant_alias', { number: row.alias_no }) }}</span>
          </span>
        </div>
        <div class="relative min-h-11">
          <!-- Hairline gridlines at the ticks (recessive, behind the bars). -->
          <span
            v-for="tick in scale.ticks"
            :key="tick"
            class="absolute inset-y-0 w-px bg-[var(--bafo-chart-grid)]"
            :style="{ insetInlineStart: barLength(scale.max > 0 ? tick / scale.max : 0) }"
            aria-hidden="true"
          />
          <button
            type="button"
            class="absolute top-1/2 h-5 -translate-y-1/2 rounded-e-[4px] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring sm:h-6"
            :style="{ insetInlineStart: 0, width: barLength(fraction(row)), minWidth: '2px', backgroundColor: row.is_best ? 'var(--bafo-chevron-green)' : 'var(--bafo-chart-muted)' }"
            :aria-label="describe(row)"
            data-testid="report-bar"
            :data-best="row.is_best ? 'true' : 'false'"
            @mouseenter="active = row.participant_id"
            @mouseleave="active = null"
            @focus="active = row.participant_id"
            @blur="active = null"
          />
          <!-- The wrapper keeps the page direction (a <bdi> takes its own), so inset-inline-start follows RTL. -->
          <span
            class="pointer-events-none absolute top-1/2 -translate-y-1/2 ps-2 text-sm font-semibold whitespace-nowrap text-fg"
            :style="{ insetInlineStart: barLength(fraction(row)) }"
          ><bdi class="tabular-nums">{{ row.amount_minor !== null ? money.formatAmount(row.amount_minor) : '—' }}</bdi></span>
          <div
            v-if="active === row.participant_id"
            class="pointer-events-none absolute bottom-full z-10 mb-1 w-64 max-w-[80vw] rounded-md border border-line bg-surface p-3 text-xs shadow-lg"
            :style="{ insetInlineStart: `min(${barLength(fraction(row))}, calc(100% - 16rem))` }"
            role="tooltip"
          >
            <p class="font-bold text-fg">
              {{ row.organization.name }} · {{ t('offers.participant_alias', { number: row.alias_no }) }}
            </p>
            <dl class="mt-1 grid grid-cols-[auto_1fr] gap-x-3 gap-y-0.5 text-fg-muted">
              <dt>{{ t('competitions.report.table.final_amount') }}</dt>
              <dd class="text-end text-fg">
                <UiAmount :minor="row.amount_minor" />
              </dd>
              <dt>{{ t('competitions.report.table.first_amount') }}</dt>
              <dd class="text-end text-fg">
                <UiAmount :minor="row.first_amount_minor" />
              </dd>
              <dt>{{ t('competitions.report.table.offers') }}</dt>
              <dd class="text-end text-fg tabular-nums">
                {{ row.offers_count }}
              </dd>
            </dl>
          </div>
        </div>
      </template>
      <span aria-hidden="true" />
      <div
        class="relative h-6 text-xs text-fg-muted"
        aria-hidden="true"
      >
        <span
          v-for="tick in scale.ticks"
          :key="tick"
          class="absolute top-1 -translate-x-1/2 rtl:translate-x-1/2"
          :style="{ insetInlineStart: barLength(scale.max > 0 ? tick / scale.max : 0) }"
        ><bdi class="tabular-nums">{{ tickLabel(tick) }}</bdi></span>
      </div>
    </div>

    <details class="text-sm">
      <summary class="cursor-pointer font-semibold text-link">
        {{ t('competitions.report.show_data') }}
      </summary>
      <table class="mt-2 w-full text-start text-sm">
        <caption class="sr-only">
          {{ t('competitions.report.bars.title') }}
        </caption>
        <thead>
          <tr class="border-b border-line text-fg-muted">
            <th
              scope="col"
              class="py-1 text-start font-semibold"
            >
              {{ t('competitions.report.table.participant') }}
            </th>
            <th
              scope="col"
              class="py-1 text-end font-semibold"
            >
              {{ t('competitions.report.table.final_amount') }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in rows"
            :key="row.participant_id"
            class="border-b border-line"
          >
            <td class="py-1">
              {{ row.organization.name }} · {{ t('offers.participant_alias', { number: row.alias_no }) }}
            </td>
            <td class="py-1 text-end">
              <UiAmount :minor="row.amount_minor" />
            </td>
          </tr>
        </tbody>
      </table>
    </details>
  </figure>
</template>
