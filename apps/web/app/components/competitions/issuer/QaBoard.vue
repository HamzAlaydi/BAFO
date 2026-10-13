<script setup lang="ts">
import { ArrowUp, Globe, Lock, Megaphone, MessagesSquare, Reply } from '@lucide/vue'
import { listComments, postComment, updateCommentVisibility } from '~/services/competitions'
import type { Comment, CommentAuthor, CommentFilter, CommentVisibility, IssuerCompetition, QaMeta, QaWindow } from '~/types/api/competitions'

/**
 * W18 Q&A for the **issuer** (SCREENS §2.4, FEEDBACK_R1 §9.3):
 *
 * - the filter «بلا إجابة / الكل» with the unanswered count (`meta.qa.unanswered_count`);
 * - each thread with its visibility chip: «خاص» (the issuer and the asker's company only) or «منشور
 *   للجميع». A question is private until the issuer answers it publicly (D-R1-07);
 * - the reply composer with «إجابة للجميع (يُنشر السؤال دون اسم السائل)» or «إجابة خاصة للسائل»;
 *   «نشر للجميع» publishes a private thread later (`PATCH …/comments/{id}`);
 * - announcements to every participant and invitee (always public);
 * - the room's closing date (`QaSettings`) for the owner or admin (`permissions.can_manage_qa`).
 *
 * Authors are rendered from the issuer's projection: participants as «المتنافس {n} · {company}»,
 * invitees who have not joined as «مدعو · {company}». Realtime `comment.created` inserts (de-duplicated
 * by id; replies under their parent); `qa.changed` refetches. Posting is allowed while the room is
 * open (`meta.qa.can_post`, else `permissions.can_comment`); `comments_closed` switches to read-only.
 */
const ctx = useCompetitionContext()
const { t } = useI18n()
const toast = useToast()
const { message } = useErrorMessage()
const { formatDeadline } = useDate()

const competition = computed(() => (ctx.competition.value?.viewer_role === 'issuer' ? ctx.competition.value as IssuerCompetition : null))
const closedByServer = ref(false)
const qaMeta = ref<QaMeta | null>(null)
const qaWindow = computed<QaWindow | null>(() => (qaMeta.value
  ? { closes_at: qaMeta.value.closes_at, effective_closes_at: qaMeta.value.effective_closes_at, open: qaMeta.value.open }
  : competition.value?.qa ?? null))
const canComment = computed(() => {
  if (closedByServer.value) return false
  if (qaMeta.value) return qaMeta.value.can_post
  return Boolean(competition.value?.permissions.can_comment)
})
const closeAt = computed(() => ctx.live.value?.effective_close_at ?? competition.value?.schedule.effective_close_at ?? competition.value?.schedule.scheduled_close_at ?? null)

const filter = ref<CommentFilter>('all')
const threads = ref<Comment[]>([])
const page = ref(1)
const hasMore = ref(false)
const loading = ref(true)
const loadingMore = ref(false)
const loadError = ref<unknown>(null)
const body = ref('')
const posting = ref(false)
const postError = ref<string | null>(null)
const replyOpen = ref<string | null>(null)
const replyBody = ref('')
const replyVisibility = ref<CommentVisibility>('public')
const replyBusy = ref(false)
const replyError = ref<string | null>(null)
const publishingId = ref<string | null>(null)
const replyVisibilityModel = computed<CommentVisibility | null>({
  get: () => replyVisibility.value,
  set: value => value && (replyVisibility.value = value),
})
const replyVisibilityOptions = computed(() => [
  { value: 'public' as const, label: t('qa.issuer.answer_public'), description: t('qa.issuer.answer_public_hint') },
  { value: 'private' as const, label: t('qa.issuer.answer_private'), description: t('qa.issuer.answer_private_hint') },
])
const highlighted = ref<Set<string>>(new Set())
const top = useTemplateRef<HTMLElement>('top')
const topVisible = useElementVisibility(top)
const unseen = ref(0)
let loadSeq = 0

watch(topVisible, (visible) => {
  if (visible) unseen.value = 0
})

const unanswered = computed(() => qaMeta.value?.unanswered_count ?? competition.value?.counts.unanswered_questions ?? null)
const filterOptions = computed(() => [
  { value: 'unanswered' as const, label: unanswered.value !== null ? t('qa.issuer.filter.unanswered_count', { count: unanswered.value }) : t('qa.issuer.filter.unanswered') },
  { value: 'all' as const, label: t('qa.issuer.filter.all') },
])
const filterModel = computed<CommentFilter | null>({
  get: () => filter.value,
  set: (value) => {
    if (value && value !== filter.value) {
      filter.value = value
      void load()
    }
  },
})

async function load(next = 1): Promise<void> {
  const id = competition.value?.id
  if (!id) return
  const seq = ++loadSeq
  if (next === 1) loading.value = true
  else loadingMore.value = true
  loadError.value = null
  try {
    const result = await listComments(id, { page: next, per_page: 20, filter: filter.value })
    if (seq !== loadSeq) return
    threads.value = next === 1 ? result.items : [...threads.value, ...result.items.filter(item => !threads.value.some(existing => existing.id === item.id))]
    page.value = next
    hasMore.value = result.pagination.has_more
    if (result.qa) qaMeta.value = result.qa
  }
  catch (error) {
    if (seq === loadSeq) loadError.value = error
  }
  finally {
    if (seq === loadSeq) {
      loading.value = false
      loadingMore.value = false
    }
  }
}

onMounted(() => void load())

function highlight(id: string): void {
  highlighted.value = new Set([...highlighted.value, id])
  setTimeout(() => {
    const next = new Set(highlighted.value)
    next.delete(id)
    highlighted.value = next
  }, 2500)
}

/** Inserts a comment (realtime or own post): top-level first, replies at the end of their thread. */
function insert(comment: Comment): boolean {
  if (comment.parent_id) {
    let inserted = false
    threads.value = threads.value.map((thread) => {
      if (thread.id !== comment.parent_id || thread.replies.some(reply => reply.id === comment.id)) return thread
      inserted = true
      return { ...thread, replies: [...thread.replies, comment] }
    })
    return inserted
  }
  if (threads.value.some(thread => thread.id === comment.id)) return false
  threads.value = [{ ...comment, replies: comment.replies ?? [] }, ...threads.value]
  return true
}

/** Replaces a thread with the server's copy (after a visibility change). */
function replaceThread(updated: Comment): void {
  threads.value = threads.value.map(thread => (thread.id === updated.id ? { ...thread, ...updated, replies: updated.replies ?? thread.replies } : thread))
}

const refreshSoon = useDebounceFn(() => load(), 400)

ctx.on('commentCreated', (comment) => {
  if (insert(comment)) {
    highlight(comment.id)
    if (!topVisible.value) unseen.value += 1
    // The unanswered count and the answered state come from the server.
    void refreshSoon()
  }
})
ctx.on('qaChanged', () => void refreshSoon())

function handlePostError(error: unknown): string {
  if (error instanceof ApiError && error.code === 'comments_closed') {
    closedByServer.value = true
    const closedAt = error.detailString('closes_at')
    return closedAt ? t('qa.closed_at', { date: formatDeadline(closedAt) }) : t('qa.closed')
  }
  return message(error)
}

async function publish(): Promise<void> {
  const id = competition.value?.id
  const text = body.value.trim()
  if (!id || !text) return
  posting.value = true
  postError.value = null
  try {
    const created = await postComment(id, text, null)
    insert(created)
    body.value = ''
    toast.success(t('qa.issuer.published'))
  }
  catch (error) {
    postError.value = handlePostError(error)
  }
  finally {
    posting.value = false
  }
}

function openReply(thread: Comment): void {
  replyOpen.value = replyOpen.value === thread.id ? null : thread.id
  replyBody.value = ''
  replyError.value = null
  // A public thread stays public; a private question defaults to a public answer (FEEDBACK_R1 §9.1).
  replyVisibility.value = 'public'
}

async function reply(thread: Comment): Promise<void> {
  const id = competition.value?.id
  const text = replyBody.value.trim()
  if (!id || !text) return
  replyBusy.value = true
  replyError.value = null
  try {
    const visibility = isQuestion(thread) && commentVisibility(thread) === 'private' ? replyVisibility.value : undefined
    const created = await postComment(id, text, thread.id, visibility)
    insert(created)
    if (visibility === 'public') replaceThread({ ...thread, visibility: 'public', answered_at: thread.answered_at ?? created.created_at, replies: [...thread.replies, created] })
    else if (isQuestion(thread)) replaceThread({ ...thread, answered_at: thread.answered_at ?? created.created_at, replies: [...thread.replies, created] })
    replyOpen.value = null
    replyBody.value = ''
    toast.success(visibility === 'private' ? t('qa.issuer.answered_private') : t('qa.issuer.answered_public'))
    void refreshSoon()
  }
  catch (error) {
    replyError.value = handlePostError(error)
  }
  finally {
    replyBusy.value = false
  }
}

async function publishThread(thread: Comment): Promise<void> {
  const id = competition.value?.id
  if (!id || publishingId.value) return
  publishingId.value = thread.id
  try {
    replaceThread(await updateCommentVisibility(id, thread.id, 'public'))
    toast.success(t('qa.issuer.thread_published'))
  }
  catch (error) {
    toast.error(message(error))
  }
  finally {
    publishingId.value = null
  }
}

function authorName(author: CommentAuthor): string {
  if (author.kind === 'issuer') return author.organization_name
  if (author.kind === 'me') return t('qa.author.you')
  if (author.kind === 'invitee') {
    return author.organization_name ? `${t('qa.author.invitee')} · ${author.organization_name}` : t('qa.author.invitee')
  }
  const alias = author.alias_no !== undefined ? t('offers.participant_alias', { number: author.alias_no }) : t('qa.author.a_participant')
  return author.organization_name ? `${alias} · ${author.organization_name}` : alias
}

function onQaUpdated(next: QaWindow): void {
  qaMeta.value = qaMeta.value ? { ...qaMeta.value, ...next, can_post: next.open && Boolean(competition.value?.permissions.can_comment) } : null
  if (competition.value) ctx.competition.value = { ...competition.value, qa: next }
  closedByServer.value = false
  void load()
}

function scrollToTop(): void {
  top.value?.scrollIntoView({ behavior: 'smooth', block: 'start' })
  unseen.value = 0
}
</script>

<template>
  <div
    v-if="competition"
    class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_20rem] xl:items-start"
    data-testid="issuer-qa"
  >
    <div class="flex min-w-0 flex-col gap-5">
      <div ref="top" />
      <UiCard
        v-if="canComment"
        padding="sm"
      >
        <form
          class="flex flex-col gap-3"
          novalidate
          @submit.prevent="publish"
        >
          <UiTextarea
            v-model="body"
            :label="t('qa.issuer.composer_label')"
            :hint="t('qa.issuer.composer_hint')"
            :maxlength="2000"
            :rows="3"
            :error="postError"
          />
          <div class="flex justify-end">
            <UiButton
              type="submit"
              :icon="Megaphone"
              :loading="posting"
              :disabled="!body.trim()"
            >
              {{ t('qa.issuer.publish') }}
            </UiButton>
          </div>
        </form>
      </UiCard>
      <UiAlert
        v-else
        tone="info"
        data-testid="qa-closed"
      >
        {{ qaWindow?.effective_closes_at && !qaWindow.open ? t('qa.closed_at', { date: formatDeadline(qaWindow.effective_closes_at) }) : t('qa.closed') }}
      </UiAlert>

      <UiSegmented
        v-model="filterModel"
        :options="filterOptions"
        :label="t('qa.issuer.filter.label')"
        size="sm"
      />

      <button
        v-if="unseen > 0"
        type="button"
        class="sticky top-20 z-10 inline-flex items-center gap-1.5 self-center rounded-full bg-fg px-4 py-2 text-sm font-semibold text-fg-inverse shadow-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring"
        @click="scrollToTop"
      >
        <ArrowUp
          :size="16"
          aria-hidden="true"
        />
        {{ t('qa.new_messages', { count: unseen }, unseen) }}
      </button>

      <div
        v-if="loading"
        class="flex flex-col gap-3"
      >
        <UiSkeleton class="h-24 w-full" />
        <UiSkeleton class="h-24 w-full" />
      </div>
      <UiCard
        v-else-if="loadError && threads.length === 0"
        padding="none"
      >
        <UiErrorState
          :error="loadError"
          @retry="load()"
        />
      </UiCard>
      <UiCard
        v-else-if="threads.length === 0"
        padding="none"
      >
        <UiEmptyState
          :title="filter === 'unanswered' ? t('qa.issuer.no_unanswered') : t('qa.empty.title')"
          :description="t('qa.issuer.empty_body')"
          :icon="MessagesSquare"
        />
      </UiCard>

      <ul
        v-else
        class="flex flex-col gap-4"
        :aria-label="t('qa.threads_label')"
      >
        <li
          v-for="thread in threads"
          :key="thread.id"
        >
          <article
            class="flex flex-col gap-3 rounded-lg border bg-surface p-4 transition-colors duration-300 motion-reduce:transition-none"
            :class="highlighted.has(thread.id) ? 'border-primary bg-primary-soft/40' : 'border-line'"
            data-testid="qa-thread"
            :data-visibility="commentVisibility(thread)"
          >
            <header class="flex flex-wrap items-center gap-2 text-sm">
              <span class="font-bold text-fg">{{ authorName(thread.author) }}</span>
              <UiBadge
                v-if="thread.author.kind === 'issuer'"
                size="sm"
                tone="neutral"
                solid
              >
                {{ t('glossary.issuer') }}
              </UiBadge>
              <UiBadge
                v-if="commentVisibility(thread) === 'private'"
                size="sm"
                tone="neutral"
                :icon="Lock"
                data-testid="qa-chip-private"
              >
                {{ t('qa.visibility.private') }}
              </UiBadge>
              <UiBadge
                v-else
                size="sm"
                tone="info"
                :icon="Globe"
                data-testid="qa-chip-public"
              >
                {{ t('qa.visibility.public') }}
              </UiBadge>
              <UiBadge
                v-if="isQuestion(thread) && !isAnswered(thread)"
                size="sm"
                tone="warning"
              >
                {{ t('qa.issuer.unanswered_badge') }}
              </UiBadge>
              <UiRelativeTime
                :value="thread.created_at"
                class="text-fg-muted"
              />
            </header>
            <p
              dir="auto"
              class="text-sm leading-relaxed whitespace-pre-line text-fg"
            >
              {{ thread.body }}
            </p>
            <ul
              v-if="thread.replies.length > 0"
              class="flex flex-col gap-3 border-s-2 border-line ps-4"
            >
              <li
                v-for="replyItem in thread.replies"
                :key="replyItem.id"
                class="flex flex-col gap-1 rounded-md transition-colors duration-300 motion-reduce:transition-none"
                :class="highlighted.has(replyItem.id) && 'bg-primary-soft/40'"
              >
                <span class="flex flex-wrap items-center gap-2 text-sm">
                  <span class="font-semibold text-fg">{{ authorName(replyItem.author) }}</span>
                  <UiBadge
                    v-if="replyItem.author.kind === 'issuer'"
                    size="sm"
                    tone="neutral"
                    solid
                  >
                    {{ t('glossary.issuer') }}
                  </UiBadge>
                  <UiRelativeTime
                    :value="replyItem.created_at"
                    class="text-fg-muted"
                  />
                </span>
                <p
                  dir="auto"
                  class="text-sm whitespace-pre-line text-fg"
                >
                  {{ replyItem.body }}
                </p>
              </li>
            </ul>
            <div class="flex flex-wrap items-start gap-2">
              <template v-if="canComment">
                <UiButton
                  v-if="replyOpen !== thread.id"
                  variant="ghost"
                  size="sm"
                  :icon="Reply"
                  flip-icons
                  @click="openReply(thread)"
                >
                  {{ isQuestion(thread) && !isAnswered(thread) ? t('qa.issuer.answer') : t('qa.reply') }}
                </UiButton>
              </template>
              <UiButton
                v-if="isQuestion(thread) && commentVisibility(thread) === 'private' && replyOpen !== thread.id"
                variant="ghost"
                size="sm"
                :icon="Globe"
                :loading="publishingId === thread.id"
                data-testid="qa-publish-thread"
                @click="publishThread(thread)"
              >
                {{ t('qa.issuer.publish_thread') }}
              </UiButton>
            </div>
            <form
              v-if="canComment && replyOpen === thread.id"
              class="flex flex-col gap-3"
              novalidate
              @submit.prevent="reply(thread)"
            >
              <UiTextarea
                v-model="replyBody"
                :label="t('qa.reply_label')"
                :maxlength="2000"
                :rows="3"
                :error="replyError"
              />
              <UiRadioGroup
                v-if="isQuestion(thread) && commentVisibility(thread) === 'private'"
                v-model="replyVisibilityModel"
                :options="replyVisibilityOptions"
                :label="t('qa.issuer.answer_visibility')"
                data-testid="qa-reply-visibility"
              />
              <div class="flex justify-end gap-2">
                <UiButton
                  variant="secondary"
                  size="sm"
                  :disabled="replyBusy"
                  @click="openReply(thread)"
                >
                  {{ t('common.actions.cancel') }}
                </UiButton>
                <UiButton
                  type="submit"
                  size="sm"
                  :loading="replyBusy"
                  :disabled="!replyBody.trim()"
                >
                  {{ t('qa.send_reply') }}
                </UiButton>
              </div>
            </form>
          </article>
        </li>
      </ul>

      <div
        v-if="hasMore"
        class="flex justify-center"
      >
        <UiButton
          variant="secondary"
          :loading="loadingMore"
          @click="load(page + 1)"
        >
          {{ t('qa.load_older') }}
        </UiButton>
      </div>
    </div>

    <aside class="flex min-w-0 flex-col gap-4">
      <CompetitionsIssuerQaSettings
        v-if="competition.permissions.can_manage_qa"
        :competition-id="competition.id"
        :status="competition.status"
        :qa="qaWindow"
        :close-at="closeAt"
        @updated="onQaUpdated"
      />
      <UiCard
        v-else-if="qaWindow?.effective_closes_at"
        padding="sm"
      >
        <p class="text-sm text-fg-muted">
          {{ t('qa.settings.open_until') }}
          <UiDateTime
            :value="qaWindow.effective_closes_at"
            format="deadline"
            class="font-semibold text-fg"
          />
        </p>
      </UiCard>
      <p class="text-xs text-fg-muted">
        {{ t('qa.issuer.privacy_note') }}
      </p>
    </aside>
  </div>
</template>
