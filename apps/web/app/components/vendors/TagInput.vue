<script setup lang="ts">
import { Plus, X } from '@lucide/vue'
import type { VendorTag } from '~/types/api/integrations'

/** A tag on the form: an existing organisation tag (`id`) or a new name created on save (`id = null`). */
export interface TagDraft {
  id: string | null
  name: string
}

/**
 * «وسوم خاصة بكم» (FEEDBACK_R1 §10.1): the issuer's own labels for a supplier. Type a name and press
 * Enter (or the add button): an existing tag is matched case-insensitively, anything else becomes a
 * new tag the server creates with the save (`new_tags[]`, at most 10 per save). The organisation's
 * tags are suggested as you type (native `datalist`). Each chip has a remove button; Backspace in an
 * empty field removes the last one. At most 20 tags per supplier.
 */
const props = withDefaults(defineProps<{
  label: string
  hint?: string
  error?: string | null
  /** The organisation's tags (suggestions and matching). */
  available: VendorTag[]
  max?: number
  maxNew?: number
}>(), {
  max: 20,
  maxNew: 10,
})

const model = defineModel<TagDraft[]>({ default: () => [] })
const { t } = useI18n()
const inputId = `tag-input-${useId()}`
const listId = `${inputId}-list`
const text = ref('')
const localError = ref<string | null>(null)

const suggestions = computed(() => {
  const chosen = new Set(model.value.map(tag => tag.name.toLocaleLowerCase()))
  return props.available.filter(tag => !chosen.has(tag.name.toLocaleLowerCase()))
})

function add(): void {
  const name = text.value.trim().replace(/\s+/g, ' ')
  localError.value = null
  if (!name) return
  if (name.length > 60) {
    localError.value = t('validation.max_length', { max: 60 })
    return
  }
  if (model.value.some(tag => tag.name.toLocaleLowerCase() === name.toLocaleLowerCase())) {
    text.value = ''
    return
  }
  if (model.value.length >= props.max) {
    localError.value = t('vendors.tags.max_per_vendor', { max: props.max })
    return
  }
  const existing = props.available.find(tag => tag.name.toLocaleLowerCase() === name.toLocaleLowerCase())
  if (!existing && model.value.filter(tag => tag.id === null).length >= props.maxNew) {
    localError.value = t('vendors.tags.max_new', { max: props.maxNew })
    return
  }
  model.value = [...model.value, existing ? { id: existing.id, name: existing.name } : { id: null, name }]
  text.value = ''
}

function remove(index: number): void {
  model.value = model.value.filter((_, i) => i !== index)
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Enter' || event.key === ',' || event.key === '،') {
    event.preventDefault()
    add()
  }
  else if (event.key === 'Backspace' && text.value === '' && model.value.length > 0) {
    remove(model.value.length - 1)
  }
}

const shownError = computed(() => localError.value ?? props.error ?? null)
</script>

<template>
  <div
    class="flex flex-col gap-1.5"
    data-testid="vendor-tag-input"
  >
    <label
      :for="inputId"
      class="text-sm font-semibold text-fg"
    >{{ label }}</label>
    <ul
      v-if="model.length > 0"
      class="flex flex-wrap gap-1.5"
      :aria-label="label"
    >
      <li
        v-for="(tag, index) in model"
        :key="`${tag.id ?? 'new'}-${tag.name}`"
        class="inline-flex items-center gap-1 rounded-full border border-line bg-surface-muted py-0.5 ps-2.5 pe-1 text-sm text-fg"
      >
        <span>{{ tag.name }}</span>
        <span
          v-if="tag.id === null"
          class="text-xs text-fg-muted"
        >{{ t('vendors.tags.new_badge') }}</span>
        <button
          type="button"
          class="inline-flex size-6 items-center justify-center rounded-full text-fg-muted hover:bg-surface hover:text-fg focus-visible:outline-2 focus-visible:outline-ring"
          :aria-label="t('vendors.tags.remove', { name: tag.name })"
          @click="remove(index)"
        >
          <X
            :size="14"
            aria-hidden="true"
          />
        </button>
      </li>
    </ul>
    <div class="flex gap-2">
      <input
        :id="inputId"
        v-model="text"
        type="text"
        :list="listId"
        :maxlength="60"
        autocomplete="off"
        class="h-11 min-w-0 flex-1 rounded-md border border-line-strong bg-surface px-3 text-fg placeholder:text-fg-subtle focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-ring"
        :placeholder="t('vendors.tags.placeholder')"
        :aria-invalid="shownError ? 'true' : undefined"
        :aria-describedby="`${inputId}-hint`"
        @keydown="onKeydown"
      >
      <UiIconButton
        :icon="Plus"
        :label="t('vendors.tags.add')"
        variant="secondary"
        size="lg"
        :disabled="text.trim() === ''"
        @click="add"
      />
    </div>
    <datalist :id="listId">
      <option
        v-for="tag in suggestions"
        :key="tag.id"
        :value="tag.name"
      />
    </datalist>
    <p
      :id="`${inputId}-hint`"
      class="text-sm"
      :class="shownError ? 'text-danger' : 'text-fg-muted'"
      :role="shownError ? 'alert' : undefined"
    >
      {{ shownError ?? hint ?? t('vendors.tags.hint') }}
    </p>
  </div>
</template>
