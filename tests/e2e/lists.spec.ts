import { expect, test, type Page } from '@playwright/test'

// The lists (UI v2 U5): the URL holds the filters and the open drawer, a view
// can be saved and chosen again, and the export is one click away. Written
// against the e2e seed's tenant; it asserts the behaviour, not the seed's rows.

const login = async (page: Page, role: string, to: string): Promise<void> => {
  await page.goto(`/__e2e/login?role=${role}&tenant=e2e-alfa&to=${encodeURIComponent(to)}`)
}

test('a filter in the URL shows as a chip in the filter bar, and survives a reload', async ({ page }) => {
  await login(page, 'finance', '/admin/payments?currency=HUF')

  await expect(page.getByRole('group', { name: /Filters|Szűrők/ }).first()).toContainText('HUF')

  await page.reload()
  await expect(page).toHaveURL(/currency=HUF/)
  await expect(page.getByRole('group', { name: /Filters|Szűrők/ }).first()).toContainText('HUF')
})

test('a filter the list does not accept lands on the plain list, with a notice', async ({ page }) => {
  await login(page, 'finance', '/admin/payments?state=nincs-ilyen')

  await expect(page).toHaveURL(/\/admin\/payments$/)
  await expect(page.getByRole('status').filter({ hasText: /does not accept|nem fogad el/ })).toBeVisible()
})

test('the drawer is deep-linkable: an id that is not here says so, and Escape closes it into the URL', async ({ page }) => {
  await login(page, 'finance', '/admin/payments?open=00000000-0000-4000-8000-000000000000')

  const drawer = page.getByRole('dialog')
  await expect(drawer).toContainText(/not here|nincs itt/)

  await page.keyboard.press('Escape')
  await expect(drawer).toHaveCount(0)
  await expect(page).not.toHaveURL(/open=/)
})

test('a malformed open id is refused to the plain list, not guessed at', async ({ page }) => {
  await login(page, 'finance', '/admin/payments?open=nem-uuid')

  await expect(page).toHaveURL(/\/admin\/payments$/)
})

test('a saved view is created from the current filters and chosen again from the menu', async ({ page }) => {
  await login(page, 'finance', '/admin/payments?currency=HUF')

  const name = `HUF ${Date.now()}`
  await page.getByRole('button', { name: /Save current view|Jelenlegi nézet mentése/ }).click()
  await page.getByPlaceholder(/View name|Nézet neve/).fill(name)
  await page.getByRole('button', { name: /^(Save|Mentés)$/ }).click()

  const views = page.getByRole('region', { name: /Saved views|Mentett nézetek/ })
  await expect(views).toContainText(name)

  await page.goto('/admin/payments')
  await views.getByText(name).click()
  await expect(page).toHaveURL(/currency=HUF/)
})

test('the readonly role has no customer list to filter or export', async ({ page }) => {
  await login(page, 'readonly', '/admin/subscriptions')

  // Subscriptions are open to every role, and offer the export.
  await expect(page.getByRole('button', { name: /Export CSV|CSV export/ })).toBeVisible()

  const response = await page.goto('/admin/customers?q=a')
  expect(response?.status()).toBe(403)
})
