import { describe, expect, it } from 'vitest'
import {
  ASSISTANT_SUMMARY_FIELDS,
  assistantStorageKey,
  bidiSegments,
  emptyAssistantFields,
  filledAssistantFields,
  normalizeAssistantFields,
  prefillLeadForm,
} from '~/utils/enterprise-assistant'
import { emptyEnterpriseLeadForm, enterpriseLeadBody } from '~/utils/enterprise-lead'

const gathered = {
  ...emptyAssistantFields(),
  company_name: 'الشركة الوطنية للتطوير',
  contact_name: 'خالد العمري',
  email: 'procurement@national-dev.example',
  phone: '+966501234567',
  procurement_staff_count: 12,
  users_count: 25,
  procurement_value_minor: 5_000_000_000,
  procurement_value_period: 'monthly' as const,
  erp_system: 'other' as const,
  erp_other: 'Infor',
  budget_minor: 50_000_000,
  timeline: 'within_3_months' as const,
}

describe('«مساعد بافو» helpers', () => {
  it('lists the filled summary rows in form order', () => {
    expect(filledAssistantFields(emptyAssistantFields())).toEqual([])
    expect(filledAssistantFields(gathered)).toEqual([
      'company_name', 'contact_name', 'email', 'phone', 'procurement_staff_count', 'users_count', 'procurement_value_minor',
      'erp_system', 'budget_minor', 'timeline',
    ])
    expect(ASSISTANT_SUMMARY_FIELDS).toHaveLength(13)
  })

  it('keeps exactly the known fields of a server answer', () => {
    const normalized = normalizeAssistantFields({ company_name: 'x', extra: 'ignored' } as never)
    expect(normalized).toEqual({ ...emptyAssistantFields(), company_name: 'x' })
    expect(normalizeAssistantFields(null)).toEqual(emptyAssistantFields())
  })

  it('prefills the empty form with what the assistant gathered and sends it as the form would', () => {
    const form = emptyEnterpriseLeadForm()
    const filled = prefillLeadForm(form, gathered)

    expect(filled).toEqual([
      'company_name', 'contact_name', 'email', 'phone', 'procurement_staff_count', 'users_count', 'procurement_value_minor',
      'budget_minor', 'erp_system', 'erp_other', 'timeline',
    ])
    expect(enterpriseLeadBody(form)).toEqual({
      company_name: 'الشركة الوطنية للتطوير',
      contact_name: 'خالد العمري',
      email: 'procurement@national-dev.example',
      phone: '+966501234567',
      procurement_staff_count: 12,
      users_count: 25,
      procurement_value_minor: 5_000_000_000,
      procurement_value_period: 'monthly',
      erp_system: 'other',
      erp_other: 'Infor',
      active_suppliers_count: null,
      approved_suppliers_count: null,
      budget_minor: 50_000_000,
      timeline: 'within_3_months',
      message: null,
      website_url: '',
    })
  })

  it('never overwrites what the visitor typed in the form', () => {
    const form = { ...emptyEnterpriseLeadForm(), company_name: 'كتبتها بنفسي', users_count: '40', erp_system: 'sap' as const }
    const filled = prefillLeadForm(form, gathered)

    expect(form.company_name).toBe('كتبتها بنفسي')
    expect(form.users_count).toBe('40')
    expect(form.erp_system).toBe('sap')
    expect(form.erp_other).toBe('')
    expect(filled).not.toContain('company_name')
    expect(filled).not.toContain('erp_other')
  })

  it('keeps one conversation per language in the tab', () => {
    expect(assistantStorageKey('ar')).not.toBe(assistantStorageKey('en'))
  })

  it('isolates e-mails, phone numbers and amounts inside Arabic text', () => {
    expect(bidiSegments('• رقم الجوال: +966501234567')).toEqual([
      { text: '• رقم الجوال: ', isolate: false },
      { text: '+966501234567', isolate: true },
    ])
    expect(bidiSegments('البريد procurement@national-dev.example، والقيمة 50,000,000.00 ر.س')).toEqual([
      { text: 'البريد ', isolate: false },
      { text: 'procurement@national-dev.example', isolate: true },
      { text: '، والقيمة ', isolate: false },
      { text: '50,000,000.00', isolate: true },
      { text: ' ر.س', isolate: false },
    ])
    // Runs never cross a line break.
    expect(bidiSegments('12\n25').filter(part => part.isolate).map(part => part.text)).toEqual(['12', '25'])
    expect(bidiSegments('شكراً.')).toEqual([{ text: 'شكراً.', isolate: false }])
    expect(bidiSegments('')).toEqual([])
  })
})
