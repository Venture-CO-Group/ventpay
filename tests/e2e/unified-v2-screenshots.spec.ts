import { mkdirSync } from 'node:fs'
import { join, resolve } from 'node:path'
import { expect, test, type Page } from '@playwright/test'

/*
 * Unified UI v2 · screenshots beside the Figma screens ("Venture Apps — Unified UI v2",
 * page 11 · ventPay, 13 frames at 1440 wide): `docs/screenshots/unified-v2/app/<NN-name>.png`;
 * the Figma renders are in `docs/screenshots/unified-v2/figma/`. Pairing and deviations:
 * `docs/screenshots/unified-v2/README.md`. The e2e database's seed only.
 *
 * Not part of the regular run: `SCREENSHOTS=1 npx playwright test tests/e2e/unified-v2-screenshots.spec.ts`.
 */
test.skip(!process.env.SCREENSHOTS, 'screenshots are generated on demand (SCREENSHOTS=1)')

const OUT = resolve('docs/screenshots/unified-v2/app')

/** [file, path] in the Figma order. `first:` opens the first record of a list. */
const SCREENS: [string, string][] = [
  ['01-home', '/admin'],
  ['02-payments', '/admin/payments'],
  ['03-subscriptions', '/admin/subscriptions'],
  ['04-customers', '/admin/customers'],
  ['05-customer-detail', 'first:/admin/customers'],
  ['06-documents', '/admin/documents'],
  ['07-dunning', '/admin/dunning'],
  ['08-ledger', '/admin/ledger'],
  ['09-token-wallets', '/admin/tokens'],
  ['10-catalogue', '/admin/catalog'],
  ['11-connectors', '/admin/connectors'],
  ['12-audit-log', '/admin/audit'],
  ['13-platform-admin', '/admin/platform'],
]

test.beforeAll(() => {
  mkdirSync(OUT, { recursive: true })
})

async function settle(page: Page): Promise<void> {
  await page.waitForLoadState('networkidle').catch(() => undefined)
  await page.evaluate(() => document.fonts.ready)
  await page.addStyleTag({ content: '*, *::before, *::after { animation: none !important; transition: none !important; caret-color: transparent !important; }' })
}

for (const [file, route] of SCREENS) {
  test(file, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 })
    const list = route.startsWith('first:') ? route.slice('first:'.length) : route
    await page.goto(`/__e2e/login?role=owner&tenant=e2e-alfa&to=${encodeURIComponent(list)}`)

    if (route.startsWith('first:')) {
      const link = page.locator(`main a[href^="${list}/"]:not([href$="/new"])`).first()
      await expect(link).toBeVisible()
      await link.click()
      await expect(page).toHaveURL(new RegExp(`${list}/[^/]+$`))
    }

    await settle(page)
    await page.screenshot({ path: join(OUT, `${file}.png`) })
  })
}
