<script setup lang="ts">
import { ChevronDown } from '@lucide/vue'
import { createVendor, updateVendor } from '~/services/integrations'
import type { Vendor, VendorInput, VendorTag } from '~/types/api/integrations'
import type { ChoiceOption } from '~/types/ui'
import type { ExternalRefDraft } from '~/utils/integrations-display'
import type { TagDraft } from '~/components/vendors/TagInput.vue'

/**
 * `VendorDrawer` (SCREENS W25, FEEDBACK_R1 §10.1): create or edit a supplier in the issuer's book.
 *
 * Core form: name and e-mail (required), phone, contact name, «التخصصات (من فئات المنصة)», «وسوم خاصة
 * بكم» (existing tags or new names created with the save) and private notes; CR number, region and city
 * under «تفاصيل إضافية». With `integrations_api` the English name, VAT number, the blocked status and
 * the external references come back. Hidden fields are never sent, so their stored values are kept.
 * Client checks mirror the API for feedback only. `vendor_email_taken` and `external_ref_conflict`
 * (409, `details.existing_id`) offer "Open existing".
 */
const props = withDefaults(defineProps<{ vendor: Vendor | null, tags?: VendorTag[] }>(), { tags: () => [] })
const emit = defineEmits<{ saved: [vendor: Vendor, created: boolean], openExisting: [id: string] }>()
const open = defineModel<boolean>('open', { default: false })

const { t } = useI18n()
const features = useFeatures()
const { message, bind } = useErrorMessage()
/** The ERP-facing fields (FEEDBACK_R1 §10.1): English name, VAT, blocking and external references. */
const full = computed(() => features.enabled('integrations_api'))

const FIELDS = ['name', 'name_en', 'email', 'contact_name', 'phone', 'cr_number', 'vat_number', 'region_id', 'city', 'category_ids', 'tag_ids', 'new_tags', 'status', 'notes'] as const

const name = ref('')
const nameEn = ref('')
const email = ref('')
const contactName = ref('')
const phone = ref<string | null>(null)
const crNumber = ref('')
const vatNumber = ref('')
const regionId = ref<string | null>(null)
const city = ref('')
const categoryIds = ref<string[]>([])
const status = ref<'active' | 'blocked'>('active')
const notes = ref('')
const refs = ref<ExternalRefDraft[]>([])
const tagDrafts = ref<TagDraft[]>([])
const moreOpen = ref(false)

const submitted = ref(false)
const saving = ref(false)
const serverErrors = ref<Record<string, string>>({})
const formError = ref<string | null>(null)
const existingId = ref<string | null>(null)

function reset(vendor: Vendor | null): void {
  name.value = vendor?.name ?? ''
  nameEn.value = vendor?.name_en ?? ''
  email.value = vendor?.email ?? ''
  contactName.value = vendor?.contact_name ?? ''
  phone.value = vendor?.phone ?? null
  crNumber.value = vendor?.cr_number ?? ''
  vatNumber.value = vendor?.vat_number ?? ''
  regionId.value = vendor?.region?.id ?? null
  city.value = vendor?.city ?? ''
  categoryIds.value = vendor?.categories.map(category => category.id) ?? []
  status.value = vendor?.status === 'blocked' ? 'blocked' : 'active'
  notes.value = vendor?.notes ?? ''
  refs.value = externalRefDrafts(vendor?.external_refs ?? [])
  tagDrafts.value = (vendor?.tags ?? []).map(tag => ({ id: tag.id, name: tag.name }))
  moreOpen.value = Boolean(vendor?.cr_number || vendor?.region || vendor?.city)
  submitted.value = false
  serverErrors.value = {}
  formError.value = null
  existingId.value = null
}

watch([open, () => props.vendor], ([isOpen]) => {
  if (isOpen) reset(props.vendor)
}, { immediate: true })

const isEdit = computed(() => props.vendor !== null)

const statusOptions = computed<ChoiceOption<'active' | 'blocked'>[]>(() => [
  { value: 'active', label: t('vendors.statuses.active') },
  { value: 'blocked', label: t('vendors.statuses.blocked') },
])
const statusModel = computed<'active' | 'blocked' | null>({ get: () => status.value, set: value => value && (status.value = value) })

const clientErrors = computed((): Record<string, string | null> => {
  if (!submitted.value) return {}
  const trimmedCr = normalizeDigits(crNumber.value).trim()
  const trimmedVat = normalizeDigits(vatNumber.value).trim()
  return {
    name: !name.value.trim() ? t('validation.required') : name.value.trim().length > 200 ? t('validation.max_length', { max: 200 }) : null,
    email: !email.value.trim() ? t('validation.required') : isEmail(email.value.trim()) ? null : t('validation.email'),
    cr_number: trimmedCr && !isSaudiCrNumber(trimmedCr) ? t('validation.cr_number') : null,
    vat_number: trimmedVat && !isSaudiVatNumber(trimmedVat) ? t('validation.vat_number') : null,
  }
})

const errorFor = (field: string) => serverErrors.value[field] ?? clientErrors.value[field] ?? null

const refsInvalid = computed(() => refs.value.some(ref => !ref.system.trim() || !isExternalSystemSlug(ref.system.trim()) || !ref.type.trim() || !ref.id.trim()))

function body(): VendorInput {
  const input: VendorInput = {
    name: name.value.trim(),
    email: email.value.trim(),
    contact_name: contactName.value.trim() || null,
    phone: phone.value,
    cr_number: normalizeDigits(crNumber.value).trim() || null,
    region_id: regionId.value,
    city: city.value.trim() || null,
    category_ids: categoryIds.value,
    tag_ids: tagDrafts.value.filter(tag => tag.id !== null).map(tag => tag.id as string),
    new_tags: tagDrafts.value.filter(tag => tag.id === null).map(tag => tag.name),
    notes: notes.value.trim() || null,
  }
  if (full.value) {
    input.name_en = nameEn.value.trim() || null
    input.vat_number = normalizeDigits(vatNumber.value).trim() || null
    input.status = status.value
    input.external_refs = externalRefsPayload(refs.value)
  }
  return input
}

async function submit(): Promise<void> {
  submitted.value = true
  serverErrors.value = {}
  formError.value = null
  existingId.value = null
  if (Object.values(clientErrors.value).some(Boolean) || (full.value && refsInvalid.value) || saving.value) return
  saving.value = true
  try {
    const saved = props.vendor ? await updateVendor(props.vendor.id, body()) : await createVendor(body())
    emit('saved', saved, !props.vendor)
    open.value = false
  }
  catch (error) {
    if (error instanceof ApiError && (error.code === 'vendor_email_taken' || error.code === 'external_ref_conflict')) {
      formError.value = t(error.code === 'vendor_email_taken' ? 'vendors.conflict.email' : 'vendors.conflict.ref')
      const id = error.detailString('existing_id')
      existingId.value = id && id !== props.vendor?.id ? id : null
      if (error.code === 'vendor_email_taken') serverErrors.value = { email: t('vendors.conflict.email') }
      return
    }
    const refPaths = error instanceof ApiError ? Object.keys(error.errors).filter(path => path.startsWith('external_refs')) : []
    const bound = bind(error, [...FIELDS, ...refPaths], arrayAliases(error, 'category_ids'))
    serverErrors.value = bound.fields
    formError.value = bound.unmatched[0] ?? (Object.keys(bound.fields).length > 0 ? null : message(error))
  }
  finally {
    saving.value = false
  }
}

function openExisting(): void {
  if (existingId.value) emit('openExisting', existingId.value)
}
</script>

<template>
  <UiDrawer
    v-model:open="open"
    :title="isEdit ? t('vendors.drawer.edit_title') : t('vendors.drawer.create_title')"
    :description="t('vendors.drawer.description')"
    size="lg"
    :dismissible="!saving"
  >
    <form
      id="vendor-form"
      class="flex flex-col gap-6 px-5 py-4"
      novalidate
      @submit.prevent="submit"
    >
      <UiAlert
        v-if="formError"
        tone="danger"
        role="alert"
      >
        {{ formError }}
        <UiButton
          v-if="existingId"
          class="mt-2"
          size="sm"
          variant="secondary"
          @click="openExisting"
        >
          {{ t('vendors.conflict.open_existing') }}
        </UiButton>
      </UiAlert>

      <section class="flex flex-col gap-4">
        <h3 class="text-sm font-bold text-fg">
          {{ t('vendors.drawer.sections.identity') }}
        </h3>
        <UiInput
          v-model="name"
          :label="t('vendors.fields.name')"
          :error="errorFor('name')"
          :maxlength="200"
          required
        />
        <UiInput
          v-if="full"
          v-model="nameEn"
          :label="t('vendors.fields.name_en')"
          :error="errorFor('name_en')"
          dir="ltr"
          :maxlength="200"
        />
        <UiInput
          v-if="full"
          v-model="vatNumber"
          :label="t('vendors.fields.vat_number')"
          :hint="t('organization.fields.vat_number_hint')"
          :error="errorFor('vat_number')"
          inputmode="numeric"
          dir="ltr"
          :maxlength="15"
        />
        <UiSegmented
          v-if="full"
          v-model="statusModel"
          :options="statusOptions"
          :label="t('vendors.fields.status')"
          :hint="t('vendors.status_hint')"
          :error="errorFor('status')"
        />
      </section>

      <section class="flex flex-col gap-4">
        <h3 class="text-sm font-bold text-fg">
          {{ t('vendors.drawer.sections.contact') }}
        </h3>
        <UiInput
          v-model="email"
          type="email"
          inputmode="email"
          dir="ltr"
          autocomplete="off"
          :label="t('vendors.fields.email')"
          :hint="t('vendors.email_hint')"
          :error="errorFor('email')"
          :maxlength="255"
          required
        />
        <UiInput
          v-model="contactName"
          :label="t('vendors.fields.contact_name')"
          :error="errorFor('contact_name')"
          :maxlength="150"
        />
        <UiPhoneInput
          v-model="phone"
          :label="t('vendors.fields.phone')"
          :error="errorFor('phone')"
        />
      </section>

      <section class="flex flex-col gap-4">
        <h3 class="text-sm font-bold text-fg">
          {{ t('vendors.drawer.sections.specialties') }}
        </h3>
        <OrganizationCategoryPicker
          v-model="categoryIds"
          :label="t('vendors.fields.specialties')"
          :error="errorFor('category_ids')"
        />
        <VendorsTagInput
          v-model="tagDrafts"
          :label="t('vendors.fields.tags')"
          :available="tags"
          :error="errorFor('tag_ids') ?? errorFor('new_tags')"
        />
      </section>

      <section class="flex flex-col rounded-md border border-line">
        <button
          type="button"
          class="flex min-h-12 w-full items-center justify-between gap-3 px-4 text-start text-sm font-bold text-fg focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring"
          :aria-expanded="moreOpen"
          @click="moreOpen = !moreOpen"
        >
          {{ t('vendors.drawer.sections.more') }}
          <ChevronDown
            :size="18"
            class="shrink-0 text-fg-muted transition-transform"
            :class="moreOpen && 'rotate-180'"
            aria-hidden="true"
          />
        </button>
        <div
          v-show="moreOpen"
          class="flex flex-col gap-4 px-4 pb-4"
        >
          <UiInput
            v-model="crNumber"
            :label="t('vendors.fields.cr_number')"
            :hint="t('organization.fields.cr_number_hint')"
            :error="errorFor('cr_number')"
            inputmode="numeric"
            dir="ltr"
            :maxlength="10"
          />
          <div class="grid gap-4 sm:grid-cols-2">
            <OrganizationRegionSelect
              v-model="regionId"
              :label="t('vendors.fields.region')"
              :error="errorFor('region_id')"
            />
            <UiInput
              v-model="city"
              :label="t('vendors.fields.city')"
              :error="errorFor('city')"
              :maxlength="100"
            />
          </div>
        </div>
      </section>

      <VendorsExternalRefsEditor
        v-if="full"
        v-model="refs"
        :errors="serverErrors"
        :show-errors="submitted"
      />

      <UiTextarea
        v-model="notes"
        :label="t('vendors.fields.notes')"
        :hint="t('vendors.notes_hint')"
        :error="errorFor('notes')"
        :rows="3"
        :maxlength="2000"
      />
    </form>
    <template #footer>
      <UiButton
        type="submit"
        form="vendor-form"
        :loading="saving"
      >
        {{ isEdit ? t('vendors.drawer.submit_edit') : t('vendors.drawer.submit_create') }}
      </UiButton>
      <UiButton
        variant="secondary"
        :disabled="saving"
        @click="open = false"
      >
        {{ t('common.actions.cancel') }}
      </UiButton>
    </template>
  </UiDrawer>
</template>
