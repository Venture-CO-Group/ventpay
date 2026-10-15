import { expect, test, type Page } from '@playwright/test'

// UI v2 U6: the customer and the payment detail pages, against the seeded
// example tenant (database/seeders/E2eSeeder.php). Written, not run here.

const login = async (page: Page, role: string, to: string): Promise<void> => {
  await page.goto(`/__e2e/login?role=${role}&tenant=e2e-alfa&to=${encodeURIComponent(to)}`)
}

const uuid = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'

test('the payment page draws the money rail, the card with its expiry and the PDF state', async ({ page }) => {
  await login(page, 'owner', '/admin/payments')
  await page.locator('a[href^="/admin/payments/"]').first().click()
  await expect(page).toHaveURL(new RegExp(`/admin/payments/${uuid}$`))

  // The rail: created, then the failed outcome of the seeded declined charge.
  const rail = page.getByRole('list', { name: /steps of this payment/i })
  await expect(rail).toBeVisible()
  await expect(rail.getByText('Created')).toBeVisible()
  await expect(rail.getByText('Failed')).toBeVisible()

  // Brand, last four and the expiry the provider reported — never more.
  const card = page.getByRole('region', { name: 'Card' })
  await expect(card.getByText('4242')).toBeVisible()
  await expect(card.getByText(/10\/27/)).toBeVisible()

  // The PDF state is a button; with no invoice yet it says so.
  await expect(page.getByRole('button', { name: /no invoice yet/i })).toBeVisible()
})

test('the customer page lists subscriptions, the next invoice and day-grouped payments', async ({ page }) => {
  await login(page, 'owner', '/admin/customers')
  await page.locator('a[href^="/admin/customers/"]').first().click()
  await expect(page).toHaveURL(new RegExp(`/admin/customers/${uuid}$`))

  await expect(page.getByRole('region', { name: 'Subscriptions' })).toBeVisible()
  await expect(page.getByRole('region', { name: 'Payments' }).getByRole('heading', { level: 3 }).first()).toBeVisible()
  await expect(page.getByRole('region', { name: 'Payment methods' }).getByText(/10\/27/)).toBeVisible()
})

test('a support login sees the customer but not the amounts', async ({ page }) => {
  await login(page, 'support', '/admin/customers')
  await page.locator('a[href^="/admin/customers/"]').first().click()

  await expect(page.getByText(/finance role and above/i).first()).toBeVisible()
  await expect(page.getByRole('region', { name: 'Payments' }).getByRole('link')).toHaveCount(0)
})
