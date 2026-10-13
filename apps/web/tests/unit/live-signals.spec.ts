import { describe, expect, it } from 'vitest'
import { LIVE_SIGNALS } from '~/types/api/bidding'
import {
  LIVE_FEEDBACK_STORAGE_KEY,
  LIVE_SIGNAL_DEBOUNCE_MS,
  LIVE_SIGNAL_FEEDBACK,
  liveSignalFor,
  readLiveFeedbackEnabled,
  shouldPlaySignal,
  writeLiveFeedbackEnabled,
} from '~/utils/live-signals'
import { dbfsToGain, LIVE_SOUND_SPECS, liveSoundDuration, NOTE_HZ, playLiveSound, shiftCents } from '~/utils/live-sounds'

/** FEEDBACK_R1 §6.2–§6.3: what each live signal means, the debounce and the synthesised sounds. */
describe('live signal mapping (FEEDBACK_R1 §6.2)', () => {
  it('maps every signal to its audience, sound and toast tone (amber, never red, for bad news)', () => {
    expect(Object.keys(LIVE_SIGNAL_FEEDBACK).sort()).toEqual([...LIVE_SIGNALS].sort())
    expect(LIVE_SIGNAL_FEEDBACK.became_leader).toMatchObject({ audience: 'participant', sound: 'positive', tone: 'success' })
    expect(LIVE_SIGNAL_FEEDBACK.kept_lead).toMatchObject({ audience: 'participant', sound: 'positive', tone: 'success' })
    expect(LIVE_SIGNAL_FEEDBACK.lost_lead).toMatchObject({ audience: 'participant', sound: 'negative', tone: 'warning' })
    expect(LIVE_SIGNAL_FEEDBACK.offer_not_leading).toMatchObject({ audience: 'participant', sound: 'negative_soft', tone: 'warning' })
    expect(LIVE_SIGNAL_FEEDBACK.best_improved).toMatchObject({ audience: 'issuer', sound: 'positive', tone: 'success' })
    expect(LIVE_SIGNAL_FEEDBACK.offer_no_improvement).toMatchObject({ audience: 'issuer', sound: 'negative_soft', tone: 'neutral' })
    // lost_lead vibrates twice, 150 ms apart (heavyImpact × 2 on mobile).
    expect(LIVE_SIGNAL_FEEDBACK.lost_lead.vibration).toEqual([60, 150, 60])
  })

  it('ignores null, unknown values and the other audience’s signals', () => {
    expect(liveSignalFor('became_leader', 'participant')).toBe('became_leader')
    expect(liveSignalFor('became_leader', 'issuer')).toBeNull()
    expect(liveSignalFor('best_improved', 'participant')).toBeNull()
    expect(liveSignalFor('best_improved', 'issuer')).toBe('best_improved')
    expect(liveSignalFor('brand_new_signal', 'issuer')).toBeNull()
    expect(liveSignalFor(null, 'participant')).toBeNull()
    expect(liveSignalFor(undefined, 'participant')).toBeNull()
  })

  it('keeps the highest-priority signal within 1.5 s: lost_lead > became_leader > offer_not_leading > kept_lead', () => {
    const t0 = 1_000_000
    expect(shouldPlaySignal(null, 'kept_lead', t0)).toBe(true)
    expect(shouldPlaySignal({ signal: 'kept_lead', at: t0 }, 'offer_not_leading', t0 + 100)).toBe(true)
    expect(shouldPlaySignal({ signal: 'offer_not_leading', at: t0 }, 'became_leader', t0 + 100)).toBe(true)
    expect(shouldPlaySignal({ signal: 'became_leader', at: t0 }, 'lost_lead', t0 + 100)).toBe(true)
    expect(shouldPlaySignal({ signal: 'lost_lead', at: t0 }, 'became_leader', t0 + 100)).toBe(false)
    expect(shouldPlaySignal({ signal: 'became_leader', at: t0 }, 'kept_lead', t0 + 1499)).toBe(false)
    expect(shouldPlaySignal({ signal: 'became_leader', at: t0 }, 'kept_lead', t0 + LIVE_SIGNAL_DEBOUNCE_MS)).toBe(true)
    expect(shouldPlaySignal({ signal: 'offer_no_improvement', at: t0 }, 'best_improved', t0 + 10)).toBe(true)
    expect(shouldPlaySignal({ signal: 'best_improved', at: t0 }, 'offer_no_improvement', t0 + 10)).toBe(false)
  })

  it('stores the mute switch per device, defaulting to on when storage is missing or throws', () => {
    const memory = new Map<string, string>()
    const storage = { getItem: (key: string) => memory.get(key) ?? null, setItem: (key: string, value: string) => void memory.set(key, value) }
    expect(readLiveFeedbackEnabled(storage)).toBe(true)
    writeLiveFeedbackEnabled(storage, false)
    expect(memory.get(LIVE_FEEDBACK_STORAGE_KEY)).toBe('off')
    expect(readLiveFeedbackEnabled(storage)).toBe(false)
    writeLiveFeedbackEnabled(storage, true)
    expect(memory.get(LIVE_FEEDBACK_STORAGE_KEY)).toBe('on')
    const fail = (): never => {
      throw new Error('blocked')
    }
    const broken = { getItem: fail, setItem: fail }
    expect(readLiveFeedbackEnabled(broken)).toBe(true)
    expect(() => writeLiveFeedbackEnabled(broken, false)).not.toThrow()
    expect(readLiveFeedbackEnabled(null)).toBe(true)
  })
})

describe('synthesised live sounds (FEEDBACK_R1 §6.3, no audio files)', () => {
  it('describes the rising arpeggio, the falling pair and the soft glide', () => {
    expect(LIVE_SOUND_SPECS.positive.map(tone => tone.from)).toEqual([NOTE_HZ.C5, NOTE_HZ.E5, NOTE_HZ.G5, NOTE_HZ.G5])
    expect(LIVE_SOUND_SPECS.positive.slice(0, 3).every(tone => tone.duration === 0.09 && tone.attack === 0.01 && tone.release === 0.06 && tone.harmonic === 0.2)).toBe(true)
    expect(LIVE_SOUND_SPECS.positive[3]).toMatchObject({ duration: 0.2, decay: true })
    expect(LIVE_SOUND_SPECS.negative.map(tone => [tone.from, tone.duration, tone.wave])).toEqual([[NOTE_HZ.G4, 0.18, 'triangle'], [NOTE_HZ.DS4, 0.32, 'triangle']])
    expect(LIVE_SOUND_SPECS.negative[1]!.to).toBeCloseTo(NOTE_HZ.DS4 * 2 ** (-30 / 1200), 6)
    expect(LIVE_SOUND_SPECS.negative_soft).toEqual([expect.objectContaining({ from: NOTE_HZ.E4, to: NOTE_HZ.C4, duration: 0.25, wave: 'sine' })])
    expect(liveSoundDuration('positive')).toBeCloseTo(0.47, 5)
    expect(liveSoundDuration('negative')).toBeCloseTo(0.5, 5)
  })

  it('keeps the peaks at −6, −8 and −12 dBFS (the harmonic headroom included)', () => {
    expect(dbfsToGain(-6)).toBeCloseTo(0.501, 3)
    expect(LIVE_SOUND_SPECS.positive[0]!.peak * 1.2).toBeCloseTo(dbfsToGain(-6), 6)
    expect(LIVE_SOUND_SPECS.negative[0]!.peak).toBeCloseTo(dbfsToGain(-8), 6)
    expect(LIVE_SOUND_SPECS.negative_soft[0]!.peak).toBeCloseTo(dbfsToGain(-12), 6)
    expect(shiftCents(440, 1200)).toBeCloseTo(880, 6)
  })

  it('schedules oscillators and envelopes on the given context', () => {
    const calls: string[] = []
    const param = () => ({
      setValueAtTime: () => calls.push('set'),
      linearRampToValueAtTime: () => calls.push('linear'),
      exponentialRampToValueAtTime: () => calls.push('exp'),
    })
    const node = () => ({ connect: () => calls.push('connect') })
    const context = {
      currentTime: 10,
      destination: {},
      createGain: () => ({ ...node(), gain: param() }),
      createOscillator: () => ({ ...node(), type: 'sine', frequency: param(), start: () => calls.push('start'), stop: () => calls.push('stop') }),
    }
    playLiveSound(context as never, 'positive')
    // Four tones, each with a fundamental and a second harmonic.
    expect(calls.filter(call => call === 'start')).toHaveLength(8)
    expect(calls.filter(call => call === 'stop')).toHaveLength(8)
    playLiveSound(context as never, 'negative_soft')
    expect(calls.filter(call => call === 'start')).toHaveLength(9)
    expect(calls).toContain('exp')
  })
})
