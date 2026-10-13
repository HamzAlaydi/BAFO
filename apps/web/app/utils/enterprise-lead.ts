/**
 * The enterprise RFQ form (FEEDBACK_R1 §11.2, W44), as pure functions: count parsing, client checks
 * mirroring the API (feedback only) and the request body. Only the e-mail is required.
 */
import type { EnterpriseLeadRequest, EnterpriseTimeline, ErpSystem } from '~/types/api/billing'
import { normalizeDigits } from './digits'
import { isEmail } from './validation'

export const ENTERPRISE_COUNT_MAX = 100_000
export const ENTERPRISE_MESSAGE_MAX = 5000

export interface EnterpriseLeadForm {
  company_name: string
  contact_name: string
  email: string
  phone: string | null
  procurement_staff_count: string
  users_count: string
  procurement_value_minor: number | null
  procurement_value_period: 'annual' | 'monthly'
  erp_system: ErpSystem | null
  erp_other: string
  active_suppliers_count: string
  approved_suppliers_count: string
  budget_minor: number | null
  timeline: EnterpriseTimeline | null
  message: string
  website_url: string
}

export function emptyEnterpriseLeadForm(): EnterpriseLeadForm {
  return {
    company_name: '',
    contact_name: '',
    email: '',
    phone: null,
    procurement_staff_count: '',
    users_count: '',
    procurement_value_minor: null,
    procurement_value_period: 'annual',
    erp_system: null,
    erp_other: '',
    active_suppliers_count: '',
    approved_suppliers_count: '',
    budget_minor: null,
    timeline: null,
    message: '',
    website_url: '',
  }
}

export const ENTERPRISE_COUNT_FIELDS = ['procurement_staff_count', 'users_count', 'active_suppliers_count', 'approved_suppliers_count'] as const
export type EnterpriseCountField = (typeof ENTERPRISE_COUNT_FIELDS)[number]

/** "12" / "١٢" / "1,200" → 12 / 12 / 1200; '' → null; anything else (or out of 0–100000) → undefined. */
export function parseEnterpriseCount(text: string): number | null | undefined {
  const cleaned = normalizeDigits(text).replace(/[\s,٬]/g, '')
  if (cleaned === '') return null
  if (!/^\d+$/.test(cleaned)) return undefined
  const value = Number(cleaned)
  return Number.isSafeInteger(value) && value <= ENTERPRISE_COUNT_MAX ? value : undefined
}

/** Field → i18n key of the problem (client feedback only; the server's 422 wins). */
export function enterpriseLeadIssues(form: EnterpriseLeadForm): Record<string, string> {
  const issues: Record<string, string> = {}
  const email = form.email.trim()
  if (!email) issues.email = 'validation.required'
  else if (!isEmail(email)) issues.email = 'validation.email'
  for (const field of ENTERPRISE_COUNT_FIELDS) {
    if (parseEnterpriseCount(form[field]) === undefined) issues[field] = 'enterprise.form.count_invalid'
  }
  if (form.erp_system === 'other' && !form.erp_other.trim()) issues.erp_other = 'validation.required'
  if (form.message.length > ENTERPRISE_MESSAGE_MAX) issues.message = 'enterprise.form.message_too_long'
  return issues
}

export function enterpriseLeadBody(form: EnterpriseLeadForm): EnterpriseLeadRequest {
  const text = (value: string) => value.trim() || null
  const count = (value: string) => parseEnterpriseCount(value) ?? null
  return {
    company_name: text(form.company_name),
    contact_name: text(form.contact_name),
    email: form.email.trim(),
    phone: form.phone,
    procurement_staff_count: count(form.procurement_staff_count),
    users_count: count(form.users_count),
    procurement_value_minor: form.procurement_value_minor,
    procurement_value_period: form.procurement_value_minor !== null ? form.procurement_value_period : null,
    erp_system: form.erp_system,
    erp_other: form.erp_system === 'other' ? text(form.erp_other) : null,
    active_suppliers_count: count(form.active_suppliers_count),
    approved_suppliers_count: count(form.approved_suppliers_count),
    budget_minor: form.budget_minor,
    timeline: form.timeline,
    message: text(form.message),
    website_url: form.website_url,
  }
}
