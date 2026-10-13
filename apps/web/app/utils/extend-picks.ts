/**
 * Manual extension helpers (FEEDBACK_R1 §8.2, ExtendDialog): the quick picks «+30 دقيقة», «+ساعة»,
 * «+يوم» are computed from the effective close, and every choice is checked against the earliest
 * allowed close (`effective_close_at + 5 minutes`, or the server's `details.min_new_close_at`).
 */
export type ExtendPick = 'thirty_minutes' | 'one_hour' | 'one_day' | 'custom'

export const EXTEND_PICKS: readonly ExtendPick[] = ['thirty_minutes', 'one_hour', 'one_day', 'custom']

const PICK_MS: Record<Exclude<ExtendPick, 'custom'>, number> = {
  thirty_minutes: 30 * 60_000,
  one_hour: 60 * 60_000,
  one_day: 24 * 60 * 60_000,
}

/** The minimum step of a manual extension (setting `competitions.min_extend_minutes`, default 5). */
export const MIN_EXTEND_MS = 5 * 60_000

/** New close for a quick pick, as ISO; `null` for "custom" or without a current close. */
export function extendPickClose(currentCloseIso: string | null | undefined, pick: ExtendPick): string | null {
  if (pick === 'custom' || !currentCloseIso) return null
  const base = Date.parse(currentCloseIso)
  if (Number.isNaN(base)) return null
  return new Date(base + PICK_MS[pick]).toISOString()
}

/** The earliest new close the server accepts (client estimate; the server's answer wins). */
export function minExtendClose(currentCloseIso: string | null | undefined): string | null {
  if (!currentCloseIso) return null
  const base = Date.parse(currentCloseIso)
  return Number.isNaN(base) ? null : new Date(base + MIN_EXTEND_MS).toISOString()
}

export type ExtendReasonChip = 'participants_asked' | 'documents_updated' | 'other'

export const EXTEND_REASON_CHIPS: readonly ExtendReasonChip[] = ['participants_asked', 'documents_updated', 'other']
