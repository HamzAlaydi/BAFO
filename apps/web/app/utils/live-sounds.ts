/**
 * The three live sounds (FEEDBACK_R1 §6.3, D-R1-09), synthesised with WebAudio: no audio files, no
 * third-party sounds, no licence risk. The specs are plain data so they can be tested; `playLiveSound`
 * schedules them on an `AudioContext` that a user gesture has already unlocked.
 *
 * | sound           | synthesis                                                                          |
 * |-----------------|------------------------------------------------------------------------------------|
 * | `positive`      | C5 → E5 → G5, 90 ms each (10 ms attack, 60 ms release), then G5 for 200 ms with    |
 * |                 | decay; sine plus 20 % second harmonic; peak −6 dBFS                                |
 * | `negative`      | G4 for 180 ms, then D♯4 for 320 ms gliding 30 cents down; triangle; peak −8 dBFS    |
 * | `negative_soft` | one 250 ms glide E4 → C4; sine; peak −12 dBFS                                      |
 */
import type { LiveSound } from './live-signals'

export interface ToneSpec {
  /** Offset from the sound's start, in seconds. */
  start: number
  duration: number
  /** Hz at the start, and at the end when it glides. */
  from: number
  to?: number
  wave: OscillatorType
  /** Relative level of the second harmonic (0 = none). */
  harmonic: number
  attack: number
  release: number
  /** Linear peak of this tone (from dBFS), already divided by the harmonic headroom. */
  peak: number
  /** `exponential` tail instead of a linear release (the sustained last note). */
  decay?: boolean
}

export const NOTE_HZ = {
  C4: 261.63,
  DS4: 311.13,
  E4: 329.63,
  G4: 392.0,
  C5: 523.25,
  E5: 659.25,
  G5: 783.99,
} as const

export function dbfsToGain(dbfs: number): number {
  return 10 ** (dbfs / 20)
}

/** Frequency `cents` away from `hz` (100 cents = one semitone). */
export function shiftCents(hz: number, cents: number): number {
  return hz * 2 ** (cents / 1200)
}

const POSITIVE_PEAK = dbfsToGain(-6) / 1.2 // sine + 20 % harmonic never exceeds 1.2
const NEGATIVE_PEAK = dbfsToGain(-8)
const SOFT_PEAK = dbfsToGain(-12)

export const LIVE_SOUND_SPECS: Readonly<Record<LiveSound, readonly ToneSpec[]>> = {
  positive: [
    { start: 0, duration: 0.09, from: NOTE_HZ.C5, wave: 'sine', harmonic: 0.2, attack: 0.01, release: 0.06, peak: POSITIVE_PEAK },
    { start: 0.09, duration: 0.09, from: NOTE_HZ.E5, wave: 'sine', harmonic: 0.2, attack: 0.01, release: 0.06, peak: POSITIVE_PEAK },
    { start: 0.18, duration: 0.09, from: NOTE_HZ.G5, wave: 'sine', harmonic: 0.2, attack: 0.01, release: 0.06, peak: POSITIVE_PEAK },
    { start: 0.27, duration: 0.2, from: NOTE_HZ.G5, wave: 'sine', harmonic: 0.2, attack: 0.01, release: 0.19, peak: POSITIVE_PEAK, decay: true },
  ],
  negative: [
    { start: 0, duration: 0.18, from: NOTE_HZ.G4, wave: 'triangle', harmonic: 0, attack: 0.01, release: 0.05, peak: NEGATIVE_PEAK },
    { start: 0.18, duration: 0.32, from: NOTE_HZ.DS4, to: shiftCents(NOTE_HZ.DS4, -30), wave: 'triangle', harmonic: 0, attack: 0.01, release: 0.2, peak: NEGATIVE_PEAK, decay: true },
  ],
  negative_soft: [
    { start: 0, duration: 0.25, from: NOTE_HZ.E4, to: NOTE_HZ.C4, wave: 'sine', harmonic: 0, attack: 0.015, release: 0.12, peak: SOFT_PEAK },
  ],
}

/** Total length of a sound in seconds. */
export function liveSoundDuration(sound: LiveSound): number {
  return Math.max(...LIVE_SOUND_SPECS[sound].map(tone => tone.start + tone.duration))
}

/** The subset of `AudioContext` used here (lets tests pass a fake). */
export type AudioContextLike = Pick<BaseAudioContext, 'currentTime' | 'destination' | 'createOscillator' | 'createGain'>

const SILENT = 0.0001

function scheduleTone(context: AudioContextLike, tone: ToneSpec, at: number): void {
  const start = at + tone.start
  const end = start + tone.duration
  const envelope = context.createGain()
  envelope.gain.setValueAtTime(SILENT, start)
  envelope.gain.linearRampToValueAtTime(tone.peak, start + tone.attack)
  const releaseAt = Math.max(start + tone.attack, end - tone.release)
  envelope.gain.setValueAtTime(tone.peak, releaseAt)
  if (tone.decay) envelope.gain.exponentialRampToValueAtTime(SILENT, end)
  else envelope.gain.linearRampToValueAtTime(SILENT, end)
  envelope.connect(context.destination)

  const partials: Array<{ multiple: number, level: number }> = [{ multiple: 1, level: 1 }]
  if (tone.harmonic > 0) partials.push({ multiple: 2, level: tone.harmonic })
  for (const partial of partials) {
    const oscillator = context.createOscillator()
    oscillator.type = tone.wave
    oscillator.frequency.setValueAtTime(tone.from * partial.multiple, start)
    if (tone.to !== undefined) oscillator.frequency.exponentialRampToValueAtTime(tone.to * partial.multiple, end)
    let output: AudioNode = oscillator
    if (partial.level !== 1) {
      const level = context.createGain()
      level.gain.setValueAtTime(partial.level, start)
      oscillator.connect(level)
      output = level
    }
    output.connect(envelope)
    oscillator.start(start)
    oscillator.stop(end + 0.02)
  }
}

/** Schedules one sound now (a few ms ahead so the first ramp is never in the past). */
export function playLiveSound(context: AudioContextLike, sound: LiveSound): void {
  const at = context.currentTime + 0.01
  for (const tone of LIVE_SOUND_SPECS[sound]) scheduleTone(context, tone, at)
}
