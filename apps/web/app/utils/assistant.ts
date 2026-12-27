import MarkdownIt from 'markdown-it'

/** Mirrors `bafo.assistant.max_message_length` / `max_history` (apps/api/app/Modules/Assistant/config.php). */
export const HELP_ASSISTANT_MESSAGE_MAX = 1500
export const HELP_ASSISTANT_COUNTER_FROM = 1300
export const HELP_ASSISTANT_HISTORY_MAX = 12
export const HELP_ASSISTANT_HISTORY_MESSAGE_MAX = 3000

const STORAGE_PREFIX = 'bafo.help-assistant.'

/**
 * One transcript per tab, language and sign-in session: a customer transcript is keyed by a hash
 * of the session token, so a new sign-in (or another account on a shared browser) never resumes
 * it. The token itself is never stored.
 */
export function helpAssistantStorageKey(locale: string, token: string | null): string {
  return `${STORAGE_PREFIX}${locale}.${token ? `customer.${sessionHash(token)}` : 'visitor'}`
}

/** Removes every signed-in transcript of this tab (any language, any session). */
export function forgetHelpAssistantCustomerTranscripts(storage: Storage): void {
  for (let i = storage.length - 1; i >= 0; i--) {
    const key = storage.key(i)
    if (key?.startsWith(STORAGE_PREFIX) && key.includes('.customer.')) storage.removeItem(key)
  }
}

/** FNV-1a (32-bit, hex): enough to tell sessions apart, says nothing about the token. */
function sessionHash(value: string): string {
  let hash = 0x811C9DC5
  for (let i = 0; i < value.length; i++) {
    hash ^= value.charCodeAt(i)
    hash = Math.imul(hash, 0x01000193) >>> 0
  }
  return hash.toString(16).padStart(8, '0')
}

/** The reply as plain text (for the screen-reader announcement). */
export function helpAssistantReplyText(source: string): string {
  return (source ?? '')
    .replace(/!?\[([^\]\n]*)\]\([^)\n]*\)/g, '$1')
    .replace(/[*_`#>|]+/g, '')
    .replace(/\s+/g, ' ')
    .trim()
}

/**
 * Markdown for the assistant's replies (model output, so stricter than `utils/markdown.ts`):
 * - `html: false` escapes raw HTML; no images, no headings bigger than bold text;
 * - links only to same-site paths (`/dashboard/...`), never to other sites, `mailto:` or `tel:`;
 *   they get the page language prefix (`/ar/...`) and `data-assistant-link`, so the chat can open
 *   them with the router.
 */
const md = new MarkdownIt({ html: false, linkify: false, typographer: false, breaks: true })
md.disable(['image', 'table', 'code', 'fence', 'blockquote', 'hr', 'reference'])
// Headings (the model is told not to use them) degrade to a bold paragraph, never raw `###`.
md.renderer.rules.heading_open = () => '<p><strong>'
md.renderer.rules.heading_close = () => '</strong></p>\n'

const INTERNAL_PATH = /^\/(?!\/)[\w\-./]*$/
const LOCALE_PREFIX = /^\/(ar|en)(\/|$)/
const defaultValidate = md.validateLink.bind(md)
md.validateLink = (url: string) => defaultValidate(url) && INTERNAL_PATH.test(url.trim())

/** `[label](target)` and `![alt](target)` whose target is not a same-site path become their text. */
const MARKDOWN_LINK = /(!?)\[([^\]\n]*)\]\(\s*([^)\s]*)[^)\n]*\)/g

export function renderHelpAssistantReply(source: string, locale: string): string {
  const cleaned = (source ?? '').replace(MARKDOWN_LINK, (match, image: string, label: string, target: string) =>
    image === '' && INTERNAL_PATH.test(target) ? match : label)
  return md.render(cleaned, { locale })
}

const defaultLinkOpen = md.renderer.rules.link_open
md.renderer.rules.link_open = (tokens, index, options, env, self) => {
  const token = tokens[index]
  const href = token?.attrGet('href') ?? ''
  if (token) {
    const locale = (env as { locale?: string }).locale === 'en' ? 'en' : 'ar'
    token.attrSet('href', LOCALE_PREFIX.test(href) ? href : `/${locale}${href === '/' ? '' : href}`)
    token.attrSet('data-assistant-link', '')
  }
  return defaultLinkOpen ? defaultLinkOpen(tokens, index, options, env, self) : self.renderToken(tokens, index, options)
}
