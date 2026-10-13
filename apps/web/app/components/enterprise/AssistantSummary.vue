<script setup lang="ts">
import { ClipboardList } from '@lucide/vue'
import type { EnterpriseAssistantFields } from '~/types/api/billing'
import { ASSISTANT_SUMMARY_FIELDS, filledAssistantFields, type AssistantSummaryField } from '~/utils/enterprise-assistant'

/**
 * «ما جمعناه حتى الآن» / "What we have so far": the lead fields «مساعد بافو» has gathered, as the
 * server validated them, with the form's labels. Updated after every reply; read-only (changes go
 * through the chat or the form).
 */
const props = defineProps<{
  fields: Readonly<EnterpriseAssistantFields>
}>()

const { t } = useI18n()
const money = useMoney()

const LABELS: Record<AssistantSummaryField, string> = {
  company_name: 'enterprise.form.fields.company_name',
  contact_name: 'enterprise.form.fields.contact_name',
  email: 'enterprise.form.fields.email',
  phone: 'enterprise.form.fields.phone',
  procurement_staff_count: 'enterprise.form.fields.procurement_staff_count',
  users_count: 'enterprise.form.fields.users_count',
  procurement_value_minor: 'enterprise.form.fields.procurement_value',
  erp_system: 'enterprise.form.fields.erp_system',
  active_suppliers_count: 'enterprise.form.fields.active_suppliers_count',
  approved_suppliers_count: 'enterprise.form.fields.approved_suppliers_count',
  budget_minor: 'enterprise.form.fields.budget',
  timeline: 'enterprise.form.fields.timeline',
  message: 'enterprise.form.fields.message',
}

/** Shown left-to-right inside `<bdi>` (CONVENTIONS §4.2: numbers, amounts and e-mails). */
const ISOLATED = new Set<AssistantSummaryField>([
  'email', 'phone', 'procurement_staff_count', 'users_count', 'procurement_value_minor', 'active_suppliers_count',
  'approved_suppliers_count', 'budget_minor',
])

const rows = computed(() => filledAssistantFields(props.fields).map(field => ({
  field,
  label: t(LABELS[field]),
  value: display(field),
  isolated: ISOLATED.has(field),
})))

function display(field: AssistantSummaryField): string {
  const f = props.fields
  switch (field) {
    case 'procurement_value_minor':
      return f.procurement_value_minor === null
        ? ''
        : money.format(f.procurement_value_minor) + (f.procurement_value_period ? ` · ${t(`enterprise.form.period.${f.procurement_value_period}`)}` : '')
    case 'budget_minor':
      return f.budget_minor === null ? '' : money.format(f.budget_minor)
    case 'erp_system':
      return f.erp_system === null
        ? ''
        : t(`enterprise.form.erp_options.${f.erp_system}`) + (f.erp_system === 'other' && f.erp_other ? `: ${f.erp_other}` : '')
    case 'timeline':
      return f.timeline === null ? '' : t(`enterprise.form.timeline_options.${f.timeline}`)
    case 'procurement_staff_count':
    case 'users_count':
    case 'active_suppliers_count':
    case 'approved_suppliers_count':
      return f[field] === null ? '' : (f[field] as number).toLocaleString('en-US')
    default:
      return String(f[field] ?? '')
  }
}
</script>

<template>
  <section
    class="flex flex-col gap-4 rounded-lg border border-line bg-surface p-5 shadow-xs"
    aria-labelledby="assistant-summary-title"
    data-testid="assistant-summary"
  >
    <div class="flex items-center justify-between gap-3">
      <h3
        id="assistant-summary-title"
        class="flex items-center gap-2 text-base font-bold text-fg"
      >
        <ClipboardList
          :size="18"
          class="text-brand"
          aria-hidden="true"
        />
        {{ t('enterprise.assistant.summary_title') }}
      </h3>
      <span class="text-xs font-semibold text-fg-muted tabular-nums">
        {{ t('enterprise.assistant.summary_progress', { filled: rows.length, total: ASSISTANT_SUMMARY_FIELDS.length }) }}
      </span>
    </div>
    <UiProgress
      :label="t('enterprise.assistant.summary_title')"
      :value="Math.round((rows.length / ASSISTANT_SUMMARY_FIELDS.length) * 100)"
    />
    <p
      v-if="rows.length === 0"
      class="text-sm text-fg-muted"
    >
      {{ t('enterprise.assistant.summary_empty') }}
    </p>
    <dl
      v-else
      class="flex flex-col divide-y divide-line"
    >
      <div
        v-for="row in rows"
        :key="row.field"
        class="flex flex-col gap-0.5 py-2 first:pt-0 last:pb-0"
        :data-field="row.field"
      >
        <dt class="text-xs font-semibold text-fg-muted">
          {{ row.label }}
        </dt>
        <dd class="text-sm break-words text-fg">
          <bdi
            v-if="row.isolated"
            class="tabular-nums"
          >{{ row.value }}</bdi>
          <span
            v-else
            class="line-clamp-4 whitespace-pre-line"
          >{{ row.value }}</span>
        </dd>
      </div>
    </dl>
  </section>
</template>
