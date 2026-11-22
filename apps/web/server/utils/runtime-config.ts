import { normalizeSiteUrl } from './seo'

/**
 * Start-up check of the host-specific runtime config (infra/aws/ENV_CONTRACT.md, WEB-ENV). The values
 * come from `NUXT_PUBLIC_*` when the container starts, so a missing or mistyped variable shows up only
 * at run time: the Nitro plugin `web-runtime` checks them once per process. It logs warnings, except in
 * the production image (`BAFO_STRICT_RUNTIME_CONFIG=1`), where a problem stops the server so ECS rolls
 * the deployment back instead of serving the build-time defaults. Pure, so the unit tests cover it.
 */
export interface WebRuntimeValues {
  apiBase: unknown
  broadcastAuthEndpoint: unknown
  siteUrl: unknown
  i18nBaseUrl: unknown
  indexable: unknown
}

export type RuntimeEnv = Readonly<Record<string, string | undefined>>

/**
 * The variables the production task definition sets (WEB-ENV). Without them the build-time defaults go
 * live: the API on localhost:8000 and canonical/Open Graph/sitemap URLs on the hosted demo's host.
 */
export const REQUIRED_WEB_ENV = [
  'NUXT_PUBLIC_API_BASE',
  'NUXT_PUBLIC_BROADCAST_AUTH_ENDPOINT',
  'NUXT_PUBLIC_SITE_URL',
  'NUXT_PUBLIC_I18N_BASE_URL',
  'NUXT_PUBLIC_INDEXABLE',
] as const

/**
 * Node's HTTP keep-alive for the `node-server` preset, above the ALB idle timeout (300 s,
 * infra/aws/stacks/network.yml): the load balancer, never the task, closes an idle connection. With
 * Node's default (5 s) the ALB reuses connections the task has already closed (intermittent 502).
 * Raise it with the ALB idle timeout.
 */
export const KEEP_ALIVE_TIMEOUT_MS = 305_000

const LOOPBACK_HOSTS = new Set(['localhost', '127.0.0.1', '[::1]', '0.0.0.0'])

function httpUrl(value: unknown): URL | null {
  if (typeof value !== 'string' || value === '') return null
  try {
    const url = new URL(value)
    return url.protocol === 'https:' || url.protocol === 'http:' ? url : null
  }
  catch {
    return null
  }
}

function urlValues(values: WebRuntimeValues): Array<[string, unknown]> {
  return [
    ['NUXT_PUBLIC_API_BASE', values.apiBase],
    ['NUXT_PUBLIC_BROADCAST_AUTH_ENDPOINT', values.broadcastAuthEndpoint],
    ['NUXT_PUBLIC_SITE_URL', values.siteUrl],
    ['NUXT_PUBLIC_I18N_BASE_URL', values.i18nBaseUrl],
  ]
}

export function runtimeConfigWarnings(values: WebRuntimeValues): string[] {
  const warnings: string[] = []
  for (const [name, value] of urlValues(values)) {
    const url = httpUrl(value)
    if (!url) warnings.push(`${name} is not an absolute http(s) URL (${JSON.stringify(value)})`)
    else if (LOOPBACK_HOSTS.has(url.hostname)) warnings.push(`${name} points at ${url.host}`)
  }
  if (typeof values.siteUrl === 'string' && typeof values.i18nBaseUrl === 'string'
    && normalizeSiteUrl(values.siteUrl) !== normalizeSiteUrl(values.i18nBaseUrl)) {
    warnings.push('NUXT_PUBLIC_SITE_URL and NUXT_PUBLIC_I18N_BASE_URL differ: canonical/hreflang links and Open Graph/sitemap URLs disagree')
  }
  if (typeof values.indexable !== 'boolean') {
    warnings.push(`NUXT_PUBLIC_INDEXABLE must be true or false (${JSON.stringify(values.indexable)}): pages stay noindex`)
  }
  return warnings
}

/** `BAFO_STRICT_RUNTIME_CONFIG=1` (or `true`): set in the production image only, not on Vercel or in development. */
export function isStrictRuntimeConfig(env: RuntimeEnv): boolean {
  const value = env.BAFO_STRICT_RUNTIME_CONFIG?.trim().toLowerCase()
  return value === '1' || value === 'true'
}

/**
 * The problems that stop the production server: every warning above, a required variable that is not
 * set (a build-time default would be served, even one that looks valid), and a plain-http URL (the
 * site is HTTPS-only; the browser would block the API calls as mixed content).
 */
export function strictRuntimeConfigErrors(values: WebRuntimeValues, env: RuntimeEnv): string[] {
  const errors = REQUIRED_WEB_ENV
    .filter(name => (env[name] ?? '').trim() === '')
    .map(name => `${name} is not set`)
  for (const [name, value] of urlValues(values)) {
    const url = httpUrl(value)
    if (url && url.protocol !== 'https:' && !LOOPBACK_HOSTS.has(url.hostname)) {
      errors.push(`${name} must be an https URL (${url.origin})`)
    }
  }
  return [...errors, ...runtimeConfigWarnings(values)]
}
