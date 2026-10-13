<script setup lang="ts">
import { Archive, BadgeCheck, Contact, EllipsisVertical, FileDown, FileUp, Pencil, Plus, RotateCcw, SearchX, Send, Tags, X } from '@lucide/vue'
import { archiveVendor, fetchVendor, listVendors, listVendorTags, updateVendor } from '~/services/integrations'
import type { PagePagination } from '~/types/api/common'
import type { InviteFromVendorsRequest } from '~/types/api/competitions'
import type { Vendor, VendorStatus, VendorTag } from '~/types/api/integrations'
import type { MenuEntry, SelectOption, TableColumn } from '~/types/ui'

/**
 * W25 Supplier book «دليل الموردين» · `/dashboard/vendors` (`competitions.create`; SCREENS §2.4,
 * FEEDBACK_R1 §10.3; `vendor_directory` is core):
 *
 * - a filter rail (stacked above the list on small screens): search (name, contact, e-mail, phone),
 *   the issuer's own tags and the platform specialties as toggle chips with counts (any-of), and the
 *   status (active or archived; blocked only with `integrations_api`);
 * - the list: name, contact, e-mail, phone, specialties and tags, with a row menu (edit, archive,
 *   restore) and checkboxes for «دعوة إلى منافسة…» (`POST …/invitations/from-vendors`);
 * - with a tag or specialty filter on, «دعوة هذه المجموعة إلى منافسة…» invites the whole group;
 * - add and edit in `VendorDrawer` (tags created on Enter), the tag manager, and the CSV/Excel import
 *   (`supplier_import`), the practical path for lists from other sources (item 21).
 */
definePageMeta({ layout: 'dashboard', middleware: ['auth', 'feature'], feature: 'vendor_directory' })

const { t } = useI18n()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()
const toast = useToast()
const locale = useAppLocale()
const lookups = useLookupsStore()
const features = useFeatures()
const { message } = useErrorMessage()

useSeoMeta({ title: () => t('vendors.book.title') })

const allowed = computed(() => auth.can('competitions.create'))
const canIntegrate = computed(() => auth.can('integrations.manage'))
const full = computed(() => features.enabled('integrations_api'))
const canImport = computed(() => features.enabled('supplier_import'))

type StatusFilter = 'all' | VendorStatus
const initialStatus = queryString(route.query.status)
const statusChoices = computed<StatusFilter[]>(() => (full.value ? ['active', 'blocked', 'archived', 'all'] : ['active', 'archived', 'all']))

function listParam(value: unknown): string[] {
  const raw = queryString(value)
  return raw ? raw.split(',').filter(Boolean) : []
}

const q = ref(queryString(route.query.q) ?? '')
const statusFilter = ref<StatusFilter>(initialStatus && ['all', 'active', 'blocked', 'archived'].includes(initialStatus) ? initialStatus as StatusFilter : 'active')
const tagIds = ref<string[]>(listParam(route.query.tag_id))
const categoryIds = ref<string[]>(listParam(route.query.category_id))
const page = ref(parsePositiveInt(route.query.page) ?? 1)

const vendors = ref<Vendor[]>([])
const pagination = ref<PagePagination | null>(null)
const loading = ref(true)
const loadError = ref<unknown>(null)
const busyId = ref<string | null>(null)
const drawerOpen = ref(false)
const editing = ref<Vendor | null>(null)
const archiveTarget = ref<Vendor | null>(null)
const archiveOpen = ref(false)
const archiving = ref(false)
const archiveError = ref<string | null>(null)
const tags = ref<VendorTag[]>([])
const tagManagerOpen = ref(false)
const importOpen = ref(false)
const selected = ref<Set<string>>(new Set())
const inviteOpen = ref(false)
const inviteRequest = ref<InviteFromVendorsRequest>({})
const inviteCount = ref<number | null>(null)

/** Specialty counts from the active book (complete only when the book fits one page of 100). */
const categoryFacets = ref<Array<{ id: string, name: string, count: number | null }>>([])

const filtered = computed(() => Boolean(q.value || statusFilter.value !== 'active' || tagIds.value.length || categoryIds.value.length))
const groupFiltered = computed(() => tagIds.value.length > 0 || categoryIds.value.length > 0)

let seq = 0
async function load(): Promise<void> {
  if (!allowed.value) return
  const current = ++seq
  loading.value = true
  loadError.value = null
  try {
    const result = await listVendors({
      q: q.value || undefined,
      status: statusFilter.value === 'all' ? undefined : statusFilter.value,
      tag_id: tagIds.value.length ? tagIds.value : undefined,
      category_id: categoryIds.value.length ? categoryIds.value : undefined,
      page: page.value,
    })
    if (current !== seq) return
    vendors.value = result.items
    pagination.value = result.pagination
  }
  catch (error) {
    if (current === seq) loadError.value = error
  }
  finally {
    if (current === seq) loading.value = false
  }
}

async function loadTags(): Promise<void> {
  try {
    tags.value = await listVendorTags()
  }
  catch {
    // The rail simply shows no tags; the list still works.
  }
}

async function loadFacets(): Promise<void> {
  try {
    const result = await listVendors({ status: 'active', per_page: 100 })
    const complete = !result.pagination.has_more
    const counts = new Map<string, { id: string, name: string, count: number }>()
    for (const vendor of result.items) {
      for (const category of vendor.categories) {
        const entry = counts.get(category.id) ?? { id: category.id, name: category.name, count: 0 }
        entry.count += 1
        counts.set(category.id, entry)
      }
    }
    categoryFacets.value = [...counts.values()]
      .sort((a, b) => b.count - a.count || a.name.localeCompare(b.name))
      .map(entry => ({ ...entry, count: complete ? entry.count : null }))
  }
  catch {
    categoryFacets.value = []
  }
}

onMounted(() => {
  if (!allowed.value) return
  lookups.ensureLoaded().catch(() => {})
  void load()
  void loadTags()
  void loadFacets()
})

function syncQuery(): void {
  void router.replace({
    query: {
      q: q.value || undefined,
      status: statusFilter.value === 'active' ? undefined : statusFilter.value,
      tag_id: tagIds.value.length ? tagIds.value.join(',') : undefined,
      category_id: categoryIds.value.length ? categoryIds.value.join(',') : undefined,
      page: page.value > 1 ? String(page.value) : undefined,
    },
  })
}

watch([q, statusFilter, tagIds, categoryIds], () => {
  selected.value = new Set()
  if (page.value !== 1) {
    page.value = 1
    return
  }
  syncQuery()
  void load()
}, { deep: true })
watch(page, () => {
  syncQuery()
  void load()
})

const pageCount = computed(() => pagination.value?.last_page ?? (pagination.value?.has_more ? page.value + 1 : page.value))

const statusOptions = computed<SelectOption<StatusFilter>[]>(() => statusChoices.value.map(value => ({
  value,
  label: value === 'all' ? t('vendors.filters.all_statuses') : t(`vendors.statuses.${value}`),
})))
const statusModel = computed<StatusFilter | null>({ get: () => statusFilter.value, set: value => (statusFilter.value = value ?? 'active') })

function toggleIn(list: readonly string[], id: string): string[] {
  return list.includes(id) ? list.filter(item => item !== id) : [...list, id]
}

function toggleTag(id: string): void {
  tagIds.value = toggleIn(tagIds.value, id)
}

function toggleCategory(id: string): void {
  categoryIds.value = toggleIn(categoryIds.value, id)
}

// Five dense columns, so the book fits next to the filter rail without scrolling sideways.
const columns = computed<TableColumn[]>(() => [
  { key: 'select', label: t('vendors.book.select_column') },
  { key: 'name', label: t('vendors.fields.name'), primary: true, class: 'min-w-40' },
  { key: 'contact', label: t('vendors.book.contact_column') },
  { key: 'groups', label: t('vendors.book.groups_column') },
  { key: 'actions', label: t('vendors.fields.actions'), align: 'end' },
])

const row = (value: unknown) => value as Vendor

const pageIds = computed(() => vendors.value.filter(vendor => vendor.status === 'active').map(vendor => vendor.id))
const allOnPage = computed(() => pageIds.value.length > 0 && pageIds.value.every(id => selected.value.has(id)))

function toggleRow(id: string, value: boolean): void {
  const next = new Set(selected.value)
  if (value) next.add(id)
  else next.delete(id)
  selected.value = next
}

function togglePage(value: boolean): void {
  const next = new Set(selected.value)
  for (const id of pageIds.value) {
    if (value) next.add(id)
    else next.delete(id)
  }
  selected.value = next
}

function rowMenu(vendor: Vendor): MenuEntry[] {
  const entries: MenuEntry[] = [{ key: 'edit', label: t('vendors.actions.edit'), icon: Pencil }]
  if (vendor.status === 'archived') entries.push({ key: 'restore', label: t('vendors.actions.restore'), icon: RotateCcw })
  else entries.push({ type: 'separator', key: 'sep' }, { key: 'archive', label: t('vendors.actions.archive'), icon: Archive, danger: true })
  return entries
}

function openCreate(): void {
  editing.value = null
  drawerOpen.value = true
}

function onRowAction(vendor: Vendor, key: string): void {
  if (key === 'edit') {
    editing.value = vendor
    drawerOpen.value = true
  }
  else if (key === 'restore') void restore(vendor)
  else if (key === 'archive') {
    archiveTarget.value = vendor
    archiveError.value = null
    archiveOpen.value = true
  }
}

function upsert(vendor: Vendor): void {
  const exists = vendors.value.some(item => item.id === vendor.id)
  vendors.value = exists ? vendors.value.map(item => (item.id === vendor.id ? vendor : item)) : [vendor, ...vendors.value]
}

function onSaved(vendor: Vendor, created: boolean): void {
  upsert(vendor)
  toast.success(created ? t('vendors.toasts.created', { name: vendorDisplayName(vendor, locale.value) }) : t('vendors.toasts.updated'))
  void loadTags()
  void loadFacets()
  if (created) void load()
}

async function onOpenExisting(id: string): Promise<void> {
  try {
    editing.value = await fetchVendor(id)
    drawerOpen.value = true
  }
  catch (error) {
    toast.error(message(error))
  }
}

async function restore(vendor: Vendor): Promise<void> {
  busyId.value = vendor.id
  try {
    upsert(await updateVendor(vendor.id, { status: 'active' }))
    toast.success(t('vendors.toasts.restored', { name: vendorDisplayName(vendor, locale.value) }))
    void load()
  }
  catch (error) {
    toast.error(message(error))
  }
  finally {
    busyId.value = null
  }
}

async function confirmArchive(): Promise<void> {
  const target = archiveTarget.value
  if (!target) return
  archiving.value = true
  archiveError.value = null
  try {
    upsert(await archiveVendor(target.id))
    archiveOpen.value = false
    toast.success(t('vendors.toasts.archived', { name: vendorDisplayName(target, locale.value) }))
    void load()
    void loadFacets()
  }
  catch (error) {
    archiveError.value = message(error)
  }
  finally {
    archiving.value = false
  }
}

function clearFilters(): void {
  q.value = ''
  statusFilter.value = 'active'
  tagIds.value = []
  categoryIds.value = []
}

function inviteSelected(): void {
  inviteRequest.value = { vendor_ids: [...selected.value] }
  inviteCount.value = selected.value.size
  inviteOpen.value = true
}

function inviteGroup(): void {
  inviteRequest.value = { tag_ids: [...tagIds.value], category_ids: [...categoryIds.value] }
  inviteCount.value = pagination.value?.total ?? null
  inviteOpen.value = true
}

function onInvited(): void {
  selected.value = new Set()
}

function onTagsChanged(): void {
  void loadTags()
  void load()
}

function onImported(): void {
  void load()
  void loadTags()
  void loadFacets()
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <UiPageHeader
      :title="t('vendors.book.title')"
      :description="t('vendors.book.subtitle')"
    >
      <template
        v-if="allowed"
        #actions
      >
        <UiButton
          v-if="canImport"
          variant="secondary"
          :icon="FileUp"
          data-testid="vendors-import"
          @click="importOpen = true"
        >
          {{ t('vendors.actions.import') }}
        </UiButton>
        <UiButton
          v-if="canIntegrate && features.enabled('csv_import_export')"
          variant="secondary"
          :icon="FileDown"
          :to="{ path: '/dashboard/integrations/exports', query: { type: 'vendors' } }"
        >
          {{ t('vendors.actions.export') }}
        </UiButton>
        <UiButton
          variant="secondary"
          :icon="Tags"
          data-testid="vendors-manage-tags"
          @click="tagManagerOpen = true"
        >
          {{ t('vendors.tags.manage') }}
        </UiButton>
        <UiButton
          :icon="Plus"
          @click="openCreate"
        >
          {{ t('vendors.book.add') }}
        </UiButton>
      </template>
    </UiPageHeader>

    <UiForbiddenState v-if="!allowed" />

    <div
      v-else
      class="grid grid-cols-1 gap-6 lg:grid-cols-[16rem_minmax(0,1fr)] lg:items-start"
    >
      <aside
        class="flex flex-col gap-5 rounded-lg border border-line bg-surface p-4 lg:sticky lg:top-20"
        :aria-label="t('vendors.book.filters_label')"
        data-testid="vendors-rail"
      >
        <UiSearchInput
          v-model="q"
          :label="t('vendors.book.search')"
          :placeholder="t('vendors.book.search')"
        />

        <section class="flex flex-col gap-2">
          <h2 class="flex items-center justify-between gap-2 text-sm font-bold text-fg">
            {{ t('vendors.fields.tags') }}
            <button
              type="button"
              class="text-xs font-semibold text-link hover:underline focus-visible:outline-2 focus-visible:outline-ring"
              @click="tagManagerOpen = true"
            >
              {{ t('vendors.tags.manage_short') }}
            </button>
          </h2>
          <p
            v-if="tags.length === 0"
            class="text-sm text-fg-muted"
          >
            {{ t('vendors.tags.rail_empty') }}
          </p>
          <div
            v-else
            class="flex flex-wrap gap-1.5"
          >
            <button
              v-for="tag in tags"
              :key="tag.id"
              type="button"
              class="inline-flex min-h-9 items-center gap-1.5 rounded-full border px-3 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
              :class="tagIds.includes(tag.id) ? 'border-primary bg-primary-soft text-primary-soft-fg' : 'border-line bg-surface text-fg hover:bg-surface-muted'"
              :aria-pressed="tagIds.includes(tag.id) ? 'true' : 'false'"
              data-testid="vendors-tag-chip"
              @click="toggleTag(tag.id)"
            >
              <span>{{ tag.name }}</span>
              <span class="text-xs text-fg-muted tabular-nums">{{ tag.vendors_count }}</span>
            </button>
          </div>
        </section>

        <section
          v-if="categoryFacets.length > 0"
          class="flex flex-col gap-2"
        >
          <h2 class="text-sm font-bold text-fg">
            {{ t('vendors.fields.specialties') }}
          </h2>
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="category in categoryFacets"
              :key="category.id"
              type="button"
              class="inline-flex min-h-9 items-center gap-1.5 rounded-full border px-3 text-sm font-semibold transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
              :class="categoryIds.includes(category.id) ? 'border-primary bg-primary-soft text-primary-soft-fg' : 'border-line bg-surface text-fg hover:bg-surface-muted'"
              :aria-pressed="categoryIds.includes(category.id) ? 'true' : 'false'"
              data-testid="vendors-category-chip"
              @click="toggleCategory(category.id)"
            >
              <span>{{ category.name }}</span>
              <span
                v-if="category.count !== null"
                class="text-xs text-fg-muted tabular-nums"
              >{{ category.count }}</span>
            </button>
          </div>
        </section>

        <UiSelect
          v-model="statusModel"
          :options="statusOptions"
          :label="t('vendors.filters.status')"
        />

        <div
          v-if="filtered"
          class="flex flex-col gap-2 border-t border-line pt-4"
        >
          <UiButton
            v-if="groupFiltered"
            :icon="Send"
            size="sm"
            data-testid="vendors-invite-group"
            @click="inviteGroup"
          >
            {{ t('vendors.book.invite_group') }}
          </UiButton>
          <UiButton
            variant="ghost"
            size="sm"
            :icon="X"
            @click="clearFilters"
          >
            {{ t('vendors.filters.clear') }}
          </UiButton>
        </div>
      </aside>

      <section class="flex min-w-0 flex-col gap-4">
        <div
          v-if="selected.size > 0"
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-primary/40 bg-primary-soft px-4 py-3"
          data-testid="vendors-selection"
        >
          <span class="text-sm font-semibold text-primary-soft-fg">{{ t('vendors.book.selected', { count: selected.size }, selected.size) }}</span>
          <span class="flex flex-wrap gap-2">
            <UiButton
              size="sm"
              :icon="Send"
              data-testid="vendors-invite-selected"
              @click="inviteSelected"
            >
              {{ t('vendors.book.invite_selected') }}
            </UiButton>
            <UiButton
              size="sm"
              variant="ghost"
              @click="selected = new Set()"
            >
              {{ t('vendors.book.clear_selection') }}
            </UiButton>
          </span>
        </div>

        <UiCheckbox
          v-if="pageIds.length > 0"
          :model-value="allOnPage"
          :label="t('vendors.book.select_page')"
          @update:model-value="togglePage"
        />

        <UiCard
          v-if="loadError && vendors.length === 0"
          padding="none"
        >
          <UiErrorState
            :error="loadError"
            :retrying="loading"
            @retry="load"
          />
        </UiCard>

        <UiTable
          v-else
          :columns="columns"
          :rows="vendors"
          row-key="id"
          :caption="t('vendors.book.caption')"
          stack-below="xl"
          :loading="loading && vendors.length === 0"
        >
          <template #cell-select="{ row: r }">
            <input
              v-if="row(r).status === 'active'"
              type="checkbox"
              class="size-[1.125rem] accent-primary"
              :checked="selected.has(row(r).id)"
              :aria-label="t('vendors.book.select_row', { name: row(r).name })"
              @change="toggleRow(row(r).id, ($event.target as HTMLInputElement).checked)"
            >
          </template>
          <template #cell-name="{ row: r }">
            <span class="flex min-w-0 flex-col gap-0.5">
              <span class="flex flex-wrap items-center gap-2">
                <span class="font-semibold text-fg">{{ row(r).name }}</span>
                <UiBadge
                  v-if="row(r).linked_organization"
                  tone="info"
                  size="sm"
                  :icon="BadgeCheck"
                >
                  {{ t('vendors.linked') }}
                </UiBadge>
                <UiBadge
                  v-if="row(r).status !== 'active'"
                  :tone="VENDOR_STATUS_TONES[row(r).status]"
                  size="sm"
                  dot
                >
                  {{ t(`vendors.statuses.${row(r).status}`) }}
                </UiBadge>
              </span>
              <bdi
                v-if="full && row(r).name_en"
                class="text-xs text-fg-muted"
              >{{ row(r).name_en }}</bdi>
              <span
                v-if="full && row(r).external_refs.length > 0"
                class="text-xs text-fg-muted"
              >{{ t('vendors.refs_count', { count: row(r).external_refs.length }, row(r).external_refs.length) }}</span>
            </span>
          </template>
          <template #cell-contact="{ row: r }">
            <span class="flex min-w-0 flex-col gap-0.5 text-sm">
              <span
                v-if="row(r).contact_name"
                class="text-fg"
              >{{ row(r).contact_name }}</span>
              <bdi class="break-all text-fg-muted">{{ row(r).email }}</bdi>
              <bdi
                v-if="row(r).phone"
                class="whitespace-nowrap text-fg-muted"
              >{{ formatSaudiMobile(row(r).phone) }}</bdi>
            </span>
          </template>
          <template #cell-groups="{ row: r }">
            <span
              v-if="row(r).categories.length > 0 || (row(r).tags ?? []).length > 0"
              class="flex max-w-72 flex-wrap gap-1"
            >
              <UiBadge
                v-for="category in row(r).categories"
                :key="category.id"
                tone="neutral"
                size="sm"
              >
                {{ category.name }}
              </UiBadge>
              <UiBadge
                v-for="tag in row(r).tags ?? []"
                :key="tag.id"
                tone="info"
                size="sm"
                :icon="Tags"
              >
                {{ tag.name }}
              </UiBadge>
            </span>
            <span v-else>—</span>
          </template>
          <template #cell-actions="{ row: r }">
            <UiDropdownMenu
              :label="t('vendors.row_actions', { name: row(r).name })"
              :items="rowMenu(row(r))"
              trigger-class="size-11 justify-center text-fg-muted hover:bg-surface-muted hover:text-fg"
              @select="onRowAction(row(r), $event)"
            >
              <template #trigger>
                <UiSkeleton
                  v-if="busyId === row(r).id"
                  shape="circle"
                  class="size-4"
                />
                <EllipsisVertical
                  v-else
                  :size="18"
                  aria-hidden="true"
                />
                <span class="sr-only">{{ t('vendors.row_actions', { name: row(r).name }) }}</span>
              </template>
            </UiDropdownMenu>
          </template>
          <template #empty>
            <UiEmptyState
              v-if="filtered"
              :icon="SearchX"
              :title="t('vendors.no_results.title')"
              :description="t('vendors.no_results.body')"
            >
              <UiButton
                variant="secondary"
                @click="clearFilters"
              >
                {{ t('vendors.filters.clear') }}
              </UiButton>
            </UiEmptyState>
            <UiEmptyState
              v-else
              :icon="Contact"
              :title="t('vendors.book.empty_title')"
              :description="t('vendors.book.empty_body')"
            >
              <UiButton
                :icon="Plus"
                @click="openCreate"
              >
                {{ t('vendors.book.add') }}
              </UiButton>
              <UiButton
                v-if="canImport"
                variant="secondary"
                :icon="FileUp"
                @click="importOpen = true"
              >
                {{ t('vendors.actions.import') }}
              </UiButton>
            </UiEmptyState>
          </template>
        </UiTable>

        <UiPagination
          v-if="pageCount > 1"
          v-model:page="page"
          :page-count="pageCount"
        />
      </section>
    </div>

    <VendorsVendorDrawer
      v-model:open="drawerOpen"
      :vendor="editing"
      :tags="tags"
      @saved="onSaved"
      @open-existing="onOpenExisting"
    />

    <VendorsTagManager
      v-model:open="tagManagerOpen"
      :tags="tags"
      @changed="onTagsChanged"
    />

    <VendorsInviteDialog
      v-model:open="inviteOpen"
      :request="inviteRequest"
      :count="inviteCount"
      @invited="onInvited"
    />

    <UiDrawer
      v-if="canImport"
      v-model:open="importOpen"
      :title="t('vendors.import.title')"
      :description="t('vendors.import.description')"
      size="lg"
    >
      <div class="px-5 py-4">
        <IntegrationsImportWizard
          v-if="importOpen"
          source="supplier_book"
          @done="onImported"
          @close="importOpen = false"
        />
      </div>
    </UiDrawer>

    <UiConfirmDialog
      v-model:open="archiveOpen"
      :title="t('vendors.archive.title')"
      :description="archiveTarget ? t('vendors.archive.description', { name: archiveTarget.name }) : undefined"
      :confirm-label="t('vendors.archive.confirm')"
      :busy="archiving"
      :error="archiveError"
      danger
      @confirm="confirmArchive"
    />
  </div>
</template>
