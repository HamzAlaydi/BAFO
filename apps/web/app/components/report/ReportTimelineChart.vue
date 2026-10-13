<script setup lang="ts">
import type { ReportData, ReportSeries } from '~/types/api/bidding'

/**
 * «الخط الزمني» (FEEDBACK_R1 §15.2): each participant's offers as a step-after line (an amount holds
 * until the next offer), time from the opening to the close on x (Riyadh ticks; it runs from the start
 * edge, so right to left in Arabic), the amount on y. The start price is a dashed reference line and
 * each extension a dashed vertical marker. Up to 8 series show at once in the fixed categorical order
 * (colour follows the participant, never its position among the visible lines); the legend toggles
 * any series. The best line is emphasised. Offer points are keyboard-focusable and show a tooltip.
 * Width from `ResizeObserver`; a `<figure>` with a caption and a `<details>` data table. No library.
 */
const props = defineProps<{ data: ReportData }>()
const { t } = useI18n()
const money = useMoney()
const date = useDate()
const locale = useAppLocale()

const root = useTemplateRef<HTMLElement>('root')
const { width: measured } = useElementSize(root)
const width = computed(() => Math.max(300, Math.round(measured.value || 640)))
const HEIGHT = 300
const PAD = { top: 16, bottom: 34, axis: 64, end: 16 }

const rtl = computed(() => locale.value === 'ar')
const ordered = computed(() => seriesInRankOrder(props.data.series, props.data.final_ranking))
const bestIds = computed(() => new Set(props.data.final_ranking.filter(row => row.is_best).map(row => row.participant_id)))
const names = computed(() => new Map(props.data.final_ranking.map(row => [row.participant_id, row.organization.name])))

/** Colour slot per participant from the full ordered list (stable when series are hidden). */
const slot = computed(() => new Map(ordered.value.map((series, index) => [series.participant_id, index])))
const hidden = ref<Set<string>>(new Set())
watch(ordered, (list) => {
  hidden.value = new Set(list.slice(TIMELINE_MAX_VISIBLE).map(series => series.participant_id))
}, { immediate: true })

function toggle(id: string): void {
  const next = new Set(hidden.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  hidden.value = next
}

const visible = computed(() => ordered.value.filter(series => !hidden.value.has(series.participant_id)))

const startMs = computed(() => {
  const opened = props.data.opened_at ? Date.parse(props.data.opened_at) : Number.NaN
  if (Number.isFinite(opened)) return opened
  const first = Math.min(...props.data.series.flatMap(series => series.points.map(point => Date.parse(point.t))))
  return Number.isFinite(first) ? first : Date.now()
})
const endMs = computed(() => {
  const closed = props.data.closed_at ? Date.parse(props.data.closed_at) : Number.NaN
  if (Number.isFinite(closed) && closed > startMs.value) return closed
  const last = Math.max(...props.data.series.flatMap(series => series.points.map(point => Date.parse(point.t))))
  return Number.isFinite(last) && last > startMs.value ? last : startMs.value + 60_000
})

const plot = computed(() => {
  const left = rtl.value ? PAD.end : PAD.axis
  const right = width.value - (rtl.value ? PAD.axis : PAD.end)
  return { left, right, top: PAD.top, bottom: HEIGHT - PAD.bottom }
})

const yDomain = computed(() => {
  const extent = amountExtent(props.data.series, props.data.start_price_minor)
  return niceTicks((extent?.min ?? 0) / 100, (extent?.max ?? 1) / 100, 4)
})

const x = computed(() => (rtl.value
  ? linearScale(startMs.value, endMs.value, plot.value.right, plot.value.left)
  : linearScale(startMs.value, endMs.value, plot.value.left, plot.value.right)))
const y = computed(() => {
  const scale = linearScale(yDomain.value.min, yDomain.value.max, plot.value.bottom, plot.value.top)
  return (amountMinor: number) => scale(amountMinor / 100)
})

const lines = computed(() => visible.value.map((series) => {
  const index = slot.value.get(series.participant_id) ?? 0
  const points = stepAfterPoints(series.points, startMs.value, endMs.value)
  return {
    series,
    color: chartColor(index),
    best: bestIds.value.has(series.participant_id),
    points: polylinePoints(points, x.value, y.value),
    last: points.at(-1) ?? null,
  }
}))

/** Focusable offer points: every point while the chart is small, else only best-improving offers. */
const totalPoints = computed(() => visible.value.reduce((sum, series) => sum + series.points.length, 0))
const dots = computed(() => lines.value.flatMap(line => line.series.points
  .filter(point => totalPoints.value <= 300 || point.improved_best)
  .map((point, index) => ({
    key: `${line.series.participant_id}-${index}-${point.t}`,
    cx: x.value(Math.min(Math.max(Date.parse(point.t), startMs.value), endMs.value)),
    cy: y.value(point.amount_minor),
    color: line.color,
    series: line.series,
    point,
  }))))

/**
 * Extension markers inside the plotted window only: an extension made while the competition was
 * still scheduled happened before the opening, so it has no place on the offers timeline (drawing it
 * would put a line outside the chart, past its start edge).
 */
const extensionMarks = computed(() => props.data.extensions
  .map(extension => ({ key: extension.at, ms: Date.parse(extension.at) }))
  .filter(mark => Number.isFinite(mark.ms) && mark.ms >= startMs.value && mark.ms <= endMs.value))

const xTicks = computed(() => timeTicks(startMs.value, endMs.value, width.value < 480 ? 2 : 4))
const compact = (riyals: number) => new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 1 }).format(riyals)

const active = ref<string | null>(null)
const activeDot = computed(() => dots.value.find(dot => dot.key === active.value) ?? null)

function label(series: ReportSeries): string {
  return `${t('offers.participant_alias', { number: series.alias_no })} · ${names.value.get(series.participant_id) ?? ''}`
}

function dotLabel(dot: { series: ReportSeries, point: { t: string, amount_minor: number, improved_best: boolean } }): string {
  return t('competitions.report.timeline.point_label', {
    who: label(dot.series),
    time: date.formatDateTime(dot.point.t),
    amount: money.format(dot.point.amount_minor),
  })
}
</script>

<template>
  <figure
    class="flex flex-col gap-4"
    data-testid="report-timeline"
  >
    <figcaption class="flex flex-wrap items-baseline justify-between gap-2">
      <span class="font-bold text-fg">{{ t('competitions.report.timeline.title') }}</span>
      <span class="text-xs text-fg-muted">{{ t('competitions.report.timeline.subtitle') }} · {{ t('competitions.report.axis_unit', { currency: money.currency.value }) }}</span>
    </figcaption>

    <UiEmptyState
      v-if="data.series.length === 0"
      :title="t('competitions.report.empty')"
      compact
    />

    <template v-else>
      <ul
        class="flex flex-wrap gap-2"
        :aria-label="t('competitions.report.timeline.legend')"
      >
        <li
          v-for="series in ordered"
          :key="series.participant_id"
        >
          <button
            type="button"
            class="inline-flex min-h-9 items-center gap-2 rounded-full border px-3 text-xs font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
            :class="hidden.has(series.participant_id) ? 'border-line bg-surface text-fg-muted' : 'border-line-strong/40 bg-surface-muted text-fg'"
            :aria-pressed="hidden.has(series.participant_id) ? 'false' : 'true'"
            data-testid="timeline-legend-item"
            @click="toggle(series.participant_id)"
          >
            <span
              class="h-0.5 w-4 rounded-full"
              :style="{ backgroundColor: chartColor(slot.get(series.participant_id) ?? 0), opacity: hidden.has(series.participant_id) ? 0.35 : 1 }"
              aria-hidden="true"
            />
            {{ label(series) }}
            <AppBrandChevron
              v-if="bestIds.has(series.participant_id)"
              :shape="data.direction === 'tender' ? 'down' : 'up'"
              tone="green"
              size-class="size-3"
              :label="t('offers.price_chevron.best')"
            />
          </button>
        </li>
      </ul>

      <div
        ref="root"
        class="relative w-full"
      >
        <!-- Coordinates are physical (the time axis is mirrored in Arabic by the scale), so the SVG's
             text anchors are kept LTR; Arabic labels still shape correctly inside each run. -->
        <svg
          :width="width"
          :height="HEIGHT"
          :viewBox="`0 0 ${width} ${HEIGHT}`"
          class="block max-w-full overflow-visible"
          direction="ltr"
          role="img"
          :aria-label="t('competitions.report.timeline.aria')"
        >
          <!-- Hairline grid and y-axis labels (Latin digits, compact SAR). -->
          <g aria-hidden="true">
            <template
              v-for="tick in yDomain.ticks"
              :key="`y-${tick}`"
            >
              <line
                :x1="plot.left"
                :x2="plot.right"
                :y1="y(tick * 100)"
                :y2="y(tick * 100)"
                stroke="var(--bafo-chart-grid)"
                stroke-width="1"
              />
              <text
                :x="rtl ? plot.right + 8 : plot.left - 8"
                :y="y(tick * 100)"
                :text-anchor="rtl ? 'start' : 'end'"
                dominant-baseline="middle"
                class="fill-fg-muted text-[11px] tabular-nums"
              >{{ compact(tick) }}</text>
            </template>
            <template
              v-for="tick in xTicks"
              :key="`x-${tick}`"
            >
              <text
                :x="x(tick)"
                :y="HEIGHT - 10"
                text-anchor="middle"
                class="fill-fg-muted text-[11px]"
              >{{ date.formatTime(new Date(tick).toISOString()) }}</text>
            </template>
          </g>

          <!-- Start price reference (dashed) and extension markers (dashed verticals). -->
          <g
            v-if="data.start_price_minor !== null"
            aria-hidden="true"
          >
            <line
              :x1="plot.left"
              :x2="plot.right"
              :y1="y(data.start_price_minor)"
              :y2="y(data.start_price_minor)"
              stroke="var(--bafo-fg-muted)"
              stroke-width="1"
              stroke-dasharray="4 4"
              data-testid="timeline-start-price"
            />
            <text
              :x="rtl ? plot.left + 4 : plot.right - 4"
              :y="y(data.start_price_minor) - 6"
              :text-anchor="rtl ? 'start' : 'end'"
              class="fill-fg-muted text-[11px]"
            >{{ t(`competitions.report.timeline.start_price.${data.direction}`) }}</text>
          </g>
          <line
            v-for="mark in extensionMarks"
            :key="mark.key"
            :x1="x(mark.ms)"
            :x2="x(mark.ms)"
            :y1="plot.top"
            :y2="plot.bottom"
            stroke="var(--bafo-fg-subtle)"
            stroke-width="1"
            stroke-dasharray="3 4"
            aria-hidden="true"
            data-testid="timeline-extension"
          />

          <!-- Series: 2 px lines, the best emphasised at 3 px; end dots with a surface ring. -->
          <g
            v-for="line in lines"
            :key="line.series.participant_id"
            :data-best="line.best ? 'true' : 'false'"
            data-testid="timeline-series"
          >
            <polyline
              :points="line.points"
              fill="none"
              :stroke="line.color"
              :stroke-width="line.best ? 3 : 2"
              stroke-linejoin="round"
              stroke-linecap="round"
              :opacity="line.best ? 1 : 0.85"
            />
            <circle
              v-if="line.last"
              :cx="x(line.last.t)"
              :cy="y(line.last.amount)"
              r="4.5"
              :fill="line.color"
              stroke="var(--bafo-surface)"
              stroke-width="2"
              aria-hidden="true"
            />
          </g>

          <circle
            v-for="dot in dots"
            :key="dot.key"
            :cx="dot.cx"
            :cy="dot.cy"
            :r="active === dot.key ? 6 : 4"
            :fill="dot.color"
            stroke="var(--bafo-surface)"
            stroke-width="2"
            tabindex="0"
            role="img"
            class="cursor-pointer outline-none focus-visible:stroke-[var(--bafo-ring)]"
            :aria-label="dotLabel(dot)"
            @mouseenter="active = dot.key"
            @mouseleave="active = null"
            @focus="active = dot.key"
            @blur="active = null"
          />
        </svg>

        <div
          v-if="activeDot"
          class="pointer-events-none absolute z-10 w-56 rounded-md border border-line bg-surface p-3 text-xs shadow-lg"
          :style="{ left: `${Math.min(Math.max(activeDot.cx - 112, 0), width - 224)}px`, top: `${Math.max(activeDot.cy - 84, 0)}px` }"
          role="tooltip"
        >
          <p class="font-bold text-fg">
            {{ label(activeDot.series) }}
          </p>
          <p class="mt-1 text-fg-muted">
            <UiDateTime
              :value="activeDot.point.t"
              format="deadline"
            />
          </p>
          <p class="mt-1 text-fg">
            <UiAmount :minor="activeDot.point.amount_minor" />
            <span
              v-if="activeDot.point.improved_best"
              class="ms-1 text-fg-muted"
            >· {{ t('live.console.blind.improved') }}</span>
          </p>
        </div>
      </div>

      <p
        v-if="data.truncated"
        class="text-xs text-fg-muted"
      >
        {{ t('competitions.report.timeline.truncated') }}
      </p>
    </template>

    <details class="text-sm">
      <summary class="cursor-pointer font-semibold text-link">
        {{ t('competitions.report.show_data') }}
      </summary>
      <table class="mt-2 w-full text-start text-sm">
        <caption class="sr-only">
          {{ t('competitions.report.timeline.title') }}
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
              class="py-1 text-start font-semibold"
            >
              {{ t('competitions.report.timeline.time') }}
            </th>
            <th
              scope="col"
              class="py-1 text-end font-semibold"
            >
              {{ t('competitions.report.timeline.amount') }}
            </th>
          </tr>
        </thead>
        <tbody>
          <template
            v-for="series in ordered"
            :key="series.participant_id"
          >
            <tr
              v-for="(point, index) in series.points"
              :key="`${series.participant_id}-${index}`"
              class="border-b border-line"
            >
              <td class="py-1">
                {{ label(series) }}
              </td>
              <td class="py-1">
                <UiDateTime
                  :value="point.t"
                  format="datetime"
                />
              </td>
              <td class="py-1 text-end">
                <UiAmount :minor="point.amount_minor" />
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </details>
  </figure>
</template>
