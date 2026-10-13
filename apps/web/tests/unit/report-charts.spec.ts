import { describe, expect, it } from 'vitest'
import type { ReportRankingRow, ReportSeries } from '~/types/api/bidding'
import {
  amountExtent,
  barTicks,
  bestFirst,
  chartColor,
  linearScale,
  niceTicks,
  polylinePoints,
  readReportView,
  REPORT_VIEW_STORAGE_KEY,
  seriesInRankOrder,
  stepAfterPoints,
  timeTicks,
  writeReportView,
} from '~/utils/report-charts'

/** FEEDBACK_R1 §15.2: the report chart helpers (no chart library; the arithmetic is tested here). */
function row(rank: number | null, amount: number | null, id = `p${rank}`): Pick<ReportRankingRow, 'participant_id' | 'rank' | 'amount_minor'> {
  return { participant_id: id, rank, amount_minor: amount }
}

describe('report chart helpers', () => {
  it('orders bars best first: a tender ascending, an auction descending, rows without an amount last', () => {
    const rows = [row(2, 9_900_000), row(null, null, 'none'), row(1, 9_800_000), row(3, 9_900_000)]
    expect(bestFirst(rows, 'tender').map(item => item.participant_id)).toEqual(['p1', 'p2', 'p3', 'none'])
    const auction = [row(2, 100), row(1, 300), row(3, 200)]
    expect(bestFirst(auction, 'auction').map(item => item.participant_id)).toEqual(['p1', 'p3', 'p2'])
  })

  it('builds clean ticks and linear scales', () => {
    expect(niceTicks(0, 98_000, 4)).toEqual({ ticks: [0, 25_000, 50_000, 75_000, 100_000], min: 0, max: 100_000 })
    expect(niceTicks(95_000, 110_000, 4).ticks).toEqual([95_000, 100_000, 105_000, 110_000])
    expect(niceTicks(5, 5).ticks.length).toBeGreaterThan(1)
    expect(barTicks(98_000).max).toBe(100_000)
    const x = linearScale(0, 100, 10, 210)
    expect(x(50)).toBe(110)
    const flipped = linearScale(0, 100, 210, 10)
    expect(flipped(0)).toBe(210)
    expect(linearScale(5, 5, 0, 100)(5)).toBe(50)
  })

  it('draws a step-after line that holds each amount until the next offer and until the close', () => {
    const points = stepAfterPoints([
      { t: '2026-11-09T10:10:00.000Z', amount_minor: 900 },
      { t: '2026-11-09T10:00:00.000Z', amount_minor: 1000 },
    ], Date.parse('2026-11-09T10:00:00.000Z'), Date.parse('2026-11-09T11:00:00.000Z'))
    expect(points).toEqual([
      { t: Date.parse('2026-11-09T10:00:00.000Z'), amount: 1000 },
      { t: Date.parse('2026-11-09T10:10:00.000Z'), amount: 1000 },
      { t: Date.parse('2026-11-09T10:10:00.000Z'), amount: 900 },
      { t: Date.parse('2026-11-09T11:00:00.000Z'), amount: 900 },
    ])
    expect(polylinePoints(points.slice(0, 2), t => (t - points[0]!.t) / 60_000, amount => amount / 10)).toBe('0,100 10,100')
    expect(timeTicks(0, 400, 4)).toEqual([0, 100, 200, 300, 400])
  })

  it('takes the y extent from every series and the start price, and orders series like the ranking', () => {
    const series: ReportSeries[] = [
      { participant_id: 'b', alias_no: 7, points: [{ t: '2026-11-09T10:00:00.000Z', amount_minor: 500, improved_best: false }] },
      { participant_id: 'a', alias_no: 3, points: [{ t: '2026-11-09T10:00:00.000Z', amount_minor: 300, improved_best: true }] },
    ]
    expect(amountExtent(series, 1000)).toEqual({ min: 300, max: 1000 })
    expect(amountExtent([], null)).toBeNull()
    expect(seriesInRankOrder(series, [{ participant_id: 'b', rank: 2 }, { participant_id: 'a', rank: 1 }]).map(item => item.participant_id)).toEqual(['a', 'b'])
    // Colour follows the slot in fixed order and never cycles past 8.
    expect(chartColor(0)).toBe('var(--bafo-chart-1)')
    expect(chartColor(7)).toBe('var(--bafo-chart-8)')
    expect(chartColor(8)).toBe('var(--bafo-chart-muted)')
  })

  it('remembers the chosen view per device, defaulting to the summary when storage fails', () => {
    const memory = new Map<string, string>()
    const storage = { getItem: (key: string) => memory.get(key) ?? null, setItem: (key: string, value: string) => void memory.set(key, value) }
    expect(readReportView(storage)).toBe('summary')
    writeReportView(storage, 'timeline')
    expect(memory.get(REPORT_VIEW_STORAGE_KEY)).toBe('timeline')
    expect(readReportView(storage)).toBe('timeline')
    memory.set(REPORT_VIEW_STORAGE_KEY, 'pie')
    expect(readReportView(storage)).toBe('summary')
    const fail = (): never => {
      throw new Error('blocked')
    }
    const broken = { getItem: fail, setItem: fail }
    expect(readReportView(broken)).toBe('summary')
    expect(() => writeReportView(broken, 'bars')).not.toThrow()
  })
})
