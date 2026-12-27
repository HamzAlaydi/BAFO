import tailwindcss from '@tailwindcss/vite'

/**
 * Self-hosted fonts (R2R3 D2, SCREENS R-W6): the woff2 files ship with the app from the OFL
 * `@fontsource` packages, so there is no third-party font request. Each face is split by
 * `unicode-range`, so the browser downloads only the scripts a page uses.
 */
const FONT_CSS = [
  '@fontsource-variable/inter/wght.css',
  '@fontsource/ibm-plex-sans-arabic/400.css',
  '@fontsource/ibm-plex-sans-arabic/500.css',
  '@fontsource/ibm-plex-sans-arabic/600.css',
  '@fontsource/ibm-plex-sans-arabic/700.css',
]

/**
 * Default absolute site origin for canonical, hreflang, Open Graph, the sitemap and robots.txt
 * (RELEASE_SCOPE §6.3): the hosted demo's. Nothing host-specific is baked into a build: the server
 * reads `NUXT_PUBLIC_SITE_URL` (Open Graph, JSON-LD, sitemap, robots) and `NUXT_PUBLIC_I18N_BASE_URL`
 * (canonical, hreflang) when it starts, and both must name the same origin
 * (infra/aws/ENV_CONTRACT.md, WEB-ENV). `NUXT_PUBLIC_SITE_URL` present at build time only changes
 * this default.
 */
const SITE_URL = (process.env.NUXT_PUBLIC_SITE_URL ?? 'https://bafo-web-demo.vercel.app').replace(/\/$/, '')

/**
 * Theme without a flash (FEEDBACK_R1 §13.4): sets `data-theme` from the `bafo_theme` cookie before the
 * first paint. SSR pages already carry it; the client-rendered dashboard shell does not, so without
 * this a dark preference would paint one light frame. `system` (or no cookie) leaves it unset and the
 * CSS follows `prefers-color-scheme`. `app.vue` keeps the attribute in step afterwards (`useTheme`).
 */
const THEME_BOOT_SCRIPT = `(function(){try{var m=document.cookie.match(/(?:^|;\\s*)bafo_theme=([^;]*)/);var v=m?decodeURIComponent(m[1]).replace(/"/g,''):'';if(v==='light'||v==='dark'){document.documentElement.setAttribute('data-theme',v)}}catch(e){}})()`

// https://nuxt.com/docs/api/configuration/nuxt-config
export default defineNuxtConfig({
  modules: ['@nuxtjs/i18n', '@pinia/nuxt', '@vueuse/nuxt', '@nuxt/eslint'],

  devtools: { enabled: true },

  app: {
    head: {
      meta: [
        { name: 'viewport', content: 'width=device-width, initial-scale=1, viewport-fit=cover' },
        { name: 'color-scheme', content: 'light dark' },
        { name: 'theme-color', content: '#FFFFFF', media: '(prefers-color-scheme: light)' },
        { name: 'theme-color', content: '#14161B', media: '(prefers-color-scheme: dark)' },
      ],
      link: [
        { rel: 'icon', href: '/favicon.ico', sizes: '48x48' },
        { rel: 'icon', href: '/favicon.svg', type: 'image/svg+xml' },
        { rel: 'apple-touch-icon', href: '/apple-touch-icon.png' },
        { rel: 'manifest', href: '/site.webmanifest' },
      ],
      script: [
        { key: 'bafo-theme-boot', innerHTML: THEME_BOOT_SCRIPT, tagPosition: 'head', tagPriority: 'critical' },
      ],
    },
  },

  css: [...FONT_CSS, '~/assets/css/main.css'],

  // Every value is read from NUXT_PUBLIC_* when the server starts (.env.example; production:
  // infra/aws/ENV_CONTRACT.md, WEB-ENV), so one image serves any host.
  runtimeConfig: {
    public: {
      apiBase: 'http://localhost:8000/api/app/v1',
      // Canonical origin of the public site (no trailing slash).
      siteUrl: SITE_URL,
      // Search indexing (NUXT_PUBLIC_INDEXABLE=true only on the real domain). Anything but `true`
      // sends `noindex, nofollow` on every page and response and disallows all in robots.txt
      // (server/plugins/web-runtime.ts, app.vue).
      indexable: false,
      broadcastAuthEndpoint: 'http://localhost:8000/broadcasting/auth',
      // Development-only override of `AppConfig.realtime` (GET /app-config is the contract source).
      reverb: {
        key: '',
        host: 'localhost',
        port: 8085,
        scheme: 'http',
      },
    },
  },

  // SSR for public pages (landing, auth); the dashboard is a client-rendered SPA.
  // Every response is served with anti-framing and no-sniff headers (SECURITY_REVIEW S-05): the
  // dashboard's award, publish and payment buttons cannot be clickjacked from another site.
  // The CSP is deliberately partial (framing, <base>, plugins): a script/connect policy would need
  // per-request nonces for Nuxt's inline payload and theme scripts, and the Reverb host comes from
  // GET /app-config at run time, so it is not set here. Runtime-dependent headers (X-Robots-Tag,
  // Cache-Control on HTML) are in server/plugins/web-runtime.ts.
  routeRules: {
    '/**': {
      headers: {
        // HTTPS-only origin (CloudFront, Vercel); browsers ignore it over plain HTTP. No
        // includeSubDomains: the client's other subdomains are not known yet.
        'Strict-Transport-Security': 'max-age=31536000',
        // SAMEORIGIN, not DENY: Nuxt DevTools frames the app from the same origin in development.
        'X-Frame-Options': 'SAMEORIGIN',
        'Content-Security-Policy': 'frame-ancestors \'self\'; base-uri \'self\'; object-src \'none\'',
        'X-Content-Type-Options': 'nosniff',
        'Referrer-Policy': 'strict-origin-when-cross-origin',
        'Permissions-Policy': 'camera=(), microphone=(), geolocation=()',
      },
    },
    '/ar/dashboard': { ssr: false },
    '/ar/dashboard/**': { ssr: false },
    '/en/dashboard': { ssr: false },
    '/en/dashboard/**': { ssr: false },
  },

  compatibilityDate: '2025-07-15',

  // Pre-compressed static assets (gzip and brotli) for the node server used by the hosted demo image;
  // platforms with their own edge compression ignore the files (RELEASE_SCOPE §6.3 LCP rules).
  nitro: {
    compressPublicAssets: { gzip: true, brotli: true },
  },

  vite: {
    plugins: [tailwindcss()],
  },

  typescript: {
    strict: true,
  },

  eslint: {
    config: {
      stylistic: {
        indent: 2,
        quotes: 'single',
        semi: false,
      },
    },
  },

  i18n: {
    baseUrl: SITE_URL,
    defaultLocale: 'ar',
    strategy: 'prefix',
    langDir: 'locales',
    locales: [
      { code: 'ar', language: 'ar-SA', dir: 'rtl', name: 'العربية', file: 'ar.json' },
      { code: 'en', language: 'en-US', dir: 'ltr', name: 'English', file: 'en.json' },
    ],
    detectBrowserLanguage: false,
  },
})
