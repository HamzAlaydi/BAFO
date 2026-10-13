import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import type { Ref } from 'vue'
import { makeTokenPayload } from '../fixtures/api'
import { makeEnterprisePlan, makePlan } from '../fixtures/billing'
import { COMPETITION_ID, makeIssuerCompetition, makeLiveSnapshot, makeOfferEntry } from '../fixtures/issuer'
import type { IssuerLiveSnapshot, LiveSnapshot, ReportData } from '~/types/api/bidding'
import type { Comment, IssuerCompetition } from '~/types/api/competitions'
import LiveConsole from '~/components/competitions/issuer/LiveConsole.vue'
import QaBoard from '~/components/competitions/issuer/QaBoard.vue'
import InvitePicker from '~/components/competitions/issuer/InvitePicker.vue'
import PlanCard from '~/components/billing/PlanCard.vue'
import ReportPage from '~/pages/dashboard/competitions/[id]/report.vue'
import EnterprisePage from '~/pages/enterprise.vue'

/**
 * FEEDBACK_R1 on the issuer's side: the blind console with its signals (§5.4, §6), the Q&A room
 * (§9.3), the result report views (§15.2), the supplier-group invite (§10.3), and the enterprise
 * plan and RFQ form (§11).
 */
const bidding = vi.hoisted(() => ({ fetchOfferLog: vi.fn(), fetchReportData: vi.fn(), fetchReport: vi.fn() }))
const competitions = vi.hoisted(() => ({
  listComments: vi.fn(),
  postComment: vi.fn(),
  updateCommentVisibility: vi.fn(),
  updateQaWindow: vi.fn(),
  fetchSuggestions: vi.fn(),
  inviteFromVendors: vi.fn(),
}))
const integrations = vi.hoisted(() => ({ listVendors: vi.fn(), listVendorTags: vi.fn() }))
const billing = vi.hoisted(() => ({ submitEnterpriseLead: vi.fn(), fetchPlans: vi.fn() }))
const catalog = vi.hoisted(() => ({ fetchLookups: vi.fn() }))
vi.mock('~/services/bidding', () => bidding)
vi.mock('~/services/competitions', () => competitions)
vi.mock('~/services/integrations', () => integrations)
vi.mock('~/services/billing', () => billing)
vi.mock('~/services/catalog', () => catalog)

const ctx = vi.hoisted(() => ({
  competition: null as Ref<IssuerCompetition | null> | null,
  live: null as Ref<LiveSnapshot | null> | null,
  listeners: new Map<string, Array<(payload: unknown) => void>>(),
}))

mockNuxtImport('useCompetitionContext', () => () => ({
  id: computed(() => COMPETITION_ID),
  competition: ctx.competition!,
  viewerRole: computed(() => 'issuer'),
  loading: ref(false),
  error: ref(null),
  live: computed(() => ctx.live!.value),
  connection: computed(() => 'connected'),
  canSubmit: computed(() => true),
  refetch: vi.fn(),
  resync: vi.fn(),
  applyLive: () => true,
  on: (event: string, listener: (payload: unknown) => void) => {
    ctx.listeners.set(event, [...(ctx.listeners.get(event) ?? []), listener])
    return () => {}
  },
}))

function emit(event: string, payload: unknown): void {
  for (const listener of ctx.listeners.get(event) ?? []) listener(payload)
}

const t = (key: string, params: Record<string, unknown> = {}, plural?: number) =>
  plural === undefined ? useNuxtApp().$i18n.t(key, params) : useNuxtApp().$i18n.t(key, params, plural)

async function flush(): Promise<void> {
  for (let i = 0; i < 8; i++) await new Promise(resolve => setTimeout(resolve, 0))
}

/** A minimal `AudioContext` that records the oscillators it starts. */
class FakeAudioContext {
  static started = 0
  state = 'running'
  currentTime = 0
  destination = {}
  resume() {
    return Promise.resolve()
  }

  createGain() {
    return { gain: { setValueAtTime() {}, linearRampToValueAtTime() {}, exponentialRampToValueAtTime() {} }, connect() {} }
  }

  createOscillator() {
    return {
      type: 'sine',
      frequency: { setValueAtTime() {}, exponentialRampToValueAtTime() {} },
      connect() {},
      start() {
        FakeAudioContext.started += 1
      },
      stop() {},
    }
  }
}

function blindSnapshot(v: number, overrides: Partial<IssuerLiveSnapshot> = {}): IssuerLiveSnapshot {
  return makeLiveSnapshot(v, {
    issuer_view: 'blind_until_close',
    leader: null,
    reserve_met: null,
    ranking: [],
    metrics: { offers_count: 5, participants_joined: 3, participants_with_offers: 2, invitations_count: 4, improvement_vs_start_bps: null, best_improvements_count: 3 },
    activity: [
      { seq: 5, accepted_at: '2026-11-09T11:59:00.000Z', improved_best: true },
      { seq: 4, accepted_at: '2026-11-09T11:58:00.000Z', improved_best: false },
    ],
    ...overrides,
  })
}

beforeEach(() => {
  for (const group of [bidding, competitions, integrations, billing, catalog]) {
    for (const fn of Object.values(group)) fn.mockReset()
  }
  bidding.fetchOfferLog.mockResolvedValue({ entries: [], last_seq: 0, has_more: false })
  catalog.fetchLookups.mockResolvedValue({ status: 'fresh', lookups: { regions: [], categories: [], close_reasons: [], presets: [] }, etag: null })
  ctx.listeners = new Map()
  ctx.competition = ref(makeIssuerCompetition({ status: 'live', phase: 'open', issuer_view: 'blind_until_close' })) as Ref<IssuerCompetition | null>
  ctx.live = ref(blindSnapshot(3)) as Ref<LiveSnapshot | null>
  useAuthStore().setSession(makeTokenPayload())
  useAppConfigStore().config = null
  useToast().clear()
  resetLiveSignalsForTests()
  FakeAudioContext.started = 0
})

afterEach(() => {
  delete (window as unknown as { AudioContext?: unknown }).AudioContext
  try {
    window.localStorage.clear()
  }
  catch {
    // ignore
  }
})

describe('W19 issuer console while blind (FEEDBACK_R1 §5.4)', () => {
  it('shows the blind panel with the five counters and the anonymous activity, never a ranking or a leader', async () => {
    const wrapper = await mountSuspended(LiveConsole)
    await flush()
    const panel = wrapper.get('[data-testid="issuer-blind-panel"]')
    expect(panel.text()).toContain(t('live.console.blind.title'))
    expect(panel.text()).toContain(t('live.console.blind.body'))
    expect(panel.get('[data-testid="blind-counter-offers"]').text()).toContain('5')
    expect(panel.get('[data-testid="blind-counter-with_offers"]').text()).toContain('2')
    expect(panel.get('[data-testid="blind-counter-joined"]').text()).toContain('3')
    expect(panel.get('[data-testid="blind-counter-online"]').text()).toContain('2')
    expect(panel.get('[data-testid="blind-counter-best_improvements"]').text()).toContain('3')
    const rows = panel.findAll('[data-testid="blind-activity"] li')
    expect(rows.map(row => row.attributes('data-improved'))).toEqual(['true', 'false'])
    expect(rows[0]!.text()).toContain(t('live.console.blind.improved'))
    expect(rows[1]!.text()).toContain(t('live.console.blind.not_improved'))
    expect(wrapper.find('table').exists()).toBe(false)
    expect(wrapper.text()).not.toContain(t('glossary.leading_offer'))
    expect(wrapper.text()).not.toContain('شركة الريادة')
    wrapper.unmount()
  })

  it('adds anonymised offers from offer.accepted to the activity', async () => {
    const wrapper = await mountSuspended(LiveConsole)
    await flush()
    emit('offerAccepted', makeOfferEntry(6, { participant: null, amount_minor: null, improved_best: true }))
    await flush()
    const rows = wrapper.findAll('[data-testid="blind-activity"] li')
    expect(rows).toHaveLength(3)
    expect(rows[0]!.attributes('data-improved')).toBe('true')
    wrapper.unmount()
  })

  it('reveals the ranking and the leader once the competition closes (issuer_view full)', async () => {
    ctx.competition!.value = makeIssuerCompetition({ status: 'closed', issuer_view: 'full' })
    ctx.live!.value = makeLiveSnapshot(9, { status: 'closed', issuer_view: 'full' })
    const wrapper = await mountSuspended(LiveConsole)
    await flush()
    expect(wrapper.find('[data-testid="issuer-blind-panel"]').exists()).toBe(false)
    expect(wrapper.text()).toContain(t('live.console.ranking.title'))
    expect(wrapper.text()).toContain('شركة الريادة')
    // The logo chevrons: green for rank 1, red for the other prices.
    const chevrons = wrapper.findAll('[data-testid="price-chevron"]')
    expect(chevrons.map(item => item.attributes('data-tone'))).toContain('green')
    expect(chevrons.map(item => item.attributes('data-tone'))).toContain('red')
    wrapper.unmount()
  })

  it('plays a synthesised sound and shows the in-room toast for best_improved, once per snapshot (§6.2)', async () => {
    ;(window as unknown as { AudioContext: unknown }).AudioContext = FakeAudioContext
    const wrapper = await mountSuspended(LiveConsole, { attachTo: document.body })
    await flush()
    // The first user gesture unlocks audio (autoplay rules).
    window.dispatchEvent(new Event('pointerdown'))
    emit('liveSignal', blindSnapshot(4, { last_change: { kind: 'offer', reason: null, signal: 'best_improved' } }))
    await flush()
    expect(FakeAudioContext.started).toBeGreaterThan(0)
    const toast = wrapper.get('[data-testid="live-signal-toast"]')
    expect(toast.attributes('data-signal')).toBe('best_improved')
    expect(toast.text()).toContain(t('live.signals.best_improved'))
    // Participant signals are not for the issuer.
    const before = FakeAudioContext.started
    emit('liveSignal', blindSnapshot(5, { last_change: { kind: 'offer', reason: null, signal: 'became_leader' } }))
    await flush()
    expect(FakeAudioContext.started).toBe(before)
    wrapper.unmount()
  })

  it('mutes sound but keeps the toast with «الأصوات والاهتزاز», remembered on the device', async () => {
    ;(window as unknown as { AudioContext: unknown }).AudioContext = FakeAudioContext
    const wrapper = await mountSuspended(LiveConsole, { attachTo: document.body })
    await flush()
    window.dispatchEvent(new Event('pointerdown'))
    const toggle = wrapper.get('[data-testid="live-feedback-toggle"]')
    expect(toggle.attributes('aria-pressed')).toBe('true')
    await toggle.trigger('click')
    expect(toggle.attributes('aria-pressed')).toBe('false')
    expect(window.localStorage.getItem('bafo_live_feedback')).toBe('off')
    emit('liveSignal', blindSnapshot(6, { last_change: { kind: 'offer', reason: null, signal: 'offer_no_improvement' } }))
    await flush()
    expect(FakeAudioContext.started).toBe(0)
    expect(wrapper.get('[data-testid="live-signal-toast"]').text()).toContain(t('live.signals.offer_no_improvement'))
    wrapper.unmount()
  })
})

describe('W18 Q&A for the issuer (FEEDBACK_R1 §9.3)', () => {
  const question = (overrides: Partial<Comment> = {}): Comment => ({
    id: 'q1',
    parent_id: null,
    body: 'هل يشمل السعر التوصيل؟',
    visibility: 'private',
    answered_at: null,
    author: { kind: 'participant', alias_no: 3, organization_name: 'شركة الريادة' },
    created_at: '2026-11-09T09:00:00.000Z',
    replies: [],
    ...overrides,
  })
  const page = (items: Comment[], qa: Record<string, unknown> = {}) => ({
    items,
    pagination: { type: 'page', current_page: 1, per_page: 20, has_more: false },
    qa: { closes_at: null, effective_closes_at: '2026-11-09T12:00:00.000Z', open: true, can_post: true, unanswered_count: 1, ...qa },
  })

  it('shows the visibility chips, filters the unanswered questions and answers privately or publicly', async () => {
    competitions.listComments.mockResolvedValue(page([question(), question({ id: 'q2', visibility: 'public', answered_at: '2026-11-09T10:00:00.000Z', author: { kind: 'invitee', organization_name: 'مؤسسة دلتا' } })]))
    competitions.postComment.mockResolvedValue({ ...question({ id: 'a1', parent_id: 'q1', body: 'نعم', author: { kind: 'issuer', organization_name: 'شركة المصدر' } }) })
    const wrapper = await mountSuspended(QaBoard, { attachTo: document.body })
    await flush()
    const threads = wrapper.findAll('[data-testid="qa-thread"]')
    expect(threads.map(thread => thread.attributes('data-visibility'))).toEqual(['private', 'public'])
    expect(threads[0]!.text()).toContain(t('qa.visibility.private'))
    expect(threads[0]!.text()).toContain('شركة الريادة')
    expect(threads[1]!.text()).toContain(t('qa.visibility.public'))
    expect(threads[1]!.text()).toContain(t('qa.author.invitee'))
    expect(wrapper.text()).toContain(t('qa.issuer.filter.unanswered_count', { count: 1 }))

    await wrapper.findAll('input[type="radio"]').find(input => input.attributes('value') === 'unanswered')!.setValue(true)
    await flush()
    expect(competitions.listComments).toHaveBeenLastCalledWith(COMPETITION_ID, expect.objectContaining({ filter: 'unanswered' }))

    await threads[0]!.findAll('button').find(button => button.text() === t('qa.issuer.answer'))!.trigger('click')
    await flush()
    const form = wrapper.get('[data-testid="qa-thread"] form')
    expect(form.text()).toContain(t('qa.issuer.answer_public'))
    await form.get('textarea').setValue('نعم')
    await form.findAll('input[type="radio"]').find(input => input.attributes('value') === 'private')!.setValue(true)
    await form.trigger('submit')
    await flush()
    expect(competitions.postComment).toHaveBeenCalledWith(COMPETITION_ID, 'نعم', 'q1', 'private')
    wrapper.unmount()
  })

  it('publishes a private thread to everyone', async () => {
    competitions.listComments.mockResolvedValue(page([question()]))
    competitions.updateCommentVisibility.mockResolvedValue(question({ visibility: 'public' }))
    const wrapper = await mountSuspended(QaBoard)
    await flush()
    await wrapper.get('[data-testid="qa-publish-thread"]').trigger('click')
    await flush()
    expect(competitions.updateCommentVisibility).toHaveBeenCalledWith(COMPETITION_ID, 'q1', 'public')
    expect(wrapper.get('[data-testid="qa-thread"]').attributes('data-visibility')).toBe('public')
    wrapper.unmount()
  })

  it('shows the closing-date settings only to the owner or admin (can_manage_qa) and saves a date', async () => {
    competitions.listComments.mockResolvedValue(page([]))
    const plain = await mountSuspended(QaBoard)
    await flush()
    expect(plain.find('[data-testid="qa-settings"]').exists()).toBe(false)
    plain.unmount()

    ctx.competition!.value = makeIssuerCompetition({ status: 'live', permissions: { ...makeIssuerCompetition().permissions, can_comment: true, can_manage_qa: true } })
    competitions.updateQaWindow.mockResolvedValue({ closes_at: '2026-11-12T12:00:00.000Z', effective_closes_at: '2026-11-12T12:00:00.000Z', open: true })
    const wrapper = await mountSuspended(QaBoard)
    await flush()
    const settings = wrapper.get('[data-testid="qa-settings"]')
    expect(settings.text()).toContain(t('qa.settings.until_close'))
    await settings.findAll('input[type="radio"]').find(input => input.attributes('value') === 'date')!.setValue(true)
    await flush()
    await settings.get('form').trigger('submit')
    await flush()
    expect(competitions.updateQaWindow).toHaveBeenCalledWith(COMPETITION_ID, expect.any(String))
    wrapper.unmount()
  })

  it('says when the room closed and hides the composers (comments_closed)', async () => {
    competitions.listComments.mockResolvedValue(page([question()], { open: false, can_post: false, effective_closes_at: '2026-11-01T12:00:00.000Z' }))
    const wrapper = await mountSuspended(QaBoard)
    await flush()
    const prefix = t('qa.closed_at', { date: 'X' }).split('X')[0]!.trim()
    expect(wrapper.get('[data-testid="qa-closed"]').text().startsWith(prefix)).toBe(true)
    expect(wrapper.find('textarea').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('W45 result report (FEEDBACK_R1 §15.2)', () => {
  const data: ReportData = {
    direction: 'tender',
    currency: 'SAR',
    start_price_minor: 12_000_000,
    opened_at: '2026-11-09T10:00:00.000Z',
    closed_at: '2026-11-09T12:00:00.000Z',
    final_ranking: [
      { participant_id: 'pb', alias_no: 7, organization: { id: 'ob', name: 'مؤسسة دلتا' }, rank: 2, amount_minor: 9_900_000, first_amount_minor: 10_500_000, change_ratio_bps: 571, offers_count: 2, reached_at: '2026-11-09T11:50:00.000Z', is_best: false, awarded: false },
      { participant_id: 'pa', alias_no: 3, organization: { id: 'oa', name: 'شركة الريادة' }, rank: 1, amount_minor: 9_800_000, first_amount_minor: 11_000_000, change_ratio_bps: 1090, offers_count: 6, reached_at: '2026-11-09T11:58:00.000Z', is_best: true, awarded: true },
    ],
    series: [
      { participant_id: 'pa', alias_no: 3, points: [{ t: '2026-11-09T10:05:00.000Z', amount_minor: 11_000_000, improved_best: true }, { t: '2026-11-09T11:58:00.000Z', amount_minor: 9_800_000, improved_best: true }] },
      { participant_id: 'pb', alias_no: 7, points: [{ t: '2026-11-09T10:10:00.000Z', amount_minor: 10_500_000, improved_best: true }, { t: '2026-11-09T11:50:00.000Z', amount_minor: 9_900_000, improved_best: false }] },
    ],
    // The first extension was made while the competition was still scheduled (before the opening):
    // it is outside the timeline and gets no marker.
    extensions: [
      { at: '2026-11-09T09:30:00.000Z', kind: 'manual', new_close_at: '2026-11-09T11:55:00.000Z' },
      { at: '2026-11-09T11:57:00.000Z', kind: 'auto', new_close_at: '2026-11-09T12:00:00.000Z' },
    ],
    summary: { offers_count: 8, participants_joined: 2, participants_with_offers: 2, improvement_vs_start_bps: 1833, best_improvements_count: 3, extension_count: 2 },
  }

  beforeEach(() => {
    ctx.competition!.value = makeIssuerCompetition({ status: 'closed', issuer_view: 'full' })
  })

  it('starts with the summary table, then draws the bars best first and the timeline, remembering the view', async () => {
    bidding.fetchReportData.mockResolvedValue(data)
    const wrapper = await mountSuspended(ReportPage)
    await flush()
    const summary = wrapper.get('[data-testid="report-summary"]')
    expect(summary.text()).toContain(t('competitions.report.summary.offers'))
    expect(summary.text()).toContain('شركة الريادة')
    expect(summary.findAll('[data-testid="price-chevron"]').length).toBeGreaterThan(0)

    await wrapper.findAll('input[type="radio"]').find(input => input.attributes('value') === 'bars')!.setValue(true)
    await flush()
    expect(window.localStorage.getItem('bafo_report_view')).toBe('bars')
    const bars = wrapper.findAll('[data-testid="report-bar"]')
    expect(bars.map(bar => bar.attributes('data-best'))).toEqual(['true', 'false'])
    expect(bars[0]!.attributes('aria-label')).toContain('شركة الريادة')

    await wrapper.findAll('input[type="radio"]').find(input => input.attributes('value') === 'timeline')!.setValue(true)
    await flush()
    const series = wrapper.findAll('[data-testid="timeline-series"]')
    expect(series).toHaveLength(2)
    expect(series[0]!.attributes('data-best')).toBe('true')
    expect(wrapper.find('[data-testid="timeline-start-price"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-testid="timeline-extension"]')).toHaveLength(1)
    expect(wrapper.findAll('[data-testid="timeline-legend-item"]')).toHaveLength(2)
    wrapper.unmount()

    const again = await mountSuspended(ReportPage)
    await flush()
    expect(again.find('[data-testid="report-timeline"]').exists()).toBe(true)
    again.unmount()
  })

  it('explains that the report comes after closing (409 report_not_available)', async () => {
    bidding.fetchReportData.mockRejectedValue(new ApiError({ status: 409, code: 'report_not_available', message: '', errors: {} }))
    const wrapper = await mountSuspended(ReportPage)
    await flush()
    expect(wrapper.text()).toContain(t('competitions.report.not_available_title'))
    wrapper.unmount()
  })
})

describe('supplier groups in the invite picker (FEEDBACK_R1 §10.3)', () => {
  it('invites a whole tag group with «دعوة الكل ({n})» and reports created and skipped', async () => {
    competitions.fetchSuggestions.mockResolvedValue([])
    integrations.listVendors.mockResolvedValue({ items: [], pagination: { type: 'page', current_page: 1, per_page: 100, has_more: false } })
    integrations.listVendorTags.mockResolvedValue([{ id: 'tag1', name: 'كهرباء', vendors_count: 4, created_at: '2026-10-01T09:00:00.000Z' }])
    competitions.inviteFromVendors.mockResolvedValue({ invitations: [], created: 3, skipped: [{ vendor_id: 'v', email: 'x@y.sa', code: 'vendor_blocked' }] })
    const wrapper = await mountSuspended(InvitePicker, { props: { competitionId: COMPETITION_ID, modelValue: [] } })
    await flush()
    await wrapper.findAll('[role="tab"]').find(tab => tab.text().includes(t('invitations.issuer.picker.tabs.vendors')))!.trigger('click')
    await flush()
    const invite = wrapper.get('[data-testid="picker-invite-all"]')
    expect(invite.text()).toBe(t('invitations.issuer.picker.invite_all_count', { count: 4 }))
    await invite.trigger('click')
    await flush()
    expect(competitions.inviteFromVendors).toHaveBeenCalledWith(COMPETITION_ID, { tag_ids: ['tag1'] })
    expect(useToast().toasts.value.map(toast => toast.message)).toContain(t('vendors.invite.result', { created: 3, skipped: 1 }))
    expect(wrapper.emitted('invited')).toBeTruthy()
    wrapper.unmount()
  })
})

describe('plans and the enterprise RFQ (FEEDBACK_R1 §11)', () => {
  it('lists every feature line with the green chevron, and shows the contact-only plan without a price', async () => {
    const plan = await mountSuspended(PlanCard, { props: { plan: makePlan({ features: ['3 مقاعد', 'حوكمة وشفافية في جميع مراحل التفاوض', 'مزايدات تنافسية (تصاعدية) لبيع الأصول والفائض'] }), interval: 'monthly' } })
    expect(plan.findAll('li svg[data-tone="green"]')).toHaveLength(3)
    plan.unmount()
    const enterprise = await mountSuspended(PlanCard, { props: { plan: makeEnterprisePlan(), interval: 'monthly' } })
    expect(enterprise.get('[data-testid="plan-contact-price"]').text()).toBe(t('billing.plans.contact_price'))
    expect(enterprise.text()).not.toContain(t('billing.plans.unavailable_interval'))
    enterprise.unmount()
  })

  it('requires only the e-mail and sends the optional fields with the empty honeypot', async () => {
    billing.submitEnterpriseLead.mockResolvedValue({ id: '01j9lead0000000000000000001' })
    const wrapper = await mountSuspended(EnterprisePage)
    await flush()
    expect(wrapper.text()).toContain(t('enterprise.hero.title'))
    const form = wrapper.get('[data-testid="enterprise-form"]')
    await form.trigger('submit')
    await flush()
    expect(billing.submitEnterpriseLead).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain(t('validation.required'))
    expect(form.text()).toContain(t('enterprise.form.optional', { label: t('enterprise.form.fields.company_name') }))

    await form.get('input[type="email"]').setValue('buyer@gov.sa')
    await form.get('input[autocomplete="organization"]').setValue('هيئة المشتريات')
    // UiSelect options are indexed: 0 is SAP.
    await form.get('select').setValue('0')
    await form.trigger('submit')
    await flush()
    expect(billing.submitEnterpriseLead).toHaveBeenCalledWith(expect.objectContaining({ email: 'buyer@gov.sa', company_name: 'هيئة المشتريات', erp_system: 'sap', website_url: '' }))
    expect(wrapper.get('[data-testid="enterprise-sent"]').text()).toContain(t('enterprise.form.sent_title'))
    wrapper.unmount()
  })
})
