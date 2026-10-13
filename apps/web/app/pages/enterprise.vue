<script setup lang="ts">
import { Bot, Building2, CircleCheck, FileText, GraduationCap, Headset, Network, Send, Settings2, Users } from '@lucide/vue'
import { submitEnterpriseLead } from '~/services/billing'
import { ENTERPRISE_TIMELINES, ERP_SYSTEMS, type EnterpriseAssistantFields, type EnterpriseTimeline, type ErpSystem } from '~/types/api/billing'
import type { ChoiceOption, SelectOption } from '~/types/ui'
import { prefillLeadForm } from '~/utils/enterprise-assistant'
import { ENTERPRISE_MESSAGE_MAX, emptyEnterpriseLeadForm, enterpriseLeadBody, enterpriseLeadIssues } from '~/utils/enterprise-lead'

/**
 * W44 Enterprise · `/enterprise` (public, SSR, default layout; FEEDBACK_R1 §11.2, item 17a): «بافو
 * للشركات الكبرى والجهات شبه الحكومية» with the enterprise features, and the request-a-quote form in
 * three groups (contact, procurement size, systems and timeline). Every field is optional except the
 * e-mail; money in SAR with the annual / monthly toggle; the ERP select with an "other" text; the
 * honeypot. `POST /enterprise-leads` → the thank-you state; the requester gets a confirmation e-mail.
 *
 * «مساعد بافو»: when the server has an AI driver (`features.enterprise_assistant`), the page opens on
 * the assistant chat, which gathers the same fields and sends the request once the visitor confirms
 * the summary. The form stays one click away («أفضّل تعبئة النموذج»), prefilled with what the chat
 * gathered, and takes over automatically when the assistant is unavailable or the conversation hits
 * its limit. Before the app config loads (and in SSR) the page shows the form; a visitor who starts
 * on the form stays there.
 */
const { t } = useI18n()
const { message, bind } = useErrorMessage()

useSeoMeta({
  title: () => t('enterprise.meta.title'),
  description: () => t('enterprise.meta.description'),
  ogTitle: () => t('enterprise.meta.title'),
  ogDescription: () => t('enterprise.meta.description'),
})

const FEATURES = [
  { key: 'custom', icon: Settings2 },
  { key: 'training', icon: GraduationCap },
  { key: 'support', icon: Headset },
  { key: 'users', icon: Users },
  { key: 'erp', icon: Network },
] as const

const appConfig = useAppConfigStore()

type RequestMode = 'assistant' | 'form'
type FormNotice = 'prefilled' | 'unavailable' | 'limit_reached'

/** The visitor's explicit choice; null = the default (the assistant when available). */
const preferred = ref<RequestMode | null>(null)
const assistantDown = ref(false)
const assistantSent = ref(false)
const formNotice = ref<FormNotice | null>(null)
const chatRef = ref<{ focus: () => void, fields: () => EnterpriseAssistantFields } | null>(null)
const formRef = ref<HTMLFormElement | null>(null)

const assistantAvailable = computed(() => appConfig.enterpriseAssistantEnabled && !assistantDown.value)
const mode = computed<RequestMode>(() => (assistantAvailable.value ? (preferred.value ?? 'assistant') : 'form'))
const modeOptions = computed<ChoiceOption<RequestMode>[]>(() => [
  { value: 'assistant', label: t('enterprise.assistant.mode_chat'), icon: Bot },
  { value: 'form', label: t('enterprise.assistant.mode_form'), icon: FileText },
])
const modeModel = computed<RequestMode | null>({
  get: () => mode.value,
  set: (value) => {
    if (!value || value === mode.value) return
    if (value === 'form') openForm(chatRef.value?.fields() ?? null, 'prefilled')
    else {
      preferred.value = 'assistant'
      void nextTick(() => chatRef.value?.focus())
    }
  },
})

const form = reactive(emptyEnterpriseLeadForm())

/** Switches to the form, filling its empty fields with what the assistant gathered. */
function openForm(fields: EnterpriseAssistantFields | null, notice: FormNotice): void {
  const filled = fields ? prefillLeadForm(form, fields) : []
  formNotice.value = notice === 'prefilled' && filled.length === 0 ? null : notice
  preferred.value = 'form'
  void nextTick(() => formRef.value?.querySelector<HTMLElement>('input:not([type="hidden"]):not([tabindex="-1"])')?.focus())
}

function onHandover(reason: 'unavailable' | 'limit_reached', fields: EnterpriseAssistantFields): void {
  assistantDown.value = true
  openForm(fields, reason)
}

/** A visitor who starts typing in the form before the config arrives keeps the form. */
function onFormFocus(): void {
  if (preferred.value === null) preferred.value = 'form'
}
const submitted = ref(false)
const busy = ref(false)
const sent = ref(false)
const error = ref<string | null>(null)
const serverErrors = ref<Record<string, string>>({})
const unreadable = ref<Set<string>>(new Set())

const FIELDS = [
  'company_name', 'contact_name', 'email', 'phone', 'procurement_staff_count', 'users_count', 'procurement_value_minor',
  'procurement_value_period', 'erp_system', 'erp_other', 'active_suppliers_count', 'approved_suppliers_count', 'budget_minor',
  'timeline', 'message',
] as const

const clientIssues = computed(() => (submitted.value ? enterpriseLeadIssues(form) : {}))
function fieldError(field: string): string | null {
  if (serverErrors.value[field]) return serverErrors.value[field] ?? null
  if (submitted.value && unreadable.value.has(field)) return t('common.money.invalid')
  const key = clientIssues.value[field]
  return key ? t(key, { max: ENTERPRISE_MESSAGE_MAX }) : null
}

function setUnreadable(field: string, value: boolean): void {
  const next = new Set(unreadable.value)
  if (value) next.add(field)
  else next.delete(field)
  unreadable.value = next
}

/** «(اختياري)» after every label except the e-mail. */
const optional = (key: string) => t('enterprise.form.optional', { label: t(key) })

const periodOptions = computed<ChoiceOption<'annual' | 'monthly'>[]>(() => [
  { value: 'annual', label: t('enterprise.form.period.annual') },
  { value: 'monthly', label: t('enterprise.form.period.monthly') },
])
const periodModel = computed<'annual' | 'monthly' | null>({
  get: () => form.procurement_value_period,
  set: value => value && (form.procurement_value_period = value),
})
const erpOptions = computed<SelectOption<ErpSystem>[]>(() => ERP_SYSTEMS.map(value => ({ value, label: t(`enterprise.form.erp_options.${value}`) })))
const erpModel = computed<ErpSystem | null>({
  get: () => form.erp_system,
  set: value => (form.erp_system = value),
})
const timelineOptions = computed<SelectOption<EnterpriseTimeline>[]>(() => ENTERPRISE_TIMELINES.map(value => ({ value, label: t(`enterprise.form.timeline_options.${value}`) })))
const timelineModel = computed<EnterpriseTimeline | null>({
  get: () => form.timeline,
  set: value => (form.timeline = value),
})

async function send(): Promise<void> {
  submitted.value = true
  error.value = null
  serverErrors.value = {}
  if (Object.keys(enterpriseLeadIssues(form)).length > 0 || unreadable.value.size > 0 || busy.value) return
  busy.value = true
  try {
    await submitEnterpriseLead(enterpriseLeadBody(form))
    sent.value = true
  }
  catch (cause) {
    const bound = bind(cause, [...FIELDS])
    serverErrors.value = bound.fields
    error.value = bound.unmatched[0] ?? (Object.keys(bound.fields).length > 0 ? null : message(cause))
  }
  finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col">
    <section
      class="border-b border-line bg-surface-muted"
      aria-labelledby="enterprise-title"
    >
      <div class="mx-auto grid max-w-6xl gap-10 px-4 py-12 sm:px-6 sm:py-16 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)] lg:items-center">
        <div class="flex flex-col items-start gap-5">
          <p class="inline-flex items-center gap-2 rounded-full border border-line bg-surface px-3 py-1.5 text-sm shadow-xs">
            <Building2
              :size="16"
              class="text-brand"
              aria-hidden="true"
            />
            {{ t('enterprise.hero.eyebrow') }}
          </p>
          <h1
            id="enterprise-title"
            class="text-3xl leading-tight font-bold text-balance text-fg sm:text-4xl"
          >
            {{ t('enterprise.hero.title') }}
          </h1>
          <p class="max-w-xl text-lg text-fg-muted">
            {{ t('enterprise.hero.subtitle') }}
          </p>
        </div>
        <ul
          class="grid gap-3 sm:grid-cols-2"
          :aria-label="t('enterprise.hero.features_label')"
        >
          <li
            v-for="feature in FEATURES"
            :key="feature.key"
            class="flex items-start gap-3 rounded-lg border border-line bg-surface p-4 shadow-xs"
          >
            <span
              class="flex size-9 shrink-0 items-center justify-center rounded-md bg-primary-soft text-primary-soft-fg"
              aria-hidden="true"
            >
              <component
                :is="feature.icon"
                :size="18"
              />
            </span>
            <span class="pt-1 text-sm font-semibold text-fg">{{ t(`enterprise.features.${feature.key}`) }}</span>
          </li>
        </ul>
      </div>
    </section>

    <section
      class="mx-auto w-full px-4 py-12 sm:px-6 sm:py-16"
      :class="mode === 'assistant' ? 'max-w-6xl' : 'max-w-3xl'"
      aria-labelledby="enterprise-form-title"
    >
      <h2
        id="enterprise-form-title"
        class="text-2xl font-bold text-fg"
      >
        {{ t('enterprise.form.title') }}
      </h2>
      <p class="mt-2 text-fg-muted">
        {{ mode === 'assistant' ? t('enterprise.assistant.subtitle') : t('enterprise.form.subtitle') }}
      </p>

      <UiSegmented
        v-if="assistantAvailable && !assistantSent"
        v-model="modeModel"
        :options="modeOptions"
        :label="t('enterprise.assistant.mode_label')"
        name="enterprise-request-mode"
        class="mt-6"
        data-testid="enterprise-mode"
      />

      <div
        v-if="assistantAvailable || assistantSent"
        v-show="mode === 'assistant'"
        class="mt-8"
      >
        <EnterpriseAssistantChat
          ref="chatRef"
          @use-form="fields => openForm(fields, 'prefilled')"
          @handover="onHandover"
          @sent="assistantSent = true"
        />
      </div>

      <UiCard
        v-show="mode === 'form'"
        class="mt-8"
      >
        <div
          v-if="sent"
          class="flex flex-col items-center gap-3 py-8 text-center"
          role="status"
          data-testid="enterprise-sent"
        >
          <span
            class="inline-flex size-12 items-center justify-center rounded-full bg-primary-soft text-primary-soft-fg"
            aria-hidden="true"
          >
            <CircleCheck :size="24" />
          </span>
          <p class="text-lg font-bold text-fg">
            {{ t('enterprise.form.sent_title') }}
          </p>
          <p class="text-fg-muted">
            {{ t('enterprise.form.sent_body') }}
          </p>
          <UiButton
            to="/"
            variant="secondary"
          >
            {{ t('enterprise.form.back_home') }}
          </UiButton>
        </div>
        <form
          v-else
          ref="formRef"
          class="relative flex flex-col gap-8"
          novalidate
          data-testid="enterprise-form"
          @submit.prevent="send"
          @focusin="onFormFocus"
        >
          <UiAlert
            v-if="formNotice"
            :tone="formNotice === 'prefilled' ? 'info' : 'warning'"
            :role="formNotice === 'prefilled' ? 'status' : 'alert'"
            data-testid="enterprise-form-notice"
          >
            {{ formNotice === 'prefilled' ? t('enterprise.form.prefilled') : t(`enterprise.assistant.${formNotice}`) }}
          </UiAlert>
          <UiAlert
            v-if="error"
            tone="danger"
            role="alert"
          >
            {{ error }}
          </UiAlert>

          <fieldset class="flex flex-col gap-4">
            <legend class="mb-2 text-base font-bold text-fg">
              {{ t('enterprise.form.groups.contact') }}
            </legend>
            <div class="grid gap-4 sm:grid-cols-2">
              <UiInput
                v-model="form.company_name"
                :label="optional('enterprise.form.fields.company_name')"
                :error="fieldError('company_name')"
                autocomplete="organization"
                :maxlength="200"
              />
              <UiInput
                v-model="form.contact_name"
                :label="optional('enterprise.form.fields.contact_name')"
                :error="fieldError('contact_name')"
                autocomplete="name"
                :maxlength="150"
              />
              <UiInput
                v-model="form.email"
                type="email"
                inputmode="email"
                dir="ltr"
                autocomplete="email"
                :label="t('enterprise.form.fields.email')"
                :error="fieldError('email')"
                :maxlength="255"
                required
              />
              <UiPhoneInput
                v-model="form.phone"
                :label="optional('enterprise.form.fields.phone')"
                :error="fieldError('phone')"
              />
            </div>
          </fieldset>

          <fieldset class="flex flex-col gap-4">
            <legend class="mb-2 text-base font-bold text-fg">
              {{ t('enterprise.form.groups.size') }}
            </legend>
            <div class="grid gap-4 sm:grid-cols-2">
              <UiInput
                v-model="form.procurement_staff_count"
                :label="optional('enterprise.form.fields.procurement_staff_count')"
                :error="fieldError('procurement_staff_count')"
                inputmode="numeric"
                dir="ltr"
                :maxlength="7"
              />
              <UiInput
                v-model="form.users_count"
                :label="optional('enterprise.form.fields.users_count')"
                :error="fieldError('users_count')"
                inputmode="numeric"
                dir="ltr"
                :maxlength="7"
              />
            </div>
            <div class="grid gap-4 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-end">
              <UiMoneyInput
                v-model="form.procurement_value_minor"
                :label="optional('enterprise.form.fields.procurement_value')"
                :error="fieldError('procurement_value_minor')"
                @unreadable="value => setUnreadable('procurement_value_minor', value)"
              />
              <UiSegmented
                v-model="periodModel"
                :options="periodOptions"
                :label="t('enterprise.form.period.label')"
                name="enterprise-period"
                size="sm"
              />
            </div>
            <div class="grid gap-4 sm:grid-cols-2">
              <UiInput
                v-model="form.active_suppliers_count"
                :label="optional('enterprise.form.fields.active_suppliers_count')"
                :error="fieldError('active_suppliers_count')"
                inputmode="numeric"
                dir="ltr"
                :maxlength="7"
              />
              <UiInput
                v-model="form.approved_suppliers_count"
                :label="optional('enterprise.form.fields.approved_suppliers_count')"
                :error="fieldError('approved_suppliers_count')"
                inputmode="numeric"
                dir="ltr"
                :maxlength="7"
              />
            </div>
            <UiMoneyInput
              v-model="form.budget_minor"
              :label="optional('enterprise.form.fields.budget')"
              :hint="t('enterprise.form.budget_hint')"
              :error="fieldError('budget_minor')"
              @unreadable="value => setUnreadable('budget_minor', value)"
            />
          </fieldset>

          <fieldset class="flex flex-col gap-4">
            <legend class="mb-2 text-base font-bold text-fg">
              {{ t('enterprise.form.groups.systems') }}
            </legend>
            <div class="grid gap-4 sm:grid-cols-2">
              <UiSelect
                v-model="erpModel"
                :options="erpOptions"
                :label="optional('enterprise.form.fields.erp_system')"
                :placeholder="t('common.select_placeholder')"
                :error="fieldError('erp_system')"
              />
              <UiInput
                v-if="form.erp_system === 'other'"
                v-model="form.erp_other"
                :label="t('enterprise.form.fields.erp_other')"
                :error="fieldError('erp_other')"
                :maxlength="100"
                required
              />
              <UiSelect
                v-model="timelineModel"
                :options="timelineOptions"
                :label="optional('enterprise.form.fields.timeline')"
                :placeholder="t('common.select_placeholder')"
                :error="fieldError('timeline')"
              />
            </div>
            <UiTextarea
              v-model="form.message"
              :label="optional('enterprise.form.fields.message')"
              :hint="t('enterprise.form.message_hint')"
              :error="fieldError('message')"
              :maxlength="ENTERPRISE_MESSAGE_MAX"
              :rows="5"
            />
          </fieldset>

          <AppHoneypot v-model="form.website_url" />

          <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
            <p class="text-sm text-fg-muted">
              {{ t('enterprise.form.privacy') }}
            </p>
            <UiButton
              type="submit"
              size="lg"
              :icon="Send"
              flip-icons
              :loading="busy"
            >
              {{ t('enterprise.form.submit') }}
            </UiButton>
          </div>
        </form>
      </UiCard>
    </section>
  </div>
</template>
