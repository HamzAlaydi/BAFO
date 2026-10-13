import { mkdirSync } from 'node:fs'
import { expect, test, type Page } from '@playwright/test'
import { IDS, mockApi, startMockSession, type Locale } from './support/mock-api'

/**
 * FEEDBACK_R1 on the web, against the built app with a mocked API (`support/mock-api.ts`):
 *
 * - smoke (always): the tagline at the top of the landing page, the enterprise card and the W44 RFQ
 *   form submission, the issuer-blind live console, and dark mode on W10;
 * - visual pass (opt-in, `E2E_FEEDBACK_SCREENSHOTS=1`): the round-1 screens in Arabic and English,
 *   light and dark, at 1280 and 390 px, saved under `docs/screenshots/feedback-r1/`, failing any page
 *   that scrolls sideways.
 *
 *   pnpm build && pnpm exec playwright test feedback-r1 --project chromium
 *   E2E_FEEDBACK_SCREENSHOTS=1 pnpm exec playwright test feedback-r1 --project chromium
 */
const SHOTS = process.env.E2E_FEEDBACK_SCREENSHOTS === '1'
const OUT_DIR = new URL('../../docs/screenshots/feedback-r1/', import.meta.url).pathname

async function settle(page: Page, ms = 700): Promise<void> {
  await page.waitForLoadState('networkidle').catch(() => undefined)
  await page.waitForTimeout(ms)
}

/**
 * The landing page loads `GET /plans` during SSR, which a browser route cannot answer: reach it with a
 * client-side navigation (from the enterprise page's brand link) so the plans come from the mock.
 */
async function landingFromClient(page: Page, locale: Locale): Promise<void> {
  await page.goto(`/${locale}/enterprise`)
  await settle(page, 300)
  await page.locator('header a[href$="/' + locale + '"]').first().click()
  await page.waitForURL(new RegExp(`/${locale}/?$`))
  await settle(page)
}

test.describe('FEEDBACK_R1 smoke (mocked API)', () => {
  test.skip(({ isMobile }) => isMobile, 'Desktop project only')

  test('the landing header and hero carry «أفضل عرض نهائي», and the plans end with the enterprise card', async ({ page, baseURL }) => {
    await mockApi(page, { role: 'guest' })
    await startMockSession(page, baseURL!, 'light', false)
    await landingFromClient(page, 'ar')
    await expect(page.getByTestId('landing-tagline')).toContainText('أفضل عرض')
    await expect(page.getByTestId('hero-tagline')).toContainText('أفضل عرض')
    await expect(page.getByTestId('landing-request-quote')).toHaveText('اطلب عرض سعر')
    await expect(page.locator('#plans')).toContainText('مزايدات تنافسية (تصاعدية) لبيع الأصول والفائض')
    await page.goto('/en')
    await expect(page.getByTestId('landing-tagline')).toContainText('Best')
    await expect(page.getByTestId('landing-tagline')).toContainText('Final')
  })

  test('the enterprise RFQ form sends only what was filled, with the e-mail required', async ({ page, baseURL }) => {
    const api = await mockApi(page, { role: 'guest' })
    await startMockSession(page, baseURL!, 'light', false)
    await page.goto('/ar/enterprise')
    await settle(page)
    await expect(page.getByRole('heading', { level: 1 })).toHaveText('بافو للشركات الكبرى والجهات شبه الحكومية')
    await page.getByRole('button', { name: 'إرسال الطلب' }).click()
    await expect(page.getByTestId('enterprise-form')).toContainText('مطلوب')
    await page.getByLabel('البريد الإلكتروني').fill('buyer@gov.sa')
    await page.getByLabel('اسم الجهة (اختياري)').fill('هيئة المشتريات')
    await page.getByRole('button', { name: 'إرسال الطلب' }).click()
    await expect(page.getByTestId('enterprise-sent')).toContainText('شكراً لكم')
    const lead = api.writes.find(write => write.path === '/enterprise-leads')
    expect(lead?.body).toMatchObject({ email: 'buyer@gov.sa', company_name: 'هيئة المشتريات', website_url: '' })
  })

  test('the issuer console stays blind while live: counters and activity, no prices or ranking', async ({ page, baseURL }) => {
    await mockApi(page, { role: 'issuer' })
    await startMockSession(page, baseURL!, 'light')
    await page.goto(`/ar/dashboard/competitions/${IDS.live}/live`)
    const panel = page.getByTestId('issuer-blind-panel')
    await expect(panel).toContainText('العروض مخفية حتى الإغلاق')
    await expect(panel.getByTestId('blind-counter-best_improvements')).toContainText('5')
    await expect(page.locator('table')).toHaveCount(0)
    await expect(page.getByTestId('live-feedback-toggle')).toHaveAttribute('aria-pressed', 'true')
  })

  test('dark mode applies before the first paint on W10 and uses the brand dark page', async ({ page, baseURL }) => {
    await mockApi(page, { role: 'issuer' })
    await startMockSession(page, baseURL!, 'dark')
    await page.goto('/ar/dashboard')
    await expect(page.locator('html')).toHaveAttribute('data-theme', 'dark')
    const background = await page.evaluate(() => getComputedStyle(document.documentElement).backgroundColor)
    expect(background).toBe('rgb(20, 22, 27)')
    await settle(page)
    mkdirSync(OUT_DIR, { recursive: true })
    await page.screenshot({ path: `${OUT_DIR}w10-home-ar-dark-1280.png`, fullPage: true })
  })
})

interface Shot {
  name: string
  role: 'issuer' | 'supplier' | 'guest'
  path: (locale: Locale) => string
  /** Interaction before the capture (open a view, submit an offer). */
  act?: (page: Page, locale: Locale) => Promise<void>
  /** Capture only the viewport (long marketing pages). */
  viewportOnly?: boolean
}

const SHOT_LIST: Shot[] = [
  { name: 'landing-top', role: 'guest', path: l => `/${l}`, viewportOnly: true },
  {
    name: 'landing-plans',
    role: 'guest',
    path: l => `/${l}/enterprise`,
    act: async (page, locale) => {
      await landingFromClient(page, locale)
      await page.locator('#plans').scrollIntoViewIfNeeded()
      await page.waitForTimeout(300)
    },
    viewportOnly: true,
  },
  { name: 'enterprise-rfq', role: 'guest', path: l => `/${l}/enterprise` },
  { name: 'console-blind', role: 'issuer', path: l => `/${l}/dashboard/competitions/${IDS.live}/live` },
  {
    name: 'room-signal-toast',
    role: 'supplier',
    path: l => `/${l}/dashboard/competitions/${IDS.room}/live`,
    act: async (page) => {
      await page.getByTestId('use-required').click()
      await page.getByTestId('offer-composer').locator('form button[type="submit"]').click()
      await page.getByTestId('confirm-offer').click()
      await expect(page.getByTestId('live-signal-toast')).toBeVisible()
    },
  },
  { name: 'invitee-plan-required', role: 'supplier', path: l => `/${l}/dashboard/competitions/${IDS.invite}` },
  { name: 'home-invitations-waiting', role: 'supplier', path: l => `/${l}/dashboard` },
  { name: 'wizard-participants-see', role: 'issuer', path: l => `/${l}/dashboard/competitions/${IDS.draft}/setup/rules` },
  { name: 'supplier-book', role: 'issuer', path: l => `/${l}/dashboard/vendors` },
  { name: 'qa-issuer', role: 'issuer', path: l => `/${l}/dashboard/competitions/${IDS.live}/qa` },
  {
    name: 'report-bars',
    role: 'issuer',
    path: l => `/${l}/dashboard/competitions/${IDS.closed}/report`,
    act: async page => page.locator('label:has(input[name="report-view"][value="bars"])').click(),
  },
  {
    name: 'report-timeline',
    role: 'issuer',
    path: l => `/${l}/dashboard/competitions/${IDS.closed}/report`,
    act: async page => page.locator('label:has(input[name="report-view"][value="timeline"])').click(),
  },
  { name: 'plans-dashboard', role: 'issuer', path: l => `/${l}/dashboard/billing/plans` },
  { name: 'account-appearance', role: 'issuer', path: l => `/${l}/dashboard/account` },
]

const VIEWPORTS = [
  { width: 1280, height: 900 },
  { width: 390, height: 844 },
] as const

test.describe('FEEDBACK_R1 visual pass (mocked API)', () => {
  test.skip(!SHOTS, 'Set E2E_FEEDBACK_SCREENSHOTS=1 to capture the round-1 screenshots')
  test.skip(({ isMobile }) => isMobile, 'Desktop project only (viewports are set per shot)')
  test.describe.configure({ mode: 'parallel' })

  for (const shot of SHOT_LIST) {
    test(shot.name, async ({ page, baseURL }) => {
      test.setTimeout(180_000)
      mkdirSync(OUT_DIR, { recursive: true })
      await mockApi(page, { role: shot.role })
      const overflow: string[] = []
      for (const theme of ['light', 'dark'] as const) {
        await startMockSession(page, baseURL!, theme, shot.role !== 'guest')
        for (const viewport of VIEWPORTS) {
          for (const locale of ['ar', 'en'] as const) {
            await page.setViewportSize(viewport)
            await page.goto(shot.path(locale))
            await settle(page)
            if (shot.act) {
              await shot.act(page, locale)
              await settle(page, 500)
            }
            // Full-page captures need the page at the top with nothing focused (sticky bars, skip link).
            await page.evaluate(() => {
              (document.activeElement as HTMLElement | null)?.blur()
              window.scrollTo(0, 0)
            })
            await page.waitForTimeout(150)
            const scrollWidth = await page.evaluate(() => document.documentElement.scrollWidth)
            if (scrollWidth > viewport.width + 1) overflow.push(`${shot.name} ${locale} ${theme} ${viewport.width}: ${scrollWidth}px`)
            await page.screenshot({ path: `${OUT_DIR}${shot.name}-${locale}-${theme}-${viewport.width}.png`, fullPage: !shot.viewportOnly })
          }
        }
      }
      expect(overflow, 'pages must not scroll sideways (SCREENS S1)').toEqual([])
    })
  }
})
