import { expect, test, type Page } from '@playwright/test'

// The top bar every screen shares (2026-10-13, in the family's shape): the
// grouped navigation, the tenant switcher, test/live and the avatar menu.

const login = async (page: Page, role: string, to = '/admin'): Promise<void> => {
  await page.goto(`/__e2e/login?role=${role}&tenant=e2e-alfa&to=${encodeURIComponent(to)}`)
}

test('a screen is reached through its group, and the group shows it is current', async ({ page }) => {
  await login(page, 'owner')

  await page.getByTestId('group-money').click()
  await page.getByTestId('nav-payments').click()

  await expect(page).toHaveURL(/\/admin\/payments$/)
  await expect(page.locator('.group--active')).toContainText(/Money|Pénzügy/)
})

test('the tenant switcher moves the session to another tenant', async ({ page }) => {
  await login(page, 'owner')

  await expect(page.getByTestId('tenant-switch')).toContainText('e2e-alfa')

  await page.getByTestId('tenant-switch').click()
  await page.getByRole('menuitemradio', { name: /e2e-beta/ }).click()

  await expect(page.getByTestId('tenant-switch')).toContainText('e2e-beta')
})

test('test mode is said on every screen', async ({ page }) => {
  await login(page, 'readonly', '/admin/subscriptions')

  await expect(page.getByTestId('mode')).toContainText(/Test mode|Teszt mód/)
})

test('the world switch moves the screens to live and back (ADR 0004 §7)', async ({ page }) => {
  await login(page, 'readonly', '/admin/subscriptions')

  await page.getByTestId('mode-switch').click()
  await page.getByTestId('mode-live').click()
  await expect(page.getByTestId('mode')).toContainText(/Live|Éles/)

  await page.getByTestId('mode-switch').click()
  await page.getByTestId('mode-test').click()
  await expect(page.getByTestId('mode')).toContainText(/Test mode|Teszt mód/)
})

test('the platform view is offered to the owner only', async ({ page }) => {
  await login(page, 'admin')
  await page.getByTestId('group-overview').click()
  await expect(page.getByTestId('nav-platform')).toHaveCount(0)
})

test('on a phone the groups fold into one menu, and nothing scrolls sideways', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await login(page, 'owner', '/admin/documents')

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow).toBeLessThanOrEqual(0)

  await page.getByRole('button', { name: /Menu|Menü/ }).click()
  await page.locator('#admin-mobile-menu').getByRole('link', { name: /Payments|Fizetések/ }).click()
  await expect(page).toHaveURL(/\/admin\/payments$/)
})

test('the language picker switches the whole page, <html lang> included, and it stays', async ({ page }) => {
  await login(page, 'owner')

  await page.getByTestId('locale-switch').click()
  await page.getByRole('menuitemradio', { name: 'Magyar' }).click()

  await expect(page.locator('html')).toHaveAttribute('lang', 'hu')
  await expect(page.getByTestId('group-money')).toContainText('Pénzügy')

  await page.goto('/admin/payments')
  await expect(page.locator('html')).toHaveAttribute('lang', 'hu')
})

test('the tenant switcher names the tenant in view to a screen reader', async ({ page }) => {
  await login(page, 'owner')

  await expect(page.getByTestId('tenant-switch')).toHaveAttribute('aria-label', /e2e-alfa/)
})

test('the phone menu closes on Escape and gives focus back', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await login(page, 'owner')

  const burger = page.getByRole('button', { name: /Menu|Menü/ })
  await burger.click()
  await expect(page.locator('#admin-mobile-menu')).toBeVisible()

  await page.keyboard.press('Escape')
  await expect(page.locator('#admin-mobile-menu')).toHaveCount(0)
  await expect(burger).toBeFocused()
})
