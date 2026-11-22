import { describe, expect, it } from 'vitest'
import {
  isStrictRuntimeConfig,
  KEEP_ALIVE_TIMEOUT_MS,
  REQUIRED_WEB_ENV,
  runtimeConfigWarnings,
  strictRuntimeConfigErrors,
  type WebRuntimeValues,
} from '../../server/utils/runtime-config'
import { buildRobotsTxt } from '../../server/utils/seo'

/** Production web image (infra/aws/ENV_CONTRACT.md, WEB-ENV): indexing switch and the start-up config check. */
describe('robots.txt indexing switch', () => {
  it('disallows everything and announces no sitemap while the site is not indexable', () => {
    expect(buildRobotsTxt('https://d111111abcdef8.cloudfront.net', false)).toBe('User-agent: *\nDisallow: /\n')
  })

  it('keeps the public rules and the sitemap once indexable', () => {
    const text = buildRobotsTxt('https://bafo.sa/', true)
    expect(text.split('\n').slice(0, 2)).toEqual(['User-agent: *', 'Allow: /'])
    expect(text).toContain('Disallow: /ar/dashboard')
    expect(text.trimEnd().endsWith('Sitemap: https://bafo.sa/sitemap.xml')).toBe(true)
  })
})

describe('runtime config warnings', () => {
  const production: WebRuntimeValues = {
    apiBase: 'https://api.bafo.sa/api/app/v1',
    broadcastAuthEndpoint: 'https://api.bafo.sa/broadcasting/auth',
    siteUrl: 'https://bafo.sa',
    i18nBaseUrl: 'https://bafo.sa',
    indexable: true,
  }

  it('accepts a complete production config', () => {
    expect(runtimeConfigWarnings(production)).toEqual([])
  })

  it('ignores a trailing slash between the site URL and the i18n base URL', () => {
    expect(runtimeConfigWarnings({ ...production, i18nBaseUrl: 'https://bafo.sa/' })).toEqual([])
  })

  it('flags a site URL that differs from the i18n base URL', () => {
    const warnings = runtimeConfigWarnings({ ...production, i18nBaseUrl: 'https://d111111abcdef8.cloudfront.net' })
    expect(warnings).toHaveLength(1)
    expect(warnings[0]).toContain('NUXT_PUBLIC_I18N_BASE_URL')
  })

  it('flags values left at the localhost defaults and values that are not URLs', () => {
    const warnings = runtimeConfigWarnings({
      ...production,
      apiBase: 'http://localhost:8000/api/app/v1',
      broadcastAuthEndpoint: '/broadcasting/auth',
    })
    expect(warnings).toEqual([
      'NUXT_PUBLIC_API_BASE points at localhost:8000',
      'NUXT_PUBLIC_BROADCAST_AUTH_ENDPOINT is not an absolute http(s) URL ("/broadcasting/auth")',
    ])
  })

  it('flags an indexing value that is not a boolean (pages then stay noindex)', () => {
    expect(runtimeConfigWarnings({ ...production, indexable: 1 })).toEqual([
      'NUXT_PUBLIC_INDEXABLE must be true or false (1): pages stay noindex',
    ])
  })
})

describe('strict runtime config (production image)', () => {
  const production: WebRuntimeValues = {
    apiBase: 'https://d222222abcdef8.cloudfront.net/api/app/v1',
    broadcastAuthEndpoint: 'https://d222222abcdef8.cloudfront.net/broadcasting/auth',
    siteUrl: 'https://d111111abcdef8.cloudfront.net',
    i18nBaseUrl: 'https://d111111abcdef8.cloudfront.net',
    indexable: false,
  }
  const env = {
    NUXT_PUBLIC_API_BASE: 'https://d222222abcdef8.cloudfront.net/api/app/v1',
    NUXT_PUBLIC_BROADCAST_AUTH_ENDPOINT: 'https://d222222abcdef8.cloudfront.net/broadcasting/auth',
    NUXT_PUBLIC_SITE_URL: 'https://d111111abcdef8.cloudfront.net',
    NUXT_PUBLIC_I18N_BASE_URL: 'https://d111111abcdef8.cloudfront.net',
    NUXT_PUBLIC_INDEXABLE: 'false',
  }

  it('is switched on by BAFO_STRICT_RUNTIME_CONFIG=1 or true only', () => {
    expect(isStrictRuntimeConfig({ BAFO_STRICT_RUNTIME_CONFIG: '1' })).toBe(true)
    expect(isStrictRuntimeConfig({ BAFO_STRICT_RUNTIME_CONFIG: 'TRUE' })).toBe(true)
    expect(isStrictRuntimeConfig({ BAFO_STRICT_RUNTIME_CONFIG: '0' })).toBe(false)
    expect(isStrictRuntimeConfig({})).toBe(false)
  })

  it('accepts the task definition of the contract', () => {
    expect(REQUIRED_WEB_ENV.every(name => name in env)).toBe(true)
    expect(strictRuntimeConfigErrors(production, env)).toEqual([])
  })

  it('rejects a task definition without the variables, even when the defaults look valid', () => {
    // The image's build-time defaults: the API on localhost, the site on the hosted demo's host.
    const defaults: WebRuntimeValues = {
      ...production,
      apiBase: 'http://localhost:8000/api/app/v1',
      broadcastAuthEndpoint: 'http://localhost:8000/broadcasting/auth',
      siteUrl: 'https://bafo-web-demo.vercel.app',
      i18nBaseUrl: 'https://bafo-web-demo.vercel.app',
    }
    expect(strictRuntimeConfigErrors(defaults, {})).toEqual([
      ...REQUIRED_WEB_ENV.map(name => `${name} is not set`),
      'NUXT_PUBLIC_API_BASE points at localhost:8000',
      'NUXT_PUBLIC_BROADCAST_AUTH_ENDPOINT points at localhost:8000',
    ])
    const { NUXT_PUBLIC_SITE_URL: _site, ...withoutSite } = env
    expect(strictRuntimeConfigErrors(production, { ...withoutSite, NUXT_PUBLIC_I18N_BASE_URL: ' ' })).toEqual([
      'NUXT_PUBLIC_SITE_URL is not set',
      'NUXT_PUBLIC_I18N_BASE_URL is not set',
    ])
  })

  it('rejects plain-http URLs and every non-strict warning', () => {
    expect(strictRuntimeConfigErrors({
      ...production,
      apiBase: 'http://d222222abcdef8.cloudfront.net/api/app/v1',
      i18nBaseUrl: 'https://bafo.sa',
      indexable: 'yes',
    }, env)).toEqual([
      'NUXT_PUBLIC_API_BASE must be an https URL (http://d222222abcdef8.cloudfront.net)',
      'NUXT_PUBLIC_SITE_URL and NUXT_PUBLIC_I18N_BASE_URL differ: canonical/hreflang links and Open Graph/sitemap URLs disagree',
      'NUXT_PUBLIC_INDEXABLE must be true or false ("yes"): pages stay noindex',
    ])
  })

  it('keeps the server keep-alive above the ALB idle timeout (300 s)', () => {
    expect(KEEP_ALIVE_TIMEOUT_MS).toBeGreaterThan(300_000)
  })
})
