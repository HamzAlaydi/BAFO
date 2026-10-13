import type { LiveSignal } from '~/types/api/bidding'
import { LIVE_SIGNAL_FEEDBACK, liveSignalFor, readLiveFeedbackEnabled, shouldPlaySignal, writeLiveFeedbackEnabled, type LiveSignalAudience, type PlayedSignal } from '~/utils/live-signals'
import { playLiveSound, type AudioContextLike } from '~/utils/live-sounds'

/** The in-room toast of the latest signal (FEEDBACK_R1 §6.2). */
export interface LiveSignalToast {
  id: number
  signal: LiveSignal
  /** The snapshot version that carried it (lets an offer response add its receipt time). */
  v: number | null
  /** A second line, e.g. the server receipt time of the viewer's own offer. */
  detail: string | null
}

type AudioContextConstructor = new () => AudioContext

/** Per-device preference shared by every room on the page (one switch, FEEDBACK_R1 §6.2). */
const enabled = ref(true)
let enabledRead = false
/** One `AudioContext` per page, created and resumed on the first user gesture (autoplay rules). */
let audio: AudioContext | null = null
let toastSeq = 0

function storage(): Storage | null {
  try {
    return import.meta.client ? window.localStorage : null
  }
  catch {
    return null
  }
}

function readEnabledOnce(): void {
  if (enabledRead || !import.meta.client) return
  enabledRead = true
  enabled.value = readLiveFeedbackEnabled(storage())
}

function audioConstructor(): AudioContextConstructor | null {
  if (!import.meta.client) return null
  const scope = window as unknown as { AudioContext?: AudioContextConstructor, webkitAudioContext?: AudioContextConstructor }
  return scope.AudioContext ?? scope.webkitAudioContext ?? null
}

function unlockAudio(): void {
  try {
    if (!audio) {
      const Ctor = audioConstructor()
      if (!Ctor) return
      audio = new Ctor()
    }
    if (audio.state === 'suspended') void audio.resume().catch(() => {})
  }
  catch {
    audio = null
  }
}

function vibrate(pattern: number[]): void {
  try {
    if (import.meta.client && typeof navigator.vibrate === 'function') navigator.vibrate(pattern)
  }
  catch {
    // Not allowed before a user gesture, or unsupported: the toast still shows.
  }
}

/**
 * Sounds, vibration and the in-room toast for live signals (FEEDBACK_R1 §6.2, D-R1-09), for the
 * participant room and the issuer console:
 *
 * - `handle(signal, v)` for every snapshot the competition context applies from realtime or an offer
 *   response (`liveSignal` event): unknown values and the other audience's signals are ignored; within
 *   1.5 s only a higher-priority signal follows the one just played;
 * - the sound is synthesised (`utils/live-sounds.ts`) on an `AudioContext` created and resumed on the
 *   first pointer or key gesture on the page; until then the toast shows without sound. A hidden tab
 *   still plays;
 * - one switch «الأصوات والاهتزاز» per device (`localStorage.bafo_live_feedback`, default on; storage
 *   failures fall back to on). Muting silences sound and vibration only, never the toast;
 * - the toast text also goes to a throttled polite live region (`message`), so screen readers hear it
 *   without the toast itself being a live region.
 *
 *   const signals = useLiveSignals('participant')
 *   ctx.on('liveSignal', snapshot => signals.handle(snapshot.last_change.signal, snapshot.v))
 */
export function useLiveSignals(audience: LiveSignalAudience, options: { toastMs?: number } = {}) {
  const { t } = useI18n()
  const announcer = useThrottledAnnouncer()
  const toast = ref<LiveSignalToast | null>(null)
  let last: PlayedSignal | null = null
  /** The highest snapshot version whose signal was handled: one signal per version, whatever the source. */
  let handledV = Number.NEGATIVE_INFINITY
  let hideTimer: ReturnType<typeof setTimeout> | null = null

  readEnabledOnce()

  function clearTimer(): void {
    if (hideTimer) clearTimeout(hideTimer)
    hideTimer = null
  }

  function dismiss(): void {
    clearTimer()
    toast.value = null
  }

  function scheduleHide(signal: LiveSignal): void {
    clearTimer()
    const base = options.toastMs ?? 5000
    const duration = LIVE_SIGNAL_FEEDBACK[signal].tone === 'warning' ? base + 2000 : base
    if (import.meta.client) hideTimer = setTimeout(dismiss, duration)
  }

  /**
   * Plays and shows a signal; returns whether it was used (false: ignored, already handled for this
   * version, or debounced).
   */
  function handle(value: unknown, v: number | null = null): boolean {
    const signal = liveSignalFor(value, audience)
    if (!signal) return false
    if (v !== null) {
      if (v <= handledV) return false
      handledV = v
    }
    const now = Date.now()
    if (!shouldPlaySignal(last, signal, now)) return false
    last = { signal, at: now }
    const feedback = LIVE_SIGNAL_FEEDBACK[signal]
    if (enabled.value) {
      if (audio && audio.state === 'running') {
        try {
          playLiveSound(audio as AudioContextLike, feedback.sound)
        }
        catch {
          // A closed or broken context: stay silent, the toast carries the news.
        }
      }
      vibrate(feedback.vibration)
    }
    toast.value = { id: ++toastSeq, signal, v, detail: null }
    scheduleHide(signal)
    announcer.announce(() => t(`live.signals.${signal}`))
    return true
  }

  /** Adds a second line to the toast of snapshot `v` (when it is still the one shown). */
  function attachDetail(v: number, detail: string): boolean {
    if (!toast.value || toast.value.v !== v) return false
    toast.value = { ...toast.value, detail }
    return true
  }

  function setEnabled(value: boolean): void {
    enabled.value = value
    writeLiveFeedbackEnabled(storage(), value)
    if (value) unlockAudio()
  }

  function toggle(): void {
    setEnabled(!enabled.value)
  }

  const onGesture = () => unlockAudio()

  onMounted(() => {
    readEnabledOnce()
    window.addEventListener('pointerdown', onGesture, { capture: true, passive: true })
    window.addEventListener('keydown', onGesture, { capture: true, passive: true })
  })

  onBeforeUnmount(() => {
    clearTimer()
    window.removeEventListener('pointerdown', onGesture, { capture: true })
    window.removeEventListener('keydown', onGesture, { capture: true })
  })

  return {
    enabled: readonly(enabled),
    toast: readonly(toast),
    message: announcer.message,
    handle,
    attachDetail,
    dismiss,
    setEnabled,
    toggle,
  }
}

/** Test seam: forget the shared state between tests. */
export function resetLiveSignalsForTests(): void {
  enabled.value = true
  enabledRead = false
  audio = null
  toastSeq = 0
}
