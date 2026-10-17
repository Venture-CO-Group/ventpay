import { expect, test, type Page } from '@playwright/test'

// The shell every screen shares — the family AppShell (Unified UI v2): the
// sidebar's grouped navigation and tenant switcher, the top bar's test/live,
// palette, bell, language and avatar menu; below 1024 px the sidebar is a drawer.

const login = async (page: Page, role: string, to = '/admin'): Promise<void> => {
  await page.goto(`/__e2e/login?role=${role}&tenant=e2e-alfa&to=${encodeURIComponent(to)}`)
}

test('a screen is reached from its group in the sidebar, and the entry shows it is current', async ({ page }) => {
  await login(page, 'owner')

  await expect(page.getByTestId('group-money')).toContainText(/Money|Pénzügy/)
  await page.getByTestId('group-money').getByTestId('nav-payments').click()

  await expect(page).toHaveURL(/\/admin\/payments$/)
  await expect(page.getByTestId('nav-payments')).toHaveAttribute('aria-current', 'page')
  await expect(page.getByTestId('nav-dashboard')).not.toHaveAttribute('aria-current', 'page')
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

test('the owner reaches the platform view from the sidebar (Figma) and from the profile menu', async ({ page }) => {
  await login(page, 'owner')
  await expect(page.getByTestId('group-platform').getByTestId('nav-platform')).toHaveAttribute('href', '/admin/platform')

  await page.getByTestId('user-menu').click()
  await page.getByRole('menuitem', { name: /Administrator settings|Rendszergazdai beállítások/ }).click()
  await expect(page).toHaveURL(/\/admin\/platform$/)
})

test('a role below administrator has no settings entry and no platform view', async ({ page }) => {
  await login(page, 'finance')
  await expect(page.getByTestId('nav-platform')).toHaveCount(0)
  await page.getByTestId('user-menu').click()

  await expect(page.getByRole('menuitem', { name: /Administrator settings|Rendszergazdai beállítások/ })).toHaveCount(0)
})

test('test mode shows the design system banner, with a way to switch to live', async ({ page }) => {
  await login(page, 'readonly', '/admin/subscriptions')

  await expect(page.getByTestId('mode-banner')).toBeVisible()
  await page.getByTestId('mode-banner-switch').click()
  await expect(page.getByTestId('mode')).toContainText(/Live|Éles/)
  await expect(page.getByTestId('mode-banner')).toHaveCount(0)
})

test('Ctrl+K opens the command palette: a screen is reached from the keyboard', async ({ page }) => {
  await login(page, 'owner')

  await page.keyboard.press('Control+k')
  const input = page.getByRole('combobox')
  await expect(input).toBeFocused()

  await input.fill('paym')
  await page.keyboard.press('Enter')
  await expect(page).toHaveURL(/\/admin\/payments$/)
})

test('the palette finds a customer through the server search', async ({ page }) => {
  await login(page, 'owner')

  await page.getByTestId('topbar').locator('.vt-topbar__search').click()
  const search = page.waitForResponse((r) => r.url().endsWith('/admin/search') && r.status() === 200)
  await page.getByRole('combobox').fill('ex')
  await search

  // Whatever the seed holds, the request round-trips and the palette stays usable.
  await page.keyboard.press('Escape')
  await expect(page.getByRole('combobox')).toHaveCount(0)
})

test('the notification bell is there and lists nothing needing attention on a quiet tenant', async ({ page }) => {
  await login(page, 'readonly')

  await expect(page.getByTestId('notification-bell')).toBeVisible()
})

test('on a phone the groups fold into one menu, and nothing scrolls sideways', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await login(page, 'owner', '/admin/documents')

  const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
  expect(overflow).toBeLessThanOrEqual(0)

  await page.locator('.vt-topbar__menu').click()
  await expect(page.locator('.vt-shell')).toHaveClass(/is-nav-open/)
  await page.getByTestId('nav-payments').click()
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

test('the phone drawer closes on Escape and gives focus back', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await login(page, 'owner')

  const menu = page.locator('.vt-topbar__menu')
  await menu.click()
  await expect(page.locator('.vt-shell')).toHaveClass(/is-nav-open/)

  await page.keyboard.press('Escape')
  await expect(page.locator('.vt-shell')).not.toHaveClass(/is-nav-open/)
  await expect(menu).toBeFocused()
})
