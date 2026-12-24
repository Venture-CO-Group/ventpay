import { expect, test, type Page } from '@playwright/test'

// Every admin screen, in a real browser, against the seeded example tenant
// (database/seeders/E2eSeeder.php). What each check proves: the page renders
// (no server error, the Vue app mounted with its heading), it shows the
// tenant's own data, and nothing was thrown in the browser console.

const login = async (page: Page, role: string, to = '/admin'): Promise<void> => {
  await page.goto(`/__e2e/login?role=${role}&tenant=e2e-alfa&to=${encodeURIComponent(to)}`)
}

const watchConsole = (page: Page): string[] => {
  const problems: string[] = []
  page.on('console', (message) => {
    if (message.type() === 'error') {
      problems.push(message.text())
    }
  })
  page.on('pageerror', (error) => problems.push(error.message))
  // A server error on any request the page makes, by URL — a console line
  // alone does not say which.
  page.on('response', (response) => {
    if (response.status() >= 500) {
      problems.push(`${response.status()} ${response.url()}`)
    }
  })

  return problems
}

const screens: Array<{ path: string; shows?: string }> = [
  { path: '/admin' },
  // The list shows the money rail, not names — its own check below.
  { path: '/admin/subscriptions' },
  { path: '/admin/customers', shows: 'Példa Ügyfél Kft.' },
  { path: '/admin/catalog', shows: 'Pro (példa)' },
  { path: '/admin/catalog/coupons', shows: 'E2E-HUSZ' },
  // M7.5: the seeded save offer, by its coupon.
  { path: '/admin/retention', shows: 'E2E-HUSZ' },
  { path: '/admin/documents', shows: 'Példa Ügyfél Kft.' },
  { path: '/admin/payments', shows: 'Példa Ügyfél Kft.' },
  { path: '/admin/dunning', shows: 'Példa Ügyfél Kft.' },
  // The seeder books the open invoice: receivable, revenue, output VAT.
  // Localized (HUMAN-QUEUE #98): grouped, with the browser's own `en`
  // Accept-Language — `MoneyDisplay`, not the old ungrouped `Money::formatted()`.
  { path: '/admin/ledger', shows: 'HUF 11,900' },
  { path: '/admin/tokens', shows: 'Példa Ügyfél Kft.' },
  { path: '/admin/connectors', shows: 'Példa sandbox' },
  // The seeder's own writes leave audit rows (the token wallet debit).
  { path: '/admin/audit', shows: 'token_wallet.debited' },
  { path: '/admin/platform' },
]

for (const screen of screens) {
  test(`${screen.path} renders with the tenant's data`, async ({ page }) => {
    const problems = watchConsole(page)
    await login(page, 'owner', screen.path)

    await expect(page).toHaveURL(new RegExp(`${screen.path.replace(/\//g, '\\/')}$`))
    await expect(page.locator('h1').first()).toBeVisible()

    if (screen.shows) {
      await expect(page.getByText(screen.shows).first()).toBeVisible()
    }

    expect(problems).toEqual([])
  })
}

test('the past-due subscription carries the money rail, and says its state in words', async ({ page }) => {
  await login(page, 'owner', '/admin/subscriptions')

  const rail = page.locator('.rail').first()
  await expect(rail).toBeVisible()
  // Motion never carries information alone: the rail says its state in words.
  await expect(rail).toHaveAttribute('role', 'img')
  await expect(rail).toHaveAttribute('aria-label', /\S/)
})

const uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'

// The link to a RECORD, not to a tab: `/admin/catalog/coupons` sits before the
// plan links and matched a looser prefix.
const details: Array<{ list: string; link: string; shows: string }> = [
  { list: '/admin/customers', link: '/admin/customers/', shows: 'Példa Ügyfél Kft.' },
  { list: '/admin/documents', link: '/admin/documents/', shows: 'Példa Ügyfél Kft.' },
  { list: '/admin/payments', link: '/admin/payments/', shows: 'Példa Ügyfél Kft.' },
  { list: '/admin/dunning', link: '/admin/dunning/', shows: 'Példa Ügyfél Kft.' },
  { list: '/admin/tokens', link: '/admin/tokens/', shows: 'Példa Ügyfél Kft.' },
  { list: '/admin/catalog', link: '/admin/catalog/plans/', shows: 'Pro (példa)' },
]

for (const detail of details) {
  test(`a record opens from ${detail.list}`, async ({ page }) => {
    const problems = watchConsole(page)
    // A 4xx on the navigation is a failure too: Inertia shows it in a modal
    // and the URL does not move, so the heading alone would still pass.
    page.on('response', (response) => {
      if (response.status() >= 400 && response.url().includes(detail.link)) {
        problems.push(`${response.status()} ${response.url()}`)
      }
    })
    await login(page, 'owner', detail.list)

    // A record's own link, not the list's "new" action that shares the prefix.
    const link = page.locator(`a[href^="${detail.link}"]:not([href$="/new"])`).first()
    await expect(link).toBeVisible()
    await link.click()

    await expect(page).toHaveURL(new RegExp(`${detail.link.replace(/\//g, '\\/')}${uuid}$`))
    await expect(page.getByText(detail.shows).first()).toBeVisible()
    expect(problems).toEqual([])
  })
}

test('a readonly administrator does not see personal data, money, connectors or the audit', async ({ page }) => {
  await login(page, 'readonly', '/admin')

  for (const path of [
    '/admin/customers', '/admin/documents', '/admin/payments', '/admin/dunning', '/admin/ledger',
    '/admin/tokens', '/admin/catalog', '/admin/connectors', '/admin/audit', '/admin/platform',
  ]) {
    const response = await page.goto(path)
    expect(response?.status()).toBe(403)
  }
})

test('the dunning override reschedules, and the screen says to when', async ({ page }) => {
  const problems = watchConsole(page)
  await login(page, 'finance', '/admin/dunning')

  await page.locator('a[href^="/admin/dunning/"]').first().click()
  await page.locator('form').filter({ has: page.locator('input[type="radio"][value="at"]') })
    .locator('textarea').fill('Példa: az ügyfél fizetésnapra kérte.')

  // A weekday two weeks out, in the tenant's wall clock, as the field sends it.
  const target = new Date(Date.now() + 14 * 24 * 3600 * 1000)
  while (target.getDay() === 0 || target.getDay() === 6) {
    target.setDate(target.getDate() + 1)
  }
  const pad = (n: number): string => String(n).padStart(2, '0')
  const local = `${target.getFullYear()}-${pad(target.getMonth() + 1)}-${pad(target.getDate())}T10:00`

  // The design system hides the native radio behind its own control: click its label, as a person does.
  await page.locator('label', { has: page.locator('input[type="radio"][value="at"]') }).click()
  await expect(page.locator('input[type="radio"][value="at"]')).toBeChecked()
  await page.locator('input[type="datetime-local"]').fill(local)
  await page.locator('form').filter({ has: page.locator('input[type="radio"][value="at"]') })
    .locator('button[type="submit"]').click()

  // The whole wall-clock moment, not only the day: read in the wrong zone, the
  // same field would land an hour or two off, on the same date.
  // The test-mode banner is a status region too: the confirmation is the one that names the date.
  await expect(page.getByRole('status').filter({ hasText: local })).toContainText(local)
  expect(problems).toEqual([])
})
