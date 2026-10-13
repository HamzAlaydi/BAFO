/**
 * Live signals (FEEDBACK_R1 §6.2), as pure functions: what each per-recipient `last_change.signal`
 * means for the viewer (sound, toast tone, vibration), which signal wins when several arrive close
 * together, and the per-device mute preference.
 *
 * The server decides the signal; the client never compares amounts or ranks to derive one.
 */
import { LIVE_SIGNALS, type LiveSignal } from '~/types/api/bidding'

export type LiveSound = 'positive' | 'negative' | 'negative_soft'
export type LiveSignalAudience = 'participant' | 'issuer'
/** Toast tone: amber for bad news, never red (SCREENS S2). */
export type LiveSignalTone = 'success' | 'warning' | 'neutral'

export interface LiveSignalFeedback {
  audience: LiveSignalAudience
  sound: LiveSound
  tone: LiveSignalTone
  /** Higher wins inside the debounce window (§6.2: lost_lead > became_leader > offer_not_leading > kept_lead). */
  priority: number
  /** `navigator.vibrate` pattern (ms), mirroring the mobile haptics. */
  vibration: number[]
}

export const LIVE_SIGNAL_FEEDBACK: Readonly<Record<LiveSignal, LiveSignalFeedback>> = {
  became_leader: { audience: 'participant', sound: 'positive', tone: 'success', priority: 3, vibration: [40] },
  kept_lead: { audience: 'participant', sound: 'positive', tone: 'success', priority: 1, vibration: [20] },
  lost_lead: { audience: 'participant', sound: 'negative', tone: 'warning', priority: 4, vibration: [60, 150, 60] },
  offer_not_leading: { audience: 'participant', sound: 'negative_soft', tone: 'warning', priority: 2, vibration: [60] },
  best_improved: { audience: 'issuer', sound: 'positive', tone: 'success', priority: 2, vibration: [40] },
  offer_no_improvement: { audience: 'issuer', sound: 'negative_soft', tone: 'neutral', priority: 1, vibration: [20] },
}

/** Window in which only a higher-priority signal may follow the one just played (§6.2 debounce). */
export const LIVE_SIGNAL_DEBOUNCE_MS = 1500

/** A known signal for this audience, or `null` (unknown values and other audiences are ignored). */
export function liveSignalFor(value: unknown, audience: LiveSignalAudience): LiveSignal | null {
  if (typeof value !== 'string' || !(LIVE_SIGNALS as readonly string[]).includes(value)) return null
  const signal = value as LiveSignal
  return LIVE_SIGNAL_FEEDBACK[signal].audience === audience ? signal : null
}

export interface PlayedSignal {
  signal: LiveSignal
  at: number
}

/**
 * Debounce (§6.2): the first signal plays at once; within `windowMs` of the last played one, a new
 * signal plays only when it outranks it. Each applied snapshot plays at most one signal.
 */
export function shouldPlaySignal(last: PlayedSignal | null, next: LiveSignal, now: number, windowMs = LIVE_SIGNAL_DEBOUNCE_MS): boolean {
  if (!last || now - last.at >= windowMs) return true
  return LIVE_SIGNAL_FEEDBACK[next].priority > LIVE_SIGNAL_FEEDBACK[last.signal].priority
}

// ---------- Mute preference (per device) ----------

export const LIVE_FEEDBACK_STORAGE_KEY = 'bafo_live_feedback'

/** `true` = sounds and vibration on (the default, also when storage is unavailable). */
export function readLiveFeedbackEnabled(storage: Pick<Storage, 'getItem'> | null | undefined): boolean {
  try {
    return storage?.getItem(LIVE_FEEDBACK_STORAGE_KEY) !== 'off'
  }
  catch {
    return true
  }
}

export function writeLiveFeedbackEnabled(storage: Pick<Storage, 'setItem'> | null | undefined, enabled: boolean): void {
  try {
    storage?.setItem(LIVE_FEEDBACK_STORAGE_KEY, enabled ? 'on' : 'off')
  }
  catch {
    // Storage blocked (private mode, quota): the choice lasts for this page only.
  }
}
