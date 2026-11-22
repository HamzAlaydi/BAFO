/**
 * `/robots.txt` (RELEASE_SCOPE §6.3): everything public is crawlable, the dashboard, sign-in and the
 * invitation landing are not, and the sitemap is announced with the configured site URL. Until
 * `NUXT_PUBLIC_INDEXABLE=true` (infra/aws/ENV_CONTRACT.md, WEB-ENV) every path is disallowed.
 */
export default defineEventHandler((event) => {
  const config = useRuntimeConfig(event).public
  setHeader(event, 'Content-Type', 'text/plain; charset=utf-8')
  setHeader(event, 'Cache-Control', 'public, max-age=3600')
  return buildRobotsTxt(String(config.siteUrl), config.indexable === true)
})
