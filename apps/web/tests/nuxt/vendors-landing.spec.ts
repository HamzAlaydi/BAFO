import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { makeAppConfig, makeTokenPayload } from '../fixtures/api'
import { pageOf } from '../fixtures/billing'
import { makeListItem } from '../fixtures/issuer'
import { makeVendor, makeVendorTag } from '../fixtures/integrations'
import VendorsPage from '~/pages/dashboard/vendors/index.vue'

/**
 * W25 supplier book «دليل الموردين» (FEEDBACK_R1 §10.3): core by default (`vendor_directory`), with the
 * tags and specialties rail, the simplified form (tags created on Enter), bulk «دعوة إلى منافسة…» and
 * the group invite, and the ERP-facing fields only with `integrations_api`.
 */
const integrations = vi.hoisted(() => ({
  listVendors: vi.fn(),
  createVendor: vi.fn(),
  fetchVendor: vi.fn(),
  updateVendor: vi.fn(),
  archiveVendor: vi.fn(),
  listVendorTags: vi.fn(),
  createVendorTag: vi.fn(),
  renameVendorTag: vi.fn(),
  deleteVendorTag: vi.fn(),
  createVendorImportJob: vi.fn(),
  fetchVendorImportJob: vi.fn(),
  vendorImportTemplatePath: vi.fn(),
  createImportJob: vi.fn(),
  fetchImportJob: vi.fn(),
  importTemplatePath: vi.fn(),
}))
const competitions = vi.hoisted(() => ({ listIssuerCompetitions: vi.fn(), inviteFromVendors: vi.fn() }))
const billing = vi.hoisted(() => ({ fetchPlans: vi.fn() }))
const platform = vi.hoisted(() => ({ submitContact: vi.fn(), fetchAppConfig: vi.fn(), fetchServerTime: vi.fn() }))
const catalog = vi.hoisted(() => ({ fetchLookups: vi.fn() }))
const navigate = vi.hoisted(() => vi.fn())
vi.mock('~/services/integrations', () => integrations)
vi.mock('~/services/competitions', () => competitions)
vi.mock('~/services/billing', () => billing)
vi.mock('~/services/platform', () => platform)
vi.mock('~/services/catalog', () => catalog)
mockNuxtImport('navigateTo', () => navigate)

const t = (key: string, params: Record<string, unknown> = {}, plural?: number) =>
  plural === undefined ? useNuxtApp().$i18n.t(key, params) : useNuxtApp().$i18n.t(key, params, plural)

/** vue-i18n renders a missing key as the key itself: none may reach the page. */
function expectNoRawKeys(text: string): void {
  expect(text).not.toMatch(/\b(landing|billing|integrations|vendors|common|errors|validation)\.[a-z_]+\.[a-z_]+/)
}

async function flush(times = 6): Promise<void> {
  for (let i = 0; i < times; i++) await new Promise(resolve => setTimeout(resolve, 0))
}

const ELECTRIC = makeVendorTag()
const SPECIALTY = { id: '01j9cat0000000000000000000', code: 'it_hardware', name: 'أجهزة تقنية', is_other: false, auction_allowed: true }

beforeEach(() => {
  for (const group of [integrations, competitions, billing, platform, catalog]) {
    for (const fn of Object.values(group)) fn.mockReset()
  }
  catalog.fetchLookups.mockResolvedValue({ status: 'fresh', lookups: { regions: [{ id: '01j9reg0000000000000000000', code: 'RIY', name: 'الرياض' }], categories: [SPECIALTY], close_reasons: [], presets: [] }, etag: null })
  platform.fetchServerTime.mockResolvedValue({ server_time: new Date().toISOString() })
  integrations.listVendorTags.mockResolvedValue([ELECTRIC])
  useAuthStore().setSession(makeTokenPayload())
  useAppConfigStore().config = null
  useToast().clear()
})

function button(wrapper: { findAll: (selector: string) => Array<{ text: () => string, trigger: (event: string) => Promise<void> }> }, label: string) {
  return wrapper.findAll('button').find(item => item.text().includes(label))!
}

describe('W25 supplier book', () => {
  it('is forbidden without competitions.create', async () => {
    useAuthStore().setSession(makeTokenPayload({ permissions: ['billing.view'] }))
    const wrapper = await mountSuspended(VendorsPage)
    await flush()
    expect(wrapper.text()).toContain(t('errors.forbidden'))
    expect(integrations.listVendors).not.toHaveBeenCalled()
  })

  it('lists suppliers with contact, specialties and tags in core, without the ERP fields', async () => {
    const vendor = makeVendor({ categories: [SPECIALTY], tags: [{ id: ELECTRIC.id, name: ELECTRIC.name }], linked_organization: { id: 'o', name: 'الريادة', logo_url: null, verified: true } })
    integrations.listVendors.mockResolvedValue(pageOf([vendor]))
    const wrapper = await mountSuspended(VendorsPage)
    await flush()
    const text = wrapper.text()
    expect(text).toContain(t('vendors.book.title'))
    expect(text).toContain('شركة الريادة')
    expect(text).toContain('Khalid')
    expect(text).toContain(t('vendors.linked'))
    expect(text).toContain(SPECIALTY.name)
    expect(text).toContain(ELECTRIC.name)
    // The rail: the organisation's tags with their counts, and the specialties of the book.
    expect(wrapper.findAll('[data-testid="vendors-tag-chip"]').map(chip => chip.text())).toEqual([`${ELECTRIC.name}${ELECTRIC.vendors_count}`])
    expect(wrapper.findAll('[data-testid="vendors-category-chip"]').map(chip => chip.text())).toEqual([`${SPECIALTY.name}1`])
    expect(text).not.toContain(t('vendors.refs_count', { count: 1 }, 1))
    expect(text).not.toContain('Al Riyada Co.')
    expectNoRawKeys(text)
  })

  it('shows the English name and external references with integrations_api', async () => {
    useAppConfigStore().config = makeAppConfig({}, 'full')
    integrations.listVendors.mockResolvedValue(pageOf([makeVendor()]))
    const wrapper = await mountSuspended(VendorsPage)
    await flush()
    expect(wrapper.text()).toContain('Al Riyada Co.')
    expect(wrapper.text()).toContain(t('vendors.refs_count', { count: 1 }, 1))
  })

  it('filters by tag (any-of) and invites the whole group in one click', async () => {
    integrations.listVendors.mockResolvedValue(pageOf([makeVendor({ tags: [{ id: ELECTRIC.id, name: ELECTRIC.name }] })]))
    competitions.listIssuerCompetitions.mockResolvedValue(pageOf([makeListItem({ status: 'scheduled' })]))
    competitions.inviteFromVendors.mockResolvedValue({ invitations: [], created: 2, skipped: [{ vendor_id: 'v', email: 'x@y.sa', code: 'invitation_duplicate' }] })
    const wrapper = await mountSuspended(VendorsPage, { attachTo: document.body })
    await flush()
    await wrapper.get('[data-testid="vendors-tag-chip"]').trigger('click')
    await flush()
    expect(integrations.listVendors).toHaveBeenLastCalledWith(expect.objectContaining({ tag_id: [ELECTRIC.id], status: 'active', page: 1 }))
    expect(wrapper.get('[data-testid="vendors-tag-chip"]').attributes('aria-pressed')).toBe('true')

    await wrapper.get('[data-testid="vendors-invite-group"]').trigger('click')
    await flush()
    expect(competitions.listIssuerCompetitions).toHaveBeenCalledWith(expect.objectContaining({ status: ['draft', 'scheduled', 'live'] }))
    Array.from(document.querySelectorAll('dialog[open] button')).find(item => item.textContent?.trim() === t('vendors.invite.confirm'))!.dispatchEvent(new Event('click'))
    await flush()
    expect(competitions.inviteFromVendors).toHaveBeenCalledWith(makeListItem().id, { tag_ids: [ELECTRIC.id], category_ids: [] })
    expect(useToast().toasts.value.map(toast => toast.message)).toContain(t('vendors.invite.result', { created: 2, skipped: 1 }))
    wrapper.unmount()
  })

  it('invites the selected suppliers to a competition', async () => {
    const first = makeVendor({ id: 'v1', name: 'المورد الأول' })
    const second = makeVendor({ id: 'v2', name: 'المورد الثاني', email: 'b@b.sa' })
    integrations.listVendors.mockResolvedValue(pageOf([first, second]))
    competitions.listIssuerCompetitions.mockResolvedValue(pageOf([makeListItem({ status: 'draft' })]))
    competitions.inviteFromVendors.mockResolvedValue({ invitations: [], created: 2, skipped: [] })
    const wrapper = await mountSuspended(VendorsPage, { attachTo: document.body })
    await flush()
    const boxes = wrapper.findAll('input[type="checkbox"][aria-label]')
    await boxes.find(box => box.attributes('aria-label') === t('vendors.book.select_row', { name: 'المورد الأول' }))!.setValue(true)
    await boxes.find(box => box.attributes('aria-label') === t('vendors.book.select_row', { name: 'المورد الثاني' }))!.setValue(true)
    await flush()
    expect(wrapper.get('[data-testid="vendors-selection"]').text()).toContain(t('vendors.book.selected', { count: 2 }, 2))
    await wrapper.get('[data-testid="vendors-invite-selected"]').trigger('click')
    await flush()
    Array.from(document.querySelectorAll('dialog[open] button')).find(item => item.textContent?.trim() === t('vendors.invite.confirm'))!.dispatchEvent(new Event('click'))
    await flush()
    expect(competitions.inviteFromVendors).toHaveBeenCalledWith(makeListItem().id, { vendor_ids: ['v1', 'v2'] })
    wrapper.unmount()
  })

  it('searches with a debounce and shows the no-results state', async () => {
    integrations.listVendors.mockResolvedValue(pageOf([]))
    const wrapper = await mountSuspended(VendorsPage)
    await flush()
    expect(wrapper.text()).toContain(t('vendors.book.empty_title'))
    await wrapper.get('input[type="search"]').setValue('ريادة')
    await new Promise(resolve => setTimeout(resolve, 350))
    await flush()
    expect(integrations.listVendors).toHaveBeenLastCalledWith(expect.objectContaining({ q: 'ريادة', page: 1 }))
    expect(wrapper.text()).toContain(t('vendors.no_results.title'))
  })

  it('creates a supplier with an existing tag and a new one typed with Enter, without the hidden ERP fields', async () => {
    integrations.listVendors.mockResolvedValue(pageOf([]))
    integrations.createVendor.mockResolvedValue(makeVendor({ id: 'new' }))
    const wrapper = await mountSuspended(VendorsPage, { attachTo: document.body })
    await flush()
    await button(wrapper, t('vendors.book.add')).trigger('click')
    await flush()
    const form = wrapper.get('form#vendor-form')
    await form.findAll('input')[0]!.setValue('مورد جديد')
    await form.get('input[type="email"]').setValue('new@supplier.sa')
    const tagInput = form.get('[data-testid="vendor-tag-input"] input[type="text"]')
    await tagInput.setValue('كهرباء')
    await tagInput.trigger('keydown', { key: 'Enter' })
    await tagInput.setValue('موردون معتمدون')
    await tagInput.trigger('keydown', { key: 'Enter' })
    await flush()
    expect(form.get('[data-testid="vendor-tag-input"]').text()).toContain(t('vendors.tags.new_badge'))
    await form.trigger('submit')
    await flush()
    const body = integrations.createVendor.mock.calls[0]![0]
    expect(body).toMatchObject({ name: 'مورد جديد', email: 'new@supplier.sa', tag_ids: [ELECTRIC.id], new_tags: ['موردون معتمدون'] })
    expect(body).not.toHaveProperty('status')
    expect(body).not.toHaveProperty('external_refs')
    expect(body).not.toHaveProperty('vat_number')
    wrapper.unmount()
  })

  it('offers to open the existing supplier on vendor_email_taken', async () => {
    integrations.listVendors.mockResolvedValue(pageOf([]))
    integrations.createVendor.mockRejectedValue(new ApiError({ status: 409, code: 'vendor_email_taken', message: '', errors: {}, details: { existing_id: '01j9ven0000000000000000009' } }))
    integrations.fetchVendor.mockResolvedValue(makeVendor({ id: '01j9ven0000000000000000009', name: 'الجهة الموجودة' }))
    const wrapper = await mountSuspended(VendorsPage, { attachTo: document.body })
    await flush()
    await button(wrapper, t('vendors.book.add')).trigger('click')
    await flush()
    const form = wrapper.get('form#vendor-form')
    const inputs = form.findAll('input')
    await inputs[0]!.setValue('جهة جديدة')
    await form.get('input[type="email"]').setValue('sales@riyada.sa')
    await form.trigger('submit')
    await flush()
    expect(integrations.createVendor).toHaveBeenCalledWith(expect.objectContaining({ name: 'جهة جديدة', email: 'sales@riyada.sa' }))
    expect(wrapper.text()).toContain(t('vendors.conflict.email'))
    await button(wrapper, t('vendors.conflict.open_existing')).trigger('click')
    await flush()
    expect(integrations.fetchVendor).toHaveBeenCalledWith('01j9ven0000000000000000009')
    expect(wrapper.text()).toContain(t('vendors.drawer.edit_title'))
    wrapper.unmount()
  })

  it('checks the CR format (under «تفاصيل إضافية») before sending', async () => {
    integrations.listVendors.mockResolvedValue(pageOf([]))
    const wrapper = await mountSuspended(VendorsPage, { attachTo: document.body })
    await flush()
    await button(wrapper, t('vendors.book.add')).trigger('click')
    await flush()
    const form = wrapper.get('form#vendor-form')
    await form.findAll('input')[0]!.setValue('جهة')
    await form.get('input[type="email"]').setValue('a@b.sa')
    await form.get('input[maxlength="10"]').setValue('123')
    await form.trigger('submit')
    await flush()
    expect(integrations.createVendor).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain(t('validation.cr_number'))
    wrapper.unmount()
  })

  it('opens the CSV/Excel import of the supplier book (supplier_import)', async () => {
    integrations.listVendors.mockResolvedValue(pageOf([]))
    const wrapper = await mountSuspended(VendorsPage, { attachTo: document.body })
    await flush()
    await wrapper.get('[data-testid="vendors-import"]').trigger('click')
    await flush()
    expect(document.body.textContent).toContain(t('vendors.import.title'))
    expect(document.body.textContent).toContain(t('vendors.import.template_body'))
    wrapper.unmount()
  })
})
