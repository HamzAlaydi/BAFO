/**
 * «مساعد بافو» (the enterprise AI assistant on W44), as pure functions: the empty state, the
 * «ما جمعناه حتى الآن» entries, and the prefill of the request-a-quote form from what the assistant
 * gathered (the form is always one click away, and the fallback when the assistant is unavailable).
 */
import type { EnterpriseAssistantFields } from '~/types/api/billing'
import { ENTERPRISE_COUNT_FIELDS, type EnterpriseLeadForm } from './enterprise-lead'

/** Characters per visitor message (the server's limit). */
export const ASSISTANT_MESSAGE_MAX = 2000

/** Show the remaining characters once the message is this long. */
export const ASSISTANT_COUNTER_FROM = 1800

/** Per-tab, per-language storage key of the open conversation id (resume after a reload). */
export function assistantStorageKey(locale: string): string {
  return `bafo_enterprise_assistant_${locale}`
}

export function emptyAssistantFields(): EnterpriseAssistantFields {
  return {
    company_name: null,
    contact_name: null,
    email: null,
    phone: null,
    procurement_staff_count: null,
    users_count: null,
    procurement_value_minor: null,
    procurement_value_period: null,
    erp_system: null,
    erp_other: null,
    active_suppliers_count: null,
    approved_suppliers_count: null,
    budget_minor: null,
    timeline: null,
    message: null,
  }
}

/** The rows of the summary card, in form order (the period and the ERP name ride on their main row). */
export const ASSISTANT_SUMMARY_FIELDS = [
  'company_name',
  'contact_name',
  'email',
  'phone',
  'procurement_staff_count',
  'users_count',
  'procurement_value_minor',
  'erp_system',
  'active_suppliers_count',
  'approved_suppliers_count',
  'budget_minor',
  'timeline',
  'message',
] as const satisfies readonly (keyof EnterpriseAssistantFields)[]

export type AssistantSummaryField = (typeof ASSISTANT_SUMMARY_FIELDS)[number]

/** The summary rows that have a value. */
export function filledAssistantFields(fields: EnterpriseAssistantFields): AssistantSummaryField[] {
  return ASSISTANT_SUMMARY_FIELDS.filter(field => fields[field] !== null && fields[field] !== '')
}

/** A server answer may omit keys (older servers) or carry extra ones: keep exactly ours. */
export function normalizeAssistantFields(fields: Partial<EnterpriseAssistantFields> | null | undefined): EnterpriseAssistantFields {
  const result: Record<string, unknown> = { ...emptyAssistantFields() }
  if (!fields) return result as unknown as EnterpriseAssistantFields
  for (const key of Object.keys(result) as (keyof EnterpriseAssistantFields)[]) {
    const value = fields[key]
    if (value !== undefined) result[key] = value
  }
  return result as unknown as EnterpriseAssistantFields
}

/**
 * Fills the empty parts of the form with what the assistant gathered; what the visitor already typed
 * in the form wins. Returns the fields that were filled.
 */
export function prefillLeadForm(form: EnterpriseLeadForm, fields: EnterpriseAssistantFields): string[] {
  const filled: string[] = []
  const text = (key: 'company_name' | 'contact_name' | 'email' | 'message' | 'erp_other') => {
    const value = fields[key]
    if (value && !form[key].trim()) {
      form[key] = value
      filled.push(key)
    }
  }
  text('company_name')
  text('contact_name')
  text('email')
  if (fields.phone && !form.phone) {
    form.phone = fields.phone
    filled.push('phone')
  }
  for (const key of ENTERPRISE_COUNT_FIELDS) {
    const value = fields[key]
    if (value !== null && !form[key].trim()) {
      form[key] = String(value)
      filled.push(key)
    }
  }
  if (fields.procurement_value_minor !== null && form.procurement_value_minor === null) {
    form.procurement_value_minor = fields.procurement_value_minor
    if (fields.procurement_value_period) form.procurement_value_period = fields.procurement_value_period
    filled.push('procurement_value_minor')
  }
  if (fields.budget_minor !== null && form.budget_minor === null) {
    form.budget_minor = fields.budget_minor
    filled.push('budget_minor')
  }
  if (fields.erp_system && !form.erp_system) {
    form.erp_system = fields.erp_system
    filled.push('erp_system')
  }
  if (form.erp_system === 'other') text('erp_other')
  if (fields.timeline && !form.timeline) {
    form.timeline = fields.timeline
    filled.push('timeline')
  }
  text('message')
  return filled
}

export interface BidiSegment {
  text: string
  /** A left-to-right run (an e-mail, a phone number, an amount) to wrap in `<bdi>`. */
  isolate: boolean
}

/** E-mails, then numbers with their separators and a leading `+` (phones, amounts, counts). */
const LTR_RUN = /[^\s@«»"'()]+@[^\s@«»"'()]+\.[^\s@«»"'().,،؛]+|\+?\d(?:[\d,.\- \u00A0]*\d)?/gu

/**
 * Splits a chat message into plain text and the runs to isolate (CONVENTIONS §4.2: numbers, amounts
 * and e-mails in `<bdi>`), so that `+966501234567` or `procurement@x.sa` keep their order inside
 * Arabic text.
 */
export function bidiSegments(text: string): BidiSegment[] {
  const segments: BidiSegment[] = []
  let last = 0
  for (const match of text.matchAll(LTR_RUN)) {
    const start = match.index ?? 0
    if (start > last) segments.push({ text: text.slice(last, start), isolate: false })
    segments.push({ text: match[0], isolate: true })
    last = start + match[0].length
  }
  if (last < text.length) segments.push({ text: text.slice(last), isolate: false })
  return segments
}
