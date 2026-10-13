/**
 * Bidding: live snapshots, offers, BAFO round, award and report (API.md §1.6, §2.8, §2.9, §5).
 * Visibility is decided by the server (ARCHITECTURE §7.9): render only what a snapshot carries.
 */
import type { ApiFile, AppLocale, Currency, IsoDateTime, PriceBasis, Ulid } from './common'
import type { CloseReason } from './catalog'
import type { CompetitionPhase, CompetitionStatus, Coverage, Direction, ResultOutcome } from './competitions'
import type { ExternalRef } from './integrations'

export type OfferStage = 'initial' | 'live' | 'sealed' | 'bafo'
export type OfferChannel = 'web' | 'ios' | 'android' | 'api'
export type LastChangeKind = 'offer' | 'extension' | 'status' | 'bafo' | 'award' | 'void' | 'snapshot'
export type ExtensionReason = 'auto' | 'manual' | 'admin'

/**
 * Per-recipient live signal (FEEDBACK_R1 §6.1): what the change means for the viewer. Participants
 * get `became_leader`, `kept_lead`, `lost_lead` and `offer_not_leading`; the issuer `best_improved` and
 * `offer_no_improvement`. `null` for every other change and on every REST snapshot. Clients ignore
 * values they do not know.
 */
export type LiveSignal
  = | 'became_leader'
    | 'kept_lead'
    | 'lost_lead'
    | 'offer_not_leading'
    | 'best_improved'
    | 'offer_no_improvement'

export const LIVE_SIGNALS: readonly LiveSignal[] = ['became_leader', 'kept_lead', 'lost_lead', 'offer_not_leading', 'best_improved', 'offer_no_improvement']

export interface LastChange {
  kind: LastChangeKind
  /** Set for extensions only. */
  reason: ExtensionReason | null
  /** FEEDBACK_R1 §6.1. Absent from older servers; treat a missing value as `null`. */
  signal?: LiveSignal | null
}

/**
 * What the issuer may see of the offers (FEEDBACK_R1 §5.2): `blind_until_close` hides amounts,
 * ranking and bidder identities until the competition reaches `closed`; `sealed_until_close` is the
 * sealed format before the offers are opened.
 */
export type IssuerView = 'full' | 'sealed_until_close' | 'blind_until_close'

export interface OwnOffer {
  id: Ulid
  seq: number
  amount_minor: number
  stage: OfferStage
  accepted_at: IsoDateTime
}

export interface LadderEntry {
  alias_no: number
  amount_minor: number
  is_me: boolean
}

export interface ParticipantBafoState {
  shortlisted: boolean
  cutoff_at: IsoDateTime
  submitted: boolean
  reference_amount_minor: number | null
}

/** Every snapshot carries `v`; apply only when `v` > the last applied `v` (ARCHITECTURE §9.3). */
export interface VersionedSnapshot {
  v: number
  competition_id: Ulid
  server_time: IsoDateTime
}

/** `ParticipantLiveSnapshot` (API.md §2.8). */
export interface ParticipantLiveSnapshot extends VersionedSnapshot {
  direction: Direction
  status: CompetitionStatus
  phase: CompetitionPhase | null
  bidding_opens_at: IsoDateTime | null
  effective_close_at: IsoDateTime | null
  hard_stop_at: IsoDateTime | null
  extension_count: number
  /** The server would accept an offer from this participant now. */
  accepting_offers: boolean
  start_price_minor: number | null
  min_step: { minor: number | null, bps: number | null }
  amount_granularity_minor: 1 | 100
  my_offer: OwnOffer | null
  my_offers_count: number
  is_leading: boolean | null
  rank: number | null
  ranked_count: number | null
  leading_amount_minor: number | null
  ladder: LadderEntry[] | null
  /** Tender: the next offer must be ≤ it. Auction: ≥ it. */
  required_next_amount_minor: number | null
  bafo: ParticipantBafoState | null
  result: { outcome: ResultOutcome, winning_amount_minor: number | null } | null
  last_change: LastChange
}

export interface LiveLeader {
  participant_id: Ulid
  alias_no: number
  organization: { id: Ulid, name: string }
  amount_minor: number
  accepted_at: IsoDateTime
}

export interface RankingRow {
  participant_id: Ulid
  alias_no: number
  organization: { id: Ulid, name: string, logo_url: string | null }
  /** `null` while sealed and not yet unlocked. */
  current_amount_minor: number | null
  first_amount_minor: number | null
  rank: number | null
  is_leader: boolean | null
  offers_count: number
  last_offer_at: IsoDateTime | null
  submitted: boolean
  bafo: { shortlisted: boolean, submitted: boolean }
}

export interface IssuerLiveMetrics {
  offers_count: number
  participants_joined: number
  participants_with_offers: number
  invitations_count: number
  /** Server-signed: positive is better for the issuer. `null` without a start price or leader, and while blind. */
  improvement_vs_start_bps: number | null
  /** Accepted offers that improved the best offer (FEEDBACK_R1 §5.2). Absent from older servers. */
  best_improvements_count?: number
}

/** One accepted, non-voided offer without amount or bidder (FEEDBACK_R1 §5.2 `activity`). */
export interface IssuerActivityEntry {
  seq: number
  accepted_at: IsoDateTime
  improved_best: boolean
}

export interface IssuerLiveBafo {
  status: 'running' | 'ended'
  cutoff_at: IsoDateTime
  shortlist_count: number
  submitted_count: number
}

/** `IssuerLiveSnapshot` (API.md §2.8). */
export interface IssuerLiveSnapshot extends VersionedSnapshot {
  direction: Direction
  status: CompetitionStatus
  phase: CompetitionPhase | null
  bidding_opens_at: IsoDateTime | null
  effective_close_at: IsoDateTime | null
  hard_stop_at: IsoDateTime | null
  extension_count: number
  /** FEEDBACK_R1 §5.2; absent from older servers (read as `full`). */
  issuer_view?: IssuerView
  /** `null` while blind. */
  leader: LiveLeader | null
  /** Issuer only; `null` without a reserve, and while blind. */
  reserve_met: boolean | null
  /** Empty while blind. */
  ranking: RankingRow[]
  metrics: IssuerLiveMetrics
  /** The last 20 accepted offers, newest first, without amounts or bidders (both views). */
  activity?: IssuerActivityEntry[]
  online_participants_count: number
  bafo: IssuerLiveBafo | null
  last_change: LastChange
}

export type LiveSnapshot = IssuerLiveSnapshot | ParticipantLiveSnapshot

// ---------- Offers ----------

export interface SubmitOfferRequest {
  amount_minor: number
  confirm_outlier?: boolean
}

export interface AcceptedOffer extends OwnOffer {
  voided: boolean
}

export interface SubmitOfferResponse {
  offer: AcceptedOffer
  live: ParticipantLiveSnapshot
}

export interface SubmitOfferResult extends SubmitOfferResponse {
  /** `Idempotent-Replayed: true`: the server answered from the stored response. */
  replayed: boolean
}

/** `GET …/my-offers`, newest first. */
export interface MyOffer {
  id: Ulid
  seq: number
  amount_minor: number
  stage: OfferStage
  accepted_at: IsoDateTime
  voided: boolean
}

/** Issuer offer log entry (`GET …/offers/log` and realtime `offer.accepted`). */
export interface OfferLogEntry {
  id: Ulid
  seq: number
  /** `null` while the issuer is blind (FEEDBACK_R1 §5.2). */
  participant: { id: Ulid, alias_no: number, organization: { id: Ulid, name: string } } | null
  /** `null` while sealed and not yet unlocked, and while blind. */
  amount_minor: number | null
  stage: OfferStage
  accepted_at: IsoDateTime
  channel: OfferChannel
  voided: boolean
  /** The offer improved the best offer (FEEDBACK_R1 §5.2). Absent from older servers. */
  improved_best?: boolean
}

export interface OfferLogPage {
  entries: OfferLogEntry[]
  last_seq: number
  has_more: boolean
}

/** Issuer `GET …/offers`, ordered by rank. */
export interface ParticipantStandingRow {
  participant: {
    id: Ulid
    alias_no: number
    joined_at: IsoDateTime
    organization: { id: Ulid, name: string, logo_url: string | null, email: string | null, phone: string | null, cr_number: string | null }
    coverage: Coverage
  }
  current_amount_minor: number | null
  first_amount_minor: number | null
  offers_count: number
  last_offer_at: IsoDateTime | null
  rank: number | null
  is_leader: boolean | null
  /** Server-signed improvement ratio. */
  change_ratio_bps: number | null
  submitted: boolean
  bafo: { shortlisted: boolean, submitted: boolean, reference_amount_minor: number | null }
}

// ---------- BAFO round ----------

/** Issuer view (`Competition.bafo_round`). */
export interface IssuerBafoRound {
  id: Ulid
  status: 'running' | 'ended'
  starts_at: IsoDateTime
  cutoff_at: IsoDateTime
  ended_at: IsoDateTime | null
  shortlist_count: number
  submitted_count: number
}

/** Participant view (`Competition.bafo_round`). */
export interface ParticipantBafoRound {
  status: 'running' | 'ended'
  cutoff_at: IsoDateTime
  shortlisted: boolean
  submitted: boolean
}

export interface StartBafoRoundRequest {
  participant_ids: Ulid[]
  duration_minutes?: number | null
}

// ---------- Award ----------

export type ErpSyncStatus = 'not_required' | 'pending' | 'synced' | 'failed'

/** Issuer view (API.md §2.9). */
export interface Award {
  id: Ulid
  status: 'issued' | 'revoked'
  participant: {
    id: Ulid
    alias_no: number
    organization: { id: Ulid, name: string, cr_number: string | null, vat_number: string | null }
  }
  amount_minor: number
  currency: Currency
  price_basis: PriceBasis
  is_leading_offer: boolean
  rank_at_award: number | null
  reserve_met: boolean | null
  justification: { reason: CloseReason, text: string | null } | null
  message_to_winner: string | null
  internal_notes: string | null
  offer: { id: Ulid, seq: number, accepted_at: IsoDateTime }
  awarded_by: { id: Ulid, name: string } | null
  awarded_at: IsoDateTime
  revoked_at: IsoDateTime | null
  revoke_reason: string | null
  erp_sync: { status: ErpSyncStatus, message: string | null, synced_at: IsoDateTime | null, refs: ExternalRef[] }
  ledger_head_hash: string | null
  created_at: IsoDateTime
}

/** Participant view of `GET …/award`. `message_to_winner` is present for the winner only. */
export interface ParticipantAwardView {
  outcome: ResultOutcome | null
  winning_amount_minor: number | null
  message_to_winner?: string | null
}

export interface IssueAwardRequest {
  participant_id: Ulid
  justification_reason_id?: Ulid | null
  justification_text?: string | null
  confirm_reserve_not_met?: boolean
  message_to_winner?: string | null
  internal_notes?: string | null
}

// ---------- Report ----------

export interface Report {
  status: 'pending' | 'ready' | 'failed'
  locale: AppLocale
  generated_at: IsoDateTime | null
  file: ApiFile | null
}

/** One final standing of `GET …/report/data` (FEEDBACK_R1 §15.1). */
export interface ReportRankingRow {
  participant_id: Ulid
  alias_no: number
  organization: { id: Ulid, name: string }
  rank: number | null
  amount_minor: number | null
  first_amount_minor: number | null
  /** Server-signed improvement of the final amount against the first one. */
  change_ratio_bps: number | null
  offers_count: number
  reached_at: IsoDateTime | null
  is_best: boolean
  awarded: boolean
}

export interface ReportSeriesPoint {
  t: IsoDateTime
  amount_minor: number
  improved_best: boolean
}

export interface ReportSeries {
  participant_id: Ulid
  alias_no: number
  points: ReportSeriesPoint[]
}

export interface ReportExtension {
  at: IsoDateTime
  kind: ExtensionReason
  new_close_at: IsoDateTime
}

export interface ReportSummaryData {
  offers_count: number
  participants_joined: number
  participants_with_offers: number
  improvement_vs_start_bps: number | null
  best_improvements_count: number
  extension_count: number
}

/** `GET /competitions/{id}/report/data` (FEEDBACK_R1 §15.1): issuer, after the first close. */
export interface ReportData {
  direction: Direction
  currency: Currency
  start_price_minor: number | null
  opened_at: IsoDateTime | null
  closed_at: IsoDateTime | null
  final_ranking: ReportRankingRow[]
  series: ReportSeries[]
  extensions: ReportExtension[]
  summary: ReportSummaryData
  /** `meta.truncated`: the series were thinned (more than 10 000 points). */
  truncated?: boolean
}
