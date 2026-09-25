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
  { path: '/admin/documents', shows: 'Példa Ügyfél Kft.' },
  { path: '/admin/payments', shows: 'Példa Ügyfél Kft.' },
  { path: '/admin/dunning', shows: 'Példa Ügyfél Kft.' },
  { path: '/admin/ledger' },
  { path: '/admin/tokens', shows: 'Példa Ügyfél Kft.' },
  { path: '/admin/connectors', shows: 'Példa sandbox' },
  { path: '/admin/audit' },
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

test('a detail page opens from each list', async ({ page }) => {
  const problems = watchConsole(page)
  await login(page, 'owner', '/admin/customers')

  for (const list of ['/admin/customers', '/admin/documents', '/admin/payments', '/admin/dunning', '/admin/tokens', '/admin/catalog']) {
    await page.goto(list)
    const detail = page.locator(`a[href^="${list}/"]`).first()
    await expect(detail).toBeVisible()
    await detail.click()
    await expect(page.locator('h1').first()).toBeVisible()
  }

  expect(problems).toEqual([])
})

test('a readonly administrator does not see personal data or money screens', async ({ page }) => {
  await login(page, 'readonly', '/admin')

  for (const path of ['/admin/customers', '/admin/documents', '/admin/connectors', '/admin/audit']) {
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

  // The design system hides the native radio behind its own control.
  await page.locator('input[type="radio"][value="at"]').check({ force: true })
  await page.locator('input[type="datetime-local"]').fill(local)
  await page.locator('form').filter({ has: page.locator('input[type="radio"][value="at"]') })
    .locator('button[type="submit"]').click()

  await expect(page.getByRole('status')).toContainText(local.slice(0, 10))
  expect(problems).toEqual([])
})
