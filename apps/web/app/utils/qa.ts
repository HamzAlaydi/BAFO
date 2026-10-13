/**
 * Q&A room helpers (FEEDBACK_R1 §9), as pure functions. The server decides who may read, post and
 * see what; these only shape the UI.
 */
import type { Comment, CommentAuthor, CommentVisibility } from '~/types/api/competitions'

/** Setting `competitions.qa_max_days_after_close` (default 14, D-R1-08). */
export const QA_MAX_DAYS_AFTER_CLOSE = 14

/** Older servers send no `visibility`: everything they returned was public. */
export function commentVisibility(comment: Pick<Comment, 'visibility'>): CommentVisibility {
  return comment.visibility === 'private' ? 'private' : 'public'
}

/** A top-level comment written by a participant or an invitee (not an issuer announcement). */
export function isQuestion(comment: Pick<Comment, 'author' | 'parent_id'>): boolean {
  return comment.parent_id === null && comment.author.kind !== 'issuer'
}

/** The latest closing date the issuer may pick: the close plus 14 days (a client estimate; the server checks). */
export function qaMaxClosesAt(closeAtIso: string | null | undefined, days = QA_MAX_DAYS_AFTER_CLOSE): string | null {
  if (!closeAtIso) return null
  const close = Date.parse(closeAtIso)
  return Number.isNaN(close) ? null : new Date(close + days * 86_400_000).toISOString()
}

/** Whether the question has an issuer answer (`answered_at`, or an issuer reply from an older server). */
export function isAnswered(comment: Pick<Comment, 'answered_at' | 'replies'>): boolean {
  if (comment.answered_at) return true
  return comment.replies.some(reply => reply.author.kind === 'issuer')
}

/** The author's organisation name, when the projection carries it (issuer view). */
export function authorOrganization(author: CommentAuthor): string | null {
  if (author.kind === 'issuer') return author.organization_name
  if (author.kind === 'participant' || author.kind === 'invitee') return author.organization_name ?? null
  return null
}
