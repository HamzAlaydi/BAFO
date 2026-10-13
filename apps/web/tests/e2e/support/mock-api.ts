import type { Page, Route } from '@playwright/test'

/**
 * A mocked app API for the FEEDBACK_R1 Playwright spec (`feedback-r1.spec.ts`): every request to
 * `…/api/app/v1/**` is answered from the fixtures below (contract shapes of FEEDBACK_R1 §5–§15), so the
 * spec runs against the built web app alone. Release scope `core`; realtime off (no Reverb key), so
 * the live screens stay in "connecting" during the short visits. Pages ask with `Accept-Language`,
 * and the localised names follow it.
 */
export type Locale = 'ar' | 'en'

const NOW = Date.now()
const iso = (offsetMinutes: number) => new Date(NOW + offsetMinutes * 60_000).toISOString()

export const IDS = {
  live: '01jr1live000000000000000blind',
  closed: '01jr1closed0000000000000report',
  room: '01jr1room00000000000000000room',
  invite: '01jr1invite0000000000000noplan',
  draft: '01jr1draft00000000000000rules',
} as const

const L = (locale: Locale, ar: string, en: string) => (locale === 'ar' ? ar : en)

const FLAGS_CORE = {
  team_management: false, vendor_directory: true, integrations_api: false, csv_import_export: false, sponsorship: true,
  bafo_round: false, sealed_format: false, advanced_rules: false, final_pricing_window: false, deletion_approval: false,
  deleted_competitions: false, offer_report: false, login_as: false, google_signin: false, dark_mode: true,
  billing_invoices: false, custom_plan_quote: false, coupons: false, qa_comments: true, attachments: true,
  extend_competition: true, cancel_competition: true, supplier_import: true,
}

function appConfig(locale: Locale) {
  return {
    min_version: { ios: '1.0.0', android: '1.0.0' },
    latest_version: { ios: '1.0.0', android: '1.0.0' },
    store_links: { ios: 'https://apps.example/bafo', android: 'https://play.example/bafo' },
    maintenance: { enabled: false, message: '' },
    support: { email: 'support@bafo.example', phone: '+966500000000', whatsapp: '+966500000000' },
    realtime: { key: '', host: 'localhost', port: 8085, scheme: 'http' },
    legal: { terms: { version: '2026-10-01' }, privacy: { version: '2026-10-01' }, competition_rules: { version: '2026-10-01' } },
    features: { release_scope: 'core', sponsorship: true, flags: FLAGS_CORE },
    currency: 'SAR',
    vat_rate_bp: 1500,
    supported_locales: ['ar', 'en'],
    server_time: new Date().toISOString(),
    locale,
  }
}

const region = (locale: Locale) => ({ id: '01jreg0000000000000000riy', code: 'RIY', name: L(locale, 'الرياض', 'Riyadh') })
const category = (locale: Locale) => ({ id: '01jcat0000000000000000it0', code: 'it_hardware', name: L(locale, 'أجهزة تقنية', 'IT hardware'), is_other: false, auction_allowed: true })
const electrical = (locale: Locale) => ({ id: '01jcat0000000000000000ele', code: 'electrical', name: L(locale, 'أعمال كهربائية', 'Electrical works'), is_other: false, auction_allowed: false })

function me(role: 'issuer' | 'supplier', locale: Locale) {
  const issuer = role === 'issuer'
  return {
    user: { id: issuer ? '01jusr00000000000000issuer' : '01jusr0000000000000supplier', name: issuer ? L(locale, 'سارة العتيبي', 'Sara Alotaibi') : L(locale, 'خالد الحربي', 'Khalid Alharbi'), email: issuer ? 'issuer.owner@demo.bafo.test' : 'supplier-d.owner@demo.bafo.test', phone: '+966501234567', locale, avatar_url: null, status: 'active', email_verified_at: iso(-10_000), created_at: iso(-20_000) },
    organization: {
      id: issuer ? '01jorg00000000000000issuer' : '01jorg0000000000000supplier',
      name: issuer ? L(locale, 'شركة الطارح', 'Issuer Co') : L(locale, 'مؤسسة دلتا للتوريد', 'Delta Supply Est.'),
      legal_name_ar: null, legal_name_en: null, cr_number: '1010123456', vat_registered: false, vat_number: null,
      region: region(locale), city: L(locale, 'الرياض', 'Riyadh'),
      national_address: { building_number: null, street: null, district: null, postal_code: null, additional_number: null, short_address: null },
      website: null, email: 'info@demo.bafo.test', phone: '+966501234567', logo_url: null, profile_document: null, categories: [],
      visible_in_suggestions: true, status: 'active', verified: true,
      features: { api_enabled: false, auction_enabled: true, sponsorship_enabled: true },
      billing_profile_complete: true, billing_profile_missing: [], trial_available: !issuer, created_at: iso(-20_000),
    },
    membership: { id: '01jmem0000000000000000000', role: 'owner', can_award: true, can_purchase: true, status: 'active' },
    permissions: ['organization.update', 'team.manage', 'billing.view', 'billing.purchase', 'competitions.create', 'competitions.manage', 'competitions.manage_all', 'competitions.award', 'participation.submit_offers'],
    subscription: issuer ? { plan: { id: '01jplan00000000000000000pro', code: 'pro', name: L(locale, 'باقة برو', 'Pro') }, source: 'paid', status: 'active', ends_at: iso(30 * 1440), days_left: 30, total_days: 30 } : null,
    entitlements: { can_issue: issuer, seats_used: 1, seats_total: 3 },
    unread_notifications_count: 0,
  }
}

const SIX = (locale: Locale) => [
  L(locale, 'حوكمة وشفافية في جميع مراحل التفاوض', 'Full governance and transparency across negotiations'),
  L(locale, 'مزادات عكسية تقلل التكاليف وترفع الكفاءة', 'Reverse auctions that reduce costs and enhance efficiency'),
  L(locale, 'مزايدات تنافسية (تصاعدية) لبيع الأصول والفائض', 'Competitive (forward) auctions to sell assets and surplus'),
  L(locale, 'إدارة وتقييم الموردين بذكاء وسهولة', 'Smart supplier management and evaluation'),
  L(locale, 'تقارير فورية تدعم اتخاذ القرار', 'Real-time reports for informed decisions'),
  L(locale, 'تواصل مباشر مع جميع الموردين في آن واحد', 'Instantly communicate with all suppliers at once'),
]

function plans(locale: Locale) {
  const plan = (code: string, ar: string, en: string, seats: number, monthly: number, featured: boolean) => ({
    id: `01jplan0000000000000000${code.padEnd(3, '0').slice(0, 3)}`,
    code,
    name: L(locale, ar, en),
    description: null,
    features: [L(locale, `${seats} مقاعد للفريق`, `${seats} team seats`), ...SIX(locale)],
    seats,
    monthly_price_minor: monthly,
    annual_price_minor: monthly * 10,
    monthly_list_price_minor: null,
    annual_list_price_minor: monthly * 12,
    is_custom: false,
    is_featured: featured,
    is_contact_only: false,
    currency: 'SAR',
    vat_rate_bp: 1500,
  })
  return [
    plan('single', 'باقة فردية', 'Single', 1, 49_900, false),
    plan('plus', 'باقة بلس', 'Plus', 3, 129_900, true),
    plan('pro', 'باقة برو', 'Pro', 10, 299_900, false),
    {
      id: '01jplan000000000000000ent', code: 'enterprise',
      name: L(locale, 'الشركات الكبرى والجهات شبه الحكومية', 'Enterprise and semi-government'),
      description: L(locale, 'إعدادات وميزات مخصّصة، وتدريب لفريقكم، ودعم فني مخصّص. السعر حسب احتياجكم.', 'Custom settings and features, staff training and dedicated support. Priced to your needs.'),
      features: [
        L(locale, 'إعدادات مخصّصة وميزات إضافية حسب احتياجكم', 'Custom settings and extra features for your needs'),
        L(locale, 'تدريب فريق المشتريات على المنصة', 'Training for your procurement team'),
        L(locale, 'دعم فني مخصّص ومدير حساب', 'Dedicated technical support and account manager'),
        L(locale, 'التكامل مع أنظمة تخطيط الموارد (ERP)', 'ERP integration'),
      ],
      seats: null, monthly_price_minor: null, annual_price_minor: null, monthly_list_price_minor: null, annual_list_price_minor: null,
      is_custom: false, is_featured: false, is_contact_only: true, currency: 'SAR', vat_rate_bp: 1500,
    },
  ]
}

const PERMISSIONS_NONE = {
  can_edit: false, can_delete: false, can_publish: false, can_invite: false, can_extend: false, can_cancel: false,
  can_start_bafo: false, can_award: false, can_revoke_award: false, can_close_without_award: false,
  can_manage_sponsorship: false, can_comment: false, can_join: false, can_decline: false, can_submit_offer: false, can_manage_qa: false,
}

const RULES = {
  start_price_minor: 25_000_000, reserve_price_minor: null, min_step_minor: null, min_step_bps: 50, amount_granularity_minor: 100,
  must_beat: 'own', rank_visibility: 'leading_flag', show_prices: true,
  auto_extend: { enabled: true, window_seconds: 180, by_seconds: 180, max_extensions: 10 },
  final_window_minutes: null, bafo_round: { enabled: false, duration_minutes: null }, min_participants: 2,
  result_publication: 'outcome_only', issuer_live_visibility: 'blind_until_close',
}

function summary(locale: Locale, role: 'issuer' | 'participant'): string[] {
  return [
    L(locale, 'مناقصة: الأقل سعراً يفوز.', 'Tender: the lowest offer wins.'),
    L(locale, 'يعرف المتنافس هل عرضه متصدر، ويرى مبلغ العرض المتصدر.', 'Participants see whether they lead and the leading amount.'),
    role === 'issuer'
      ? L(locale, 'لن تطّلع على الأسعار أو الترتيب أو هويات أصحاب العروض قبل الإغلاق، وستظهر لك مؤشرات النشاط فقط.', 'You will not see prices, rankings or bidder identities before closing; you will see activity signals only.')
      : L(locale, 'لا يطّلع طارح المنافسة على الأسعار أو الترتيب قبل الإغلاق.', 'The issuer does not see prices or rankings before closing.'),
    L(locale, 'قد تطرأ تعديلات في وقت المنافسة، لذا نأمل متابعة الإشعارات.', 'Changes to the competition timing may occur, so please follow your notifications.'),
  ]
}

function schedule(status: string) {
  const closed = status === 'closed'
  return {
    bidding_opens_at: closed ? iso(-300) : iso(-60), scheduled_close_at: closed ? iso(-180) : iso(95), effective_close_at: closed ? iso(-177) : iso(95),
    hard_stop_at: null, final_window_starts_at: null, invitation_cutoff_at: closed ? iso(-177) : iso(95), extension_count: closed ? 1 : 0,
    published_at: iso(-600), opened_at: closed ? iso(-300) : iso(-60), closed_at: closed ? iso(-177) : null, offers_opened_at: null,
    awarded_at: null, not_awarded_at: null, cancelled_at: null,
  }
}

function issuerCompetition(locale: Locale, id: string, status: 'live' | 'closed' | 'draft') {
  const blind = status !== 'closed'
  return {
    id, reference_no: status === 'draft' ? null : 'BAFO-T-2026-000231', title: L(locale, 'توريد أجهزة حاسب محمول للفروع', 'Laptops for the branches'),
    description: L(locale, 'توريد 120 جهاز حاسب محمول مع الضمان والتوصيل.', '120 laptops with warranty and delivery.'),
    direction: 'tender', format: 'live', status, phase: status === 'live' ? 'open' : null, currency: 'SAR', price_basis: 'excl_vat',
    category: category(locale), category_other_text: null, region: region(locale),
    issuer: { id: '01jorg00000000000000issuer', name: L(locale, 'شركة الطارح', 'Issuer Co'), logo_url: null, verified: true },
    preset_code: 'tender_live_standard', rules: RULES, rules_summary: summary(locale, 'issuer'), schedule: status === 'draft' ? { ...schedule('live'), published_at: null, opened_at: null, bidding_opens_at: null, scheduled_close_at: iso(3 * 1440), effective_close_at: null, invitation_cutoff_at: null } : schedule(status),
    counts: { invitations: 5, joined: 4, declined: 0, participants_with_offers: 3, offers: 9, comments: 2, attachments: 1, unanswered_questions: 1 },
    leading_amount_minor: blind ? null : 9_800_000, issuer_view: blind ? 'blind_until_close' : 'full',
    sponsorship: null, bafo_round: null, award: null, cancellation: null, not_awarded: null,
    created_by: { type: 'user', id: '01jusr00000000000000issuer', name: 'سارة' }, source: 'web',
    permissions: { ...PERMISSIONS_NONE, can_edit: status !== 'closed', can_invite: status === 'live', can_extend: status === 'live', can_cancel: status === 'live', can_comment: true, can_manage_qa: true, can_publish: status === 'draft', can_delete: status === 'draft', can_manage_sponsorship: true, can_award: status === 'closed' },
    qa: { closes_at: null, effective_closes_at: iso(95), open: status !== 'closed' },
    viewer_role: 'issuer', live: status === 'draft' ? null : issuerLive(status), server_time: new Date().toISOString(), created_at: iso(-700), updated_at: iso(-10),
  }
}

function issuerLive(status: 'live' | 'closed') {
  const blind = status === 'live'
  return {
    v: 21, competition_id: IDS.live, direction: 'tender', status, phase: blind ? 'open' : null, server_time: new Date().toISOString(),
    bidding_opens_at: iso(-60), effective_close_at: blind ? iso(95) : iso(-177), hard_stop_at: null, extension_count: 0,
    issuer_view: blind ? 'blind_until_close' : 'full', leader: null, reserve_met: null, ranking: [],
    metrics: { offers_count: 9, participants_joined: 4, participants_with_offers: 3, invitations_count: 5, improvement_vs_start_bps: null, best_improvements_count: 5 },
    activity: [
      { seq: 9, accepted_at: iso(-2), improved_best: true },
      { seq: 8, accepted_at: iso(-6), improved_best: false },
      { seq: 7, accepted_at: iso(-9), improved_best: true },
      { seq: 6, accepted_at: iso(-14), improved_best: false },
      { seq: 5, accepted_at: iso(-21), improved_best: true },
    ],
    online_participants_count: 3, bafo: null, last_change: { kind: 'snapshot', reason: null, signal: null },
  }
}

function participantLive() {
  return {
    v: 21, competition_id: IDS.room, direction: 'tender', status: 'live', phase: 'open', server_time: new Date().toISOString(),
    bidding_opens_at: iso(-60), effective_close_at: iso(95), hard_stop_at: null, extension_count: 0, accepting_offers: true,
    start_price_minor: 25_000_000, min_step: { minor: null, bps: 50 }, amount_granularity_minor: 100,
    my_offer: { id: '01joffer000000000000000mine', seq: 6, amount_minor: 9_950_000, stage: 'live', accepted_at: iso(-14) },
    my_offers_count: 2, is_leading: false, rank: null, ranked_count: null, leading_amount_minor: 9_800_000,
    ladder: null, required_next_amount_minor: 9_900_200, bafo: null, result: null, last_change: { kind: 'snapshot', reason: null, signal: null },
  }
}

function participantCompetition(locale: Locale) {
  return {
    ...issuerCompetition(locale, IDS.room, 'live'),
    id: IDS.room, viewer_role: 'participant', rules_summary: summary(locale, 'participant'),
    permissions: { ...PERMISSIONS_NONE, can_comment: true, can_submit_offer: true },
    participation: { participant_id: '01jpar0000000000000000000', alias_no: 4, joined_at: iso(-50), terms_accepted_at: iso(-50) },
    access: { state: 'full', coverage: 'own_plan', sponsor_name: null, join_deadline: iso(95), cta: null },
    result: { outcome: null, winning_amount_minor: null }, live: participantLive(),
  }
}

function inviteeCompetition(locale: Locale) {
  const base = issuerCompetition(locale, IDS.invite, 'live')
  return {
    id: IDS.invite, reference_no: base.reference_no, title: L(locale, 'صيانة شبكات الكهرباء للمستودعات', 'Electrical maintenance for the warehouses'), direction: 'tender', format: 'live',
    status: 'live', phase: 'open', currency: 'SAR', price_basis: 'excl_vat', category: electrical(locale), region: region(locale), issuer: base.issuer,
    rules: RULES, rules_summary: summary(locale, 'participant'),
    schedule: { bidding_opens_at: iso(-60), scheduled_close_at: iso(95), effective_close_at: iso(95), invitation_cutoff_at: iso(95) },
    invitation: { id: '01jinv00000000000000noplan', status: 'viewed', join_deadline: iso(95), sent_at: iso(-120) },
    access: { state: 'plan_required', coverage: 'none', sponsor_name: null, join_deadline: iso(95), cta: 'start_trial' },
    invitation_documents: [],
    permissions: { ...PERMISSIONS_NONE, can_decline: true, can_comment: true },
    qa: { closes_at: null, effective_closes_at: iso(95), open: true },
    viewer_role: 'invitee', server_time: new Date().toISOString(),
  }
}

function reportData(locale: Locale) {
  const rows = [
    { id: 'pa', alias: 3, ar: 'شركة الريادة', en: 'Al Riyada Co.', amounts: [[-290, 11_000_000], [-250, 10_400_000], [-200, 9_950_000], [-179, 9_800_000]] },
    { id: 'pb', alias: 7, ar: 'مؤسسة دلتا', en: 'Delta Est.', amounts: [[-280, 10_900_000], [-230, 10_300_000], [-185, 9_900_000]] },
    { id: 'pc', alias: 1, ar: 'شركة النخبة', en: 'Elite Co.', amounts: [[-270, 11_500_000], [-210, 10_600_000]] },
    { id: 'pd', alias: 5, ar: 'مجموعة الأفق', en: 'Horizon Group', amounts: [[-260, 12_000_000]] },
  ]
  return {
    direction: 'tender', currency: 'SAR', start_price_minor: 12_500_000, opened_at: iso(-300), closed_at: iso(-177),
    final_ranking: rows.map((row, index) => {
      const last = row.amounts.at(-1)!
      const first = row.amounts[0]!
      return {
        participant_id: row.id, alias_no: row.alias, organization: { id: `o${row.id}`, name: L(locale, row.ar, row.en) }, rank: index + 1,
        amount_minor: last[1], first_amount_minor: first[1], change_ratio_bps: Math.round(((first[1]! - last[1]!) / first[1]!) * 10_000),
        offers_count: row.amounts.length, reached_at: iso(last[0]!), is_best: index === 0, awarded: false,
      }
    }),
    series: rows.map(row => ({ participant_id: row.id, alias_no: row.alias, points: row.amounts.map(([at, amount], index) => ({ t: iso(at!), amount_minor: amount, improved_best: index === 0 || row.id === 'pa' })) })),
    extensions: [{ at: iso(-181), kind: 'auto', new_close_at: iso(-177) }],
    summary: { offers_count: 10, participants_joined: 4, participants_with_offers: 4, improvement_vs_start_bps: 2160, best_improvements_count: 6, extension_count: 1 },
  }
}

function comments(locale: Locale) {
  return [
    { id: 'q1', parent_id: null, body: L(locale, 'هل يشمل السعر التوصيل إلى الفروع خارج الرياض؟', 'Does the price include delivery to branches outside Riyadh?'), visibility: 'private', answered_at: null, author: { kind: 'participant', alias_no: 3, organization_name: L(locale, 'شركة الريادة', 'Al Riyada Co.') }, created_at: iso(-40), replies: [] },
    {
      id: 'q2', parent_id: null, body: L(locale, 'هل يُقبل ضمان لمدة سنتين بدلاً من ثلاث؟', 'Is a two-year warranty accepted instead of three?'), visibility: 'public', answered_at: iso(-20), author: { kind: 'invitee', organization_name: L(locale, 'مؤسسة دلتا', 'Delta Est.') }, created_at: iso(-55),
      replies: [{ id: 'a2', parent_id: 'q2', body: L(locale, 'لا، الضمان ثلاث سنوات شرط أساسي.', 'No, a three-year warranty is required.'), visibility: 'public', author: { kind: 'issuer', organization_name: L(locale, 'شركة الطارح', 'Issuer Co') }, created_at: iso(-20), replies: [] }],
    },
  ]
}

function vendors(locale: Locale) {
  const tag = (id: string, ar: string, en: string) => ({ id, name: L(locale, ar, en) })
  const v = (id: string, ar: string, en: string, contact: string, email: string, cats: Array<ReturnType<typeof category>>, tags: Array<{ id: string, name: string }>) => ({
    id, name: L(locale, ar, en), name_en: null, cr_number: null, vat_number: null, email, contact_name: contact, phone: '+966551234567',
    region: region(locale), city: null, categories: cats, tags, status: 'active', linked_organization: null, source: 'web', notes: null,
    external_refs: [], created_at: iso(-5000), updated_at: iso(-100),
  })
  const elec = tag('t1', 'كهرباء', 'Electrical')
  const tech = tag('t2', 'تقنية', 'Technology')
  const approved = tag('t3', 'موردون معتمدون', 'Approved suppliers')
  return [
    v('v1', 'شركة الريادة', 'Al Riyada Co.', 'Khalid', 'sales@riyada.sa', [category(locale)], [tech, approved]),
    v('v2', 'مؤسسة دلتا', 'Delta Est.', 'Mona', 'bids@delta.sa', [electrical(locale)], [elec]),
    v('v3', 'شركة النخبة', 'Elite Co.', 'Omar', 'tenders@elite.sa', [category(locale)], [tech]),
    v('v4', 'مجموعة الأفق', 'Horizon Group', 'Faisal', 'rfq@horizon.sa', [electrical(locale), category(locale)], [elec, approved]),
  ]
}

function presets(locale: Locale) {
  const tiers = [
    ['simple', 'بسيطة', 'Simple', 'يحسّن كل متنافس عرضه بحرّية.', 'Each participant improves freely.', { must_beat: 'own', rank_visibility: 'leading_flag', show_prices: false, auto_extend: { enabled: false }, min_participants: 2 }],
    ['standard', 'قياسية', 'Standard', 'حد أدنى للتحسين 0.5% وتمديد تلقائي.', 'Minimum improvement 0.5% and auto-extend.', { must_beat: 'own', min_step_bps: 50, rank_visibility: 'leading_flag', show_prices: true, auto_extend: { enabled: true, window_seconds: 180, by_seconds: 180, max_extensions: 10 }, min_participants: 2 }],
    ['protected', 'حماية قصوى', 'Maximum protection', 'لا يرى المتنافسون ترتيبهم.', 'Participants do not see their standing.', { must_beat: 'own', min_step_bps: 100, rank_visibility: 'none', show_prices: false, auto_extend: { enabled: true, window_seconds: 300, by_seconds: 300, max_extensions: 20 }, min_participants: 2 }],
  ] as const
  return tiers.map(([tier, ar, en, dar, den, rules]) => ({ id: `preset-${tier}`, code: `tender_live_${tier}`, name: L(locale, ar, en), description: L(locale, dar, den), direction: 'tender', format: 'live', tier, rules }))
}

const page = <T>(items: T[]) => ({ data: items, meta: { pagination: { type: 'page', current_page: 1, per_page: 20, has_more: false, total: items.length, last_page: 1 }, server_time: new Date().toISOString() } })
const one = <T>(data: T, meta: Record<string, unknown> = {}) => ({ data, meta: { server_time: new Date().toISOString(), ...meta } })

const CORS = {
  'access-control-allow-origin': '*',
  'access-control-allow-headers': '*',
  'access-control-allow-methods': 'GET,POST,PUT,PATCH,DELETE,OPTIONS',
  'access-control-expose-headers': 'ETag, Idempotent-Replayed',
}

export interface MockOptions {
  role?: 'issuer' | 'supplier' | 'guest'
}

/** Answers every app API call of the page from the fixtures; returns the recorded writes. */
export async function mockApi(page_: Page, options: MockOptions = {}): Promise<{ writes: Array<{ method: string, path: string, body: unknown }> }> {
  const writes: Array<{ method: string, path: string, body: unknown }> = []
  const role = options.role ?? 'issuer'
  await page_.route(/\/api\/app\/v1\//, async (route: Route) => {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname.replace(/^.*\/api\/app\/v1/, '')
    const method = request.method()
    const locale: Locale = (request.headers()['accept-language'] ?? 'ar').startsWith('en') ? 'en' : 'ar'
    const json = (status: number, body: unknown) => route.fulfill({ status, headers: { ...CORS, 'content-type': 'application/json' }, body: JSON.stringify(body) })
    if (method === 'OPTIONS') return route.fulfill({ status: 204, headers: CORS })
    if (method !== 'GET') writes.push({ method, path, body: request.postDataJSON?.() ?? null })

    if (path === '/app-config') return json(200, one(appConfig(locale)))
    if (path === '/server-time') return json(200, one({ server_time: new Date().toISOString() }))
    if (path === '/plans') return json(200, one(plans(locale)))
    if (path === '/enterprise-leads' && method === 'POST') return json(201, one({ id: '01jlead000000000000000000001' }))
    if (role === 'guest') return json(401, { message: 'Unauthenticated.', code: 'unauthenticated', errors: {} })
    if (path === '/me') return json(200, one(me(role === 'issuer' ? 'issuer' : 'supplier', locale)))
    if (path === '/lookups') return json(200, one({ regions: [region(locale)], categories: [category(locale), electrical(locale)], close_reasons: [], presets: presets(locale) }))
    if (path === '/home') {
      return json(200, one({
        issuer: { active_competitions: 3, draft_competitions: 1, live_now: 1, awaiting_award: 1, offers_received_30d: 42 },
        participant: { pending_invitations: 1, active_participations: 2, offers_submitted_30d: 7, awards_won: 1 },
        team: { members: 2, seats_total: 3 },
        subscription: null,
        alerts: role === 'supplier' ? [{ code: 'invitations_waiting_plan', params: { count: 2 } }] : [],
        activities: [],
      }))
    }
    if (path.startsWith('/notifications/unread-count')) return json(200, one({ unread_count: 0 }))
    if (path.startsWith('/notifications')) return json(200, page([]))
    if (path === '/vendor-tags') {
      return json(200, one([
        { id: 't1', name: L(locale, 'كهرباء', 'Electrical'), vendors_count: 2, created_at: iso(-5000) },
        { id: 't2', name: L(locale, 'تقنية', 'Technology'), vendors_count: 2, created_at: iso(-5000) },
        { id: 't3', name: L(locale, 'موردون معتمدون', 'Approved suppliers'), vendors_count: 2, created_at: iso(-5000) },
      ]))
    }
    if (path === '/vendors') return json(200, page(vendors(locale)))

    const match = /^\/competitions\/([^/]+)(\/.*)?$/.exec(path)
    if (match) {
      const [, id, rest = ''] = match
      const issuerView = id === IDS.closed ? issuerCompetition(locale, id, 'closed') : id === IDS.draft ? issuerCompetition(locale, id, 'draft') : issuerCompetition(locale, id!, 'live')
      if (rest === '') {
        if (id === IDS.room) return json(200, one(participantCompetition(locale)))
        if (id === IDS.invite) return json(200, one(inviteeCompetition(locale)))
        return json(200, one(issuerView))
      }
      if (rest === '/live') return json(200, one(id === IDS.room ? participantLive() : issuerLive(id === IDS.closed ? 'closed' : 'live')))
      if (rest === '/live/heartbeat') return route.fulfill({ status: 204, headers: CORS })
      if (rest.startsWith('/offers/log')) return json(200, { data: [], meta: { last_seq: 9, has_more: false } })
      if (rest === '/my-offers') return json(200, one([]))
      if (rest === '/offers' && method === 'POST') {
        const accepted = { id: '01joffer00000000000000new', seq: 10, amount_minor: 9_900_200, stage: 'live', accepted_at: new Date().toISOString(), voided: false }
        return json(201, one({ offer: accepted, live: { ...participantLive(), v: 22, my_offer: accepted, my_offers_count: 3, is_leading: false, last_change: { kind: 'offer', reason: null, signal: 'offer_not_leading' } } }))
      }
      if (rest === '/report/data') return json(200, one(reportData(locale)))
      if (rest.startsWith('/comments')) return json(200, { ...page(comments(locale)), meta: { ...page([]).meta, qa: { closes_at: null, effective_closes_at: iso(95), open: true, can_post: true, unanswered_count: 1 } } })
      if (rest.startsWith('/attachments')) return json(200, one([]))
      if (rest.startsWith('/invitations')) return json(200, { data: [], meta: { counts: {} } })
      if (rest.startsWith('/sponsorship')) return json(200, one({ mode: 'none', max_passes: null, unit_price_minor: 20_000, vat_rate_bp: 1500, currency: 'SAR', status: 'draft', funded_passes: 0, enabled: true, counts: { pending: 0, reserved: 0, joined: 0, released: 0, unused: 0, void: 0, free_slots: 0 }, unused_count: null, voucher: null }))
      if (rest.startsWith('/suggestions')) return json(200, one([]))
      if (rest === '/report') return json(409, { message: '', code: 'report_not_available', errors: {} })
      if (rest === '/award') return json(200, one(null))
    }
    if (path === '/competitions') return json(200, page([]))
    return json(200, one(null))
  })
  return { writes }
}

/** Signs the browser in with a fake token (the mocked `/me` answers for it) and sets the theme. */
export async function startMockSession(page_: Page, baseURL: string, theme: 'light' | 'dark', signedIn = true): Promise<void> {
  const cookies = [{ name: 'bafo_theme', value: theme, url: baseURL }]
  if (signedIn) cookies.push({ name: 'bafo_token', value: 'mock-token', url: baseURL })
  await page_.context().addCookies(cookies)
  await page_.emulateMedia({ colorScheme: theme })
}
