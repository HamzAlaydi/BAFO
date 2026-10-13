<script setup lang="ts">
import { Check, Pencil, Plus, Tag, Trash2, X } from '@lucide/vue'
import { createVendorTag, deleteVendorTag, renameVendorTag } from '~/services/integrations'
import type { VendorTag } from '~/types/api/integrations'

/**
 * «إدارة الوسوم» (FEEDBACK_R1 §10.3): the organisation's tags with their supplier counts; add, rename
 * (unique per organisation, case-insensitive: 422 on `name`) and delete (the tag is removed from its
 * suppliers, after a confirmation). Every change is saved at once and reported to the parent.
 */
const props = defineProps<{ tags: VendorTag[] }>()
const emit = defineEmits<{ changed: [] }>()
const open = defineModel<boolean>('open', { default: false })

const { t } = useI18n()
const toast = useToast()
const { message } = useErrorMessage()

const newName = ref('')
const adding = ref(false)
const addError = ref<string | null>(null)
const editingId = ref<string | null>(null)
const editName = ref('')
const editError = ref<string | null>(null)
const savingId = ref<string | null>(null)
const deleteTarget = ref<VendorTag | null>(null)
const deleteOpen = ref(false)
const deleting = ref(false)
const deleteError = ref<string | null>(null)

const sorted = computed(() => [...props.tags].sort((a, b) => a.name.localeCompare(b.name)))

function errorText(error: unknown): string {
  if (error instanceof ApiError && error.isValidation) return error.fieldError('name') ?? message(error)
  return message(error)
}

async function add(): Promise<void> {
  const name = newName.value.trim()
  if (!name || adding.value) return
  adding.value = true
  addError.value = null
  try {
    await createVendorTag(name)
    newName.value = ''
    emit('changed')
  }
  catch (error) {
    addError.value = errorText(error)
  }
  finally {
    adding.value = false
  }
}

function startEdit(tag: VendorTag): void {
  editingId.value = tag.id
  editName.value = tag.name
  editError.value = null
}

async function saveEdit(tag: VendorTag): Promise<void> {
  const name = editName.value.trim()
  if (!name || savingId.value) return
  if (name === tag.name) {
    editingId.value = null
    return
  }
  savingId.value = tag.id
  editError.value = null
  try {
    await renameVendorTag(tag.id, name)
    editingId.value = null
    emit('changed')
  }
  catch (error) {
    editError.value = errorText(error)
  }
  finally {
    savingId.value = null
  }
}

function askDelete(tag: VendorTag): void {
  deleteTarget.value = tag
  deleteError.value = null
  deleteOpen.value = true
}

async function confirmDelete(): Promise<void> {
  const target = deleteTarget.value
  if (!target) return
  deleting.value = true
  deleteError.value = null
  try {
    await deleteVendorTag(target.id)
    deleteOpen.value = false
    toast.success(t('vendors.tags.deleted', { name: target.name }))
    emit('changed')
  }
  catch (error) {
    deleteError.value = message(error)
  }
  finally {
    deleting.value = false
  }
}
</script>

<template>
  <UiModal
    v-model:open="open"
    :title="t('vendors.tags.manage_title')"
    :description="t('vendors.tags.manage_body')"
    size="md"
  >
    <div
      class="flex flex-col gap-4 px-5 pb-5 sm:px-6"
      data-testid="tag-manager"
    >
      <form
        class="flex items-start gap-2"
        novalidate
        @submit.prevent="add"
      >
        <UiInput
          v-model="newName"
          class="min-w-0 flex-1"
          :label="t('vendors.tags.new_label')"
          :error="addError"
          :maxlength="60"
        />
        <UiButton
          type="submit"
          class="mt-7"
          :icon="Plus"
          :loading="adding"
          :disabled="!newName.trim()"
        >
          {{ t('vendors.tags.add') }}
        </UiButton>
      </form>

      <UiEmptyState
        v-if="sorted.length === 0"
        :icon="Tag"
        :title="t('vendors.tags.empty')"
        compact
      />
      <ul
        v-else
        class="flex flex-col divide-y divide-line rounded-md border border-line"
      >
        <li
          v-for="tag in sorted"
          :key="tag.id"
          class="flex flex-wrap items-center justify-between gap-2 px-3 py-2"
        >
          <form
            v-if="editingId === tag.id"
            class="flex min-w-0 flex-1 items-start gap-2"
            novalidate
            @submit.prevent="saveEdit(tag)"
          >
            <UiInput
              v-model="editName"
              class="min-w-0 flex-1"
              :label="t('vendors.tags.rename_label', { name: tag.name })"
              :error="editError"
              :maxlength="60"
            />
            <UiIconButton
              type="submit"
              class="mt-7"
              :icon="Check"
              :label="t('common.actions.save')"
              variant="secondary"
            />
            <UiIconButton
              class="mt-7"
              :icon="X"
              :label="t('common.actions.cancel')"
              @click="editingId = null"
            />
          </form>
          <template v-else>
            <span class="flex min-w-0 items-center gap-2">
              <Tag
                :size="16"
                class="shrink-0 text-fg-muted"
                aria-hidden="true"
              />
              <span class="truncate font-semibold text-fg">{{ tag.name }}</span>
              <span class="text-sm text-fg-muted">{{ t('vendors.tags.count', { count: tag.vendors_count }, tag.vendors_count) }}</span>
            </span>
            <span class="flex items-center gap-1">
              <UiIconButton
                :icon="Pencil"
                :label="t('vendors.tags.rename', { name: tag.name })"
                size="sm"
                @click="startEdit(tag)"
              />
              <UiIconButton
                :icon="Trash2"
                :label="t('vendors.tags.delete', { name: tag.name })"
                variant="danger-ghost"
                size="sm"
                @click="askDelete(tag)"
              />
            </span>
          </template>
        </li>
      </ul>
    </div>

    <UiConfirmDialog
      v-model:open="deleteOpen"
      :title="t('vendors.tags.delete_title')"
      :description="deleteTarget ? t('vendors.tags.delete_body', { name: deleteTarget.name }) : undefined"
      :confirm-label="t('vendors.tags.delete_confirm')"
      :busy="deleting"
      :error="deleteError"
      danger
      @confirm="confirmDelete"
    />
  </UiModal>
</template>
