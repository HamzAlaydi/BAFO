/**
 * Result report charts (FEEDBACK_R1 §15.2, W45), as pure functions: ordering the final ranking best
 * first per direction, linear scales, clean axis ticks, step-after series and time ticks. The charts
 * are inline SVG with no charting library; these helpers carry all the arithmetic so it is tested.
 *
 * Nothing is ranked or judged here: `rank`, `is_best` and the amounts come from `GET …/report/data`.
 */
import type { ReportRankingRow, ReportSeries } from '~/types/api/bidding'
import type { Direction } from '~/types/api/competitions'

export type ReportView = 'summary' | 'bars' | 'timeline'
export const REPORT_VIEWS: readonly ReportView[] = ['summary', 'bars', 'timeline']
export const REPORT_VIEW_STORAGE_KEY = 'bafo_report_view'
/** The timeline shows up to 8 series at once (the categorical palette); the legend toggles the rest. */
export const TIMELINE_MAX_VISIBLE = 8

export function isReportView(value: unknown): value is ReportView {
  return typeof value === 'string' && (REPORT_VIEWS as readonly string[]).includes(value)
}

export function readReportView(storage: Pick<Storage, 'getItem'> | null | undefined): ReportView {
  try {
    const value = storage?.getItem(REPORT_VIEW_STORAGE_KEY)
    return isReportView(value) ? value : 'summary'
  }
  catch {
    return 'summary'
  }
}

export function writeReportView(storage: Pick<Storage, 'setItem'> | null | undefined, view: ReportView): void {
  try {
    storage?.setItem(REPORT_VIEW_STORAGE_KEY, view)
  }
  catch {
    // Storage blocked: the choice lasts for this page only.
  }
}

/**
 * Bars best first (§15.2): a tender ascending by amount, an auction descending; rows without an amount
 * last. The server's rank breaks ties (an earlier offer ranks first at an equal amount).
 */
export function bestFirst<T extends Pick<ReportRankingRow, 'amount_minor' | 'rank'>>(rows: readonly T[], direction: Direction): T[] {
  const sign = direction === 'tender' ? 1 : -1
  return [...rows].sort((a, b) => {
    if (a.amount_minor === null || b.amount_minor === null) {
      if (a.amount_minor === b.amount_minor) return (a.rank ?? Infinity) - (b.rank ?? Infinity)
      return a.amount_minor === null ? 1 : -1
    }
    if (a.amount_minor !== b.amount_minor) return sign * (a.amount_minor - b.amount_minor)
    return (a.rank ?? Infinity) - (b.rank ?? Infinity)
  })
}

/** A linear map from `[d0, d1]` to `[r0, r1]`; a zero-width domain maps to the middle of the range. */
export function linearScale(d0: number, d1: number, r0: number, r1: number): (value: number) => number {
  if (d1 === d0) return () => (r0 + r1) / 2
  const k = (r1 - r0) / (d1 - d0)
  return (value: number) => r0 + (value - d0) * k
}

/** A clean step (1, 2, 2.5 or 5 × 10^n) for about `count` intervals over `span`. */
export function niceStep(span: number, count = 5): number {
  if (!(span > 0) || !Number.isFinite(span)) return 1
  const raw = span / Math.max(1, count)
  const power = 10 ** Math.floor(Math.log10(raw))
  const fraction = raw / power
  const nice = fraction <= 1 ? 1 : fraction <= 2 ? 2 : fraction <= 2.5 ? 2.5 : fraction <= 5 ? 5 : 10
  return nice * power
}

/** Clean ticks covering `[min, max]` (the domain is widened to the outer ticks). */
export function niceTicks(min: number, max: number, count = 5): { ticks: number[], min: number, max: number } {
  if (!Number.isFinite(min) || !Number.isFinite(max)) return { ticks: [0], min: 0, max: 1 }
  if (min === max) {
    const pad = Math.abs(min) * 0.1 || 1
    return niceTicks(min - pad, max + pad, count)
  }
  const step = niceStep(max - min, count)
  const start = Math.floor(min / step) * step
  const end = Math.ceil(max / step) * step
  const ticks: number[] = []
  for (let value = start; value <= end + step / 2; value += step) ticks.push(Math.round(value * 1e6) / 1e6)
  return { ticks, min: start, max: end }
}

/** Bars grow from zero: ticks from 0 to the largest value. */
export function barTicks(maxValue: number, count = 4): { ticks: number[], max: number } {
  const result = niceTicks(0, Math.max(1, maxValue), count)
  return { ticks: result.ticks.filter(tick => tick >= 0), max: result.max }
}

export interface StepPoint {
  t: number
  amount: number
}

/**
 * A step-after line (§15.2): each amount holds until the participant's next offer, and the last one
 * holds until `endMs` (the close). Points are in time order; times outside `[startMs, endMs]` are
 * clamped so a late offer never draws past the close.
 */
export function stepAfterPoints(points: ReadonlyArray<{ t: string, amount_minor: number }>, startMs: number, endMs: number): StepPoint[] {
  const ordered = points
    .map(point => ({ t: Date.parse(point.t), amount: point.amount_minor }))
    .filter(point => Number.isFinite(point.t))
    .sort((a, b) => a.t - b.t)
  const result: StepPoint[] = []
  ordered.forEach((point, index) => {
    const t = Math.min(Math.max(point.t, startMs), endMs)
    const previous = result.at(-1)
    if (previous && index > 0) result.push({ t, amount: previous.amount })
    result.push({ t, amount: point.amount })
  })
  const last = result.at(-1)
  if (last && last.t < endMs) result.push({ t: endMs, amount: last.amount })
  return result
}

/** An SVG polyline `points` attribute for a step series through `x`/`y` scales. */
export function polylinePoints(points: readonly StepPoint[], x: (t: number) => number, y: (amount: number) => number): string {
  return points.map(point => `${round(x(point.t))},${round(y(point.amount))}`).join(' ')
}

function round(value: number): number {
  return Math.round(value * 10) / 10
}

/** The amount range over every series and the start price (the y domain of the timeline). */
export function amountExtent(series: readonly ReportSeries[], startPriceMinor: number | null): { min: number, max: number } | null {
  const values = series.flatMap(item => item.points.map(point => point.amount_minor))
  if (startPriceMinor !== null) values.push(startPriceMinor)
  if (values.length === 0) return null
  return { min: Math.min(...values), max: Math.max(...values) }
}

/** About `count` evenly spaced instants between open and close (labels in Riyadh time). */
export function timeTicks(startMs: number, endMs: number, count = 4): number[] {
  if (!(endMs > startMs)) return [startMs]
  const ticks: number[] = []
  for (let i = 0; i <= count; i += 1) ticks.push(Math.round(startMs + ((endMs - startMs) * i) / count))
  return ticks
}

/** The series order of the timeline: by final rank (best first), unranked participants after, then by alias. */
export function seriesInRankOrder(series: readonly ReportSeries[], ranking: readonly Pick<ReportRankingRow, 'participant_id' | 'rank'>[]): ReportSeries[] {
  const rank = new Map(ranking.map(row => [row.participant_id, row.rank ?? Infinity]))
  return [...series].sort((a, b) => (rank.get(a.participant_id) ?? Infinity) - (rank.get(b.participant_id) ?? Infinity) || a.alias_no - b.alias_no)
}

/** The CSS variable of categorical slot `index` (0-based, fixed order, never cycled past 8). */
export function chartColor(index: number): string {
  return index >= 0 && index < TIMELINE_MAX_VISIBLE ? `var(--bafo-chart-${index + 1})` : 'var(--bafo-chart-muted)'
}
