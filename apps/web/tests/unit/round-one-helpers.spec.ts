import { describe, expect, it } from 'vitest'
import { applyVisibilityChoice, defaultEditorRules, EDITOR_RULE_BOUNDS, editorRulesFromPreset, editorRulesIssues, editorRulesPreview } from '~/stores/competition-editor-rules'
import { blindActivity, issuerViewOf } from '~/stores/competition-editor-console'
import { joinsUntilClose } from '~/stores/liveRules'
import { emptyEnterpriseLeadForm, enterpriseLeadBody, enterpriseLeadIssues, parseEnterpriseCount } from '~/utils/enterprise-lead'
import { extendPickClose, minExtendClose } from '~/utils/extend-picks'
import { commentVisibility, isAnswered, isQuestion, qaMaxClosesAt } from '~/utils/qa'
import type { Comment } from '~/types/api/competitions'
import type { OfferLogEntry } from '~/types/api/bidding'

/** FEEDBACK_R1 round 1: the pure helpers behind the new web behaviour. */
describe('what participants see (§5.3, R22, R13)', () => {
  it('turns prices off with «لا شيء» and releases what forced them on', () => {
    const base = { ...defaultEditorRules('live'), must_beat: 'best' as const, show_prices: true, rank_visibility: 'full' as const }
    const none = applyVisibilityChoice(base, { rank_visibility: 'none' })
    expect(none.rules).toMatchObject({ rank_visibility: 'none', show_prices: false, must_beat: 'own' })
    expect(none.mustBeatReset).toBe(true)
    const pricesOff = applyVisibilityChoice({ ...base, result_publication: 'outcome_and_amount' }, { show_prices: false })
    expect(pricesOff.rules).toMatchObject({ show_prices: false, must_beat: 'own', result_publication: 'outcome_only' })
    expect(pricesOff.resultReset).toBe(true)
    const pricesOn = applyVisibilityChoice({ ...base, must_beat: 'own', show_prices: false }, { show_prices: true })
    expect(pricesOn.rules.show_prices).toBe(true)
    expect(pricesOn.mustBeatReset).toBe(false)
  })

  it('flags R22 and the 2–50 range of R13', () => {
    const rules = { ...defaultEditorRules('live'), rank_visibility: 'none' as const, show_prices: true, must_beat: 'own' as const }
    expect(editorRulesIssues(rules, 'tender', 'live').map(issue => issue.key)).toContain('rules.validation.prices_need_rank')
    expect(EDITOR_RULE_BOUNDS.minParticipants).toEqual({ min: 2, max: 50 })
    const one = editorRulesIssues({ ...defaultEditorRules('live'), min_participants: 1 }, 'tender', 'live')
    expect(one.find(issue => issue.field === 'rules.min_participants')?.params).toEqual({ min: 2, max: 50 })
  })

  it('starts new drafts blind, keeps the issuer view across presets, and ends the preview with the timing sentence', () => {
    expect(defaultEditorRules('live').issuer_live_visibility).toBe('blind_until_close')
    const kept = editorRulesFromPreset({ rules: { must_beat: 'own', issuer_live_visibility: 'blind_until_close' } }, 'live', { start_price_minor: null, reserve_price_minor: null, issuer_live_visibility: 'live' })
    expect(kept.issuer_live_visibility).toBe('live')
    const lines = editorRulesPreview(defaultEditorRules('live'), 'tender', 'live').map(line => line.key)
    expect(lines).toContain('rules.preview.issuer_blind')
    expect(lines.at(-1)).toBe('rules.preview.timing_changes')
  })
})

describe('issuer-blind console helpers (§5.4)', () => {
  const entry = (seq: number, improved: boolean, voided = false): OfferLogEntry => ({ id: `o${seq}`, seq, participant: null, amount_minor: null, stage: 'live', accepted_at: `2026-11-09T10:0${seq}:00.000Z`, channel: 'web', voided, improved_best: improved })

  it('reads the issuer view from the snapshot first, then the competition, else full', () => {
    expect(issuerViewOf({ issuer_view: 'blind_until_close' } as never, { issuer_view: 'full' })).toBe('blind_until_close')
    expect(issuerViewOf(null, { issuer_view: 'blind_until_close' })).toBe('blind_until_close')
    expect(issuerViewOf(null, {})).toBe('full')
  })

  it('merges the snapshot activity with anonymised offers, newest first, without voided offers', () => {
    const activity = blindActivity([{ seq: 2, accepted_at: '2026-11-09T10:02:00.000Z', improved_best: true }], [entry(1, false), entry(3, true), entry(4, false, true)])
    expect(activity.map(item => [item.seq, item.improved_best])).toEqual([[3, true], [2, true], [1, false]])
  })
})

describe('join until close (§7.2) and extend picks (§8.2)', () => {
  it('reads a deadline equal to the close as joining until the close', () => {
    expect(joinsUntilClose('2026-11-09T12:00:00.000Z', '2026-11-09T12:00:00.000Z')).toBe(true)
    expect(joinsUntilClose('2026-11-09T11:00:00.000Z', '2026-11-09T12:00:00.000Z')).toBe(false)
    expect(joinsUntilClose(null, '2026-11-09T12:00:00.000Z')).toBe(false)
  })

  it('computes the quick picks from the effective close', () => {
    const close = '2026-11-09T12:00:00.000Z'
    expect(extendPickClose(close, 'thirty_minutes')).toBe('2026-11-09T12:30:00.000Z')
    expect(extendPickClose(close, 'one_hour')).toBe('2026-11-09T13:00:00.000Z')
    expect(extendPickClose(close, 'one_day')).toBe('2026-11-10T12:00:00.000Z')
    expect(extendPickClose(close, 'custom')).toBeNull()
    expect(minExtendClose(close)).toBe('2026-11-09T12:05:00.000Z')
  })
})

describe('Q&A helpers (§9)', () => {
  const question = (overrides: Partial<Comment> = {}): Comment => ({ id: 'q', parent_id: null, body: 'سؤال', author: { kind: 'participant' }, created_at: '2026-11-09T10:00:00.000Z', replies: [], ...overrides })

  it('treats a missing visibility as public and detects questions and answers', () => {
    expect(commentVisibility(question())).toBe('public')
    expect(commentVisibility(question({ visibility: 'private' }))).toBe('private')
    expect(isQuestion(question())).toBe(true)
    expect(isQuestion(question({ author: { kind: 'issuer', organization_name: 'x' } }))).toBe(false)
    expect(isAnswered(question())).toBe(false)
    expect(isAnswered(question({ answered_at: '2026-11-09T11:00:00.000Z' }))).toBe(true)
    expect(isAnswered(question({ replies: [question({ id: 'r', parent_id: 'q', author: { kind: 'issuer', organization_name: 'x' } })] }))).toBe(true)
  })

  it('allows a closing date up to 14 days after the close', () => {
    expect(qaMaxClosesAt('2026-11-09T12:00:00.000Z')).toBe('2026-11-23T12:00:00.000Z')
    expect(qaMaxClosesAt(null)).toBeNull()
  })
})

describe('enterprise RFQ form (§11.2)', () => {
  it('parses counts with Arabic digits and separators, and rejects out-of-range values', () => {
    expect(parseEnterpriseCount('')).toBeNull()
    expect(parseEnterpriseCount('١٢')).toBe(12)
    expect(parseEnterpriseCount('1,200')).toBe(1200)
    expect(parseEnterpriseCount('abc')).toBeUndefined()
    expect(parseEnterpriseCount('100001')).toBeUndefined()
  })

  it('requires only the e-mail, and the ERP name with «أخرى»', () => {
    const form = emptyEnterpriseLeadForm()
    expect(enterpriseLeadIssues(form)).toEqual({ email: 'validation.required' })
    form.email = 'buyer@gov.sa'
    expect(enterpriseLeadIssues(form)).toEqual({})
    form.erp_system = 'other'
    form.users_count = 'x'
    expect(enterpriseLeadIssues(form)).toEqual({ erp_other: 'validation.required', users_count: 'enterprise.form.count_invalid' })
  })

  it('sends nulls for empty optional fields and the period only with a value', () => {
    const form = { ...emptyEnterpriseLeadForm(), email: ' buyer@gov.sa ', company_name: 'هيئة', procurement_staff_count: '12', erp_system: 'sap' as const, erp_other: 'ignored' }
    expect(enterpriseLeadBody(form)).toMatchObject({
      company_name: 'هيئة',
      contact_name: null,
      email: 'buyer@gov.sa',
      procurement_staff_count: 12,
      procurement_value_minor: null,
      procurement_value_period: null,
      erp_system: 'sap',
      erp_other: null,
      website_url: '',
    })
    expect(enterpriseLeadBody({ ...form, procurement_value_minor: 5_000_000_00, procurement_value_period: 'monthly' }).procurement_value_period).toBe('monthly')
  })
})
