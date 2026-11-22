import type { Server } from 'node:http'

/**
 * Response headers that depend on the runtime config, the server's keep-alive, and a start-up check of
 * the host-specific values (infra/aws/ENV_CONTRACT.md, WEB-ENV). The static security headers are
 * `routeRules` in nuxt.config.
 *
 * - While `NUXT_PUBLIC_INDEXABLE` is not `true` (the temporary cloudfront.net host), every response
 *   carries `X-Robots-Tag: noindex, nofollow`, static files and the dashboard's SPA shell included;
 *   `app.vue` adds the robots meta and `/robots.txt` disallows everything.
 * - Rendered HTML (SSR pages, SPA shells, error pages) is built per request: `Cache-Control: private,
 *   no-cache` unless the route set its own, so CloudFront or another shared cache never stores a
 *   page. `X-Powered-By` is dropped.
 * - Outside development, one log line with the public values at start, then a warning per suspicious
 *   one. With `BAFO_STRICT_RUNTIME_CONFIG=1` (the production image) the problems are fatal: the plugin
 *   throws, the process exits before it listens, and the ECS circuit breaker rolls the deployment back.
 * - `node-server` preset (the production image): Nitro creates its HTTP server with Node's default
 *   keep-alive (5 s), below the ALB idle timeout. It is raised to `KEEP_ALIVE_TIMEOUT_MS` on the first
 *   request (the ALB health check); Node reads it each time a response finishes, so it applies from that
 *   response on. Vercel and development keep their own servers untouched.
 */
export default defineNitroPlugin((nitroApp) => {
  const config = useRuntimeConfig().public
  const indexable = config.indexable === true

  if (!import.meta.dev) {
    const values = {
      apiBase: config.apiBase,
      broadcastAuthEndpoint: config.broadcastAuthEndpoint,
      siteUrl: config.siteUrl,
      i18nBaseUrl: config.i18n?.baseUrl,
      indexable: config.indexable,
    }
    console.info(`[bafo-web] runtime config ${JSON.stringify(values)}`)
    if (isStrictRuntimeConfig(process.env)) {
      const errors = strictRuntimeConfigErrors(values, process.env)
      for (const error of errors) console.error(`[bafo-web] ${error}`)
      if (errors.length > 0) {
        throw new Error(`[bafo-web] invalid runtime config (BAFO_STRICT_RUNTIME_CONFIG): ${errors.length} problem(s), see infra/aws/ENV_CONTRACT.md WEB-ENV`)
      }
    }
    else {
      for (const warning of runtimeConfigWarnings(values)) console.warn(`[bafo-web] ${warning}`)
    }
  }

  if (!import.meta.dev && import.meta.preset === 'node-server') {
    nitroApp.hooks.hook('request', (event) => {
      const server = (event.node.req.socket as { server?: Partial<Pick<Server, 'keepAliveTimeout'>> }).server
      if (server && typeof server.keepAliveTimeout === 'number' && server.keepAliveTimeout < KEEP_ALIVE_TIMEOUT_MS) {
        server.keepAliveTimeout = KEEP_ALIVE_TIMEOUT_MS
      }
    })
  }

  if (!indexable) {
    nitroApp.hooks.hook('request', (event) => {
      setResponseHeader(event, 'X-Robots-Tag', 'noindex, nofollow')
    })
  }

  nitroApp.hooks.hook('render:response', (response, { event }) => {
    if (response.headers) delete response.headers['x-powered-by']
    removeResponseHeader(event, 'x-powered-by')
    if (!response.headers?.['cache-control'] && !getResponseHeader(event, 'cache-control')) {
      setResponseHeader(event, 'Cache-Control', 'private, no-cache')
    }
  })
})
