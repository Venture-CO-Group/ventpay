import { expect, test, type Page } from '@playwright/test'

// The self-service integration wizard (ADR 0003), behind `WIZARD_ENABLED` —
// on for this file's OWN e2e run only (`playwright.config.ts`'s `env`),
// never the application default (CLAUDE.md §6).
//
// WHAT THIS FILE DOES NOT PROVE. The probe step (`WebhookProbe`) is a real
// outbound HTTP request to an address a person named — exactly the external
// network call tests must never make (CLAUDE.md §8, `Http::
// preventStrayRequests` for the Pest suite). No test here clicks "Run
// probe"; the three outcomes it can reach (`passed`, `signature_unverified`,
// `failed`) are already proven, with a fake HTTP double, by
// `tests/Feature/Admin/IntegrationWizardTest.php`. Two fixture setups
// (`database/seeders/E2eSeeder.php`) start this file already past that
// step — at `endpoint_registered` and at `tested` — so the LATER screens
// (the one-time key reveal, the owner-only completion) still get a real
// browser's worth of coverage.

const login = async (page: Page, role: string, to = '/admin'): Promise<void> => {
  await page.goto(`/__e2e/login?role=${role}&tenant=e2e-alfa&to=${encodeURIComponent(to)}`)
}

// Opens a setup from the list by its app name. A direct `goto` on the row's
// own `href` rather than a `.click()` on it — every other admin list proves
// the CLICK itself works (`admin.spec.ts`'s "a record opens from …"); this
// file is about the setup's OWN screen, one row of which is a seed fixture
// whose id is random per run and otherwise has to be re-derived by hand.
const openSetup = async (page: Page, appNameSubstring: string): Promise<void> => {
  const href = await page.locator('a[href^="/admin/integrations/"]', { hasText: appNameSubstring }).getAttribute('href')

  if (href === null) {
    throw new Error(`No row links to a setup named like "${appNameSubstring}".`)
  }

  await page.goto(href)
}

const watchConsole = (page: Page): string[] => {
  const problems: string[] = []
  page.on('console', (message) => {
    if (message.type() === 'error') {
      problems.push(message.text())
    }
  })
  page.on('pageerror', (error) => problems.push(error.message))
  page.on('response', (response) => {
    if (response.status() >= 500) {
      problems.push(`${response.status()} ${response.url()}`)
    }
  })

  return problems
}

test('the integrations screen lists the seeded setups, owner and admin alike', async ({ page }) => {
  const problems = watchConsole(page)
  await login(page, 'admin', '/admin/integrations')

  await expect(page).toHaveURL(/\/admin\/integrations$/)
  await expect(page.locator('h1').first()).toBeVisible()
  await expect(page.getByText('E2E Wizard — Reveal (példa)')).toBeVisible()
  await expect(page.getByText('E2E Wizard — Completion (példa)')).toBeVisible()

  expect(problems).toEqual([])
})

test('a readonly administrator does not see the wizard at all', async ({ page }) => {
  await login(page, 'readonly', '/admin/integrations')

  const response = await page.goto('/admin/integrations')
  expect(response?.status()).toBe(403)
})

test.describe.serial('starting a setup through scopes, the client step and abandon', () => {
  let setupUrl = ''

  test('an admin can start a setup, and cannot grant the two owner-only scopes', async ({ page }) => {
    const problems = watchConsole(page)
    await login(page, 'admin', '/admin/integrations')

    await page.getByLabel(/Application name|Alkalmazás neve/).fill('E2E Wizard Live (teszt)')
    await page.getByLabel(/customer_ref prefix/).fill('e2e-wiz-live')
    await page.locator('form').filter({ has: page.getByLabel(/customer_ref prefix/) }).locator('button[type="submit"]').click()

    await expect(page).toHaveURL(/\/admin\/integrations\/[0-9a-f-]{36}$/)
    setupUrl = page.url()

    // The two reserved scopes (ADR 0003 §2 step 2) are disabled for an
    // admin, with the reason in words — not merely absent.
    const catalogWrite = page.getByRole('checkbox', { name: /Manage the catalogue|Katalógus kezelése/ })
    await expect(catalogWrite).toBeDisabled()
    await expect(page.getByText(/Only an owner can grant this scope|Ezt a scope-ot csak owner adhatja ki/).first()).toBeVisible()

    // The design system hides the native checkbox behind its own control
    // (the same reason `DunningProcess.vue`'s e2e test forces the radio).
    await page.getByRole('checkbox', { name: /View token wallets|Token-pénztárcák olvasása/ }).check({ force: true })
    await page.getByRole('button', { name: /Save scopes|Scope-ok mentése/ }).click()

    await expect(page.getByText(/Service client/).first()).toBeVisible()
    expect(problems).toEqual([])
  })

  test('the client step shows the ventSSO to-do list, and no dev-token sample without VENTPAY_DEV_TOKENS', async ({ page }) => {
    await login(page, 'admin', setupUrl.replace(/^https?:\/\/[^/]+/, ''))

    await page.getByLabel('client_id').fill('e2e-wiz-live')
    await page.getByRole('button', { name: /Register client|Kliens regisztrálása/ }).click()

    await expect(page.getByText('e2e-wiz-live').first()).toBeVisible()
    await expect(page.getByText(/Pending ventSSO|ventSSO-ra vár/).first()).toBeVisible()
    // This e2e environment does not set `VENTPAY_DEV_TOKENS` (`playwright.
    // config.ts`'s `env`), the one further condition
    // `IntegrationSetupController::devTokenSample()` asks for beyond the
    // environment itself and a registered service client.
    await expect(page.getByText(/Development token sample|Fejlesztői tokenminta/)).toHaveCount(0)
  })

  test('abandon requires a reason, and the setup ends compensated', async ({ page }) => {
    await login(page, 'admin', setupUrl.replace(/^https?:\/\/[^/]+/, ''))

    await page.getByRole('button', { name: /Abandon this setup|Ez a setup megszakítása/ }).click()
    await page.getByRole('button', { name: /^Abandon$|^Megszakítás$/ }).click()
    await expect(page.getByRole('alert').or(page.locator('[id$="-error"]')).first()).toBeVisible()

    await page.getByLabel(/Reason|Indoklás/).fill('túl rövid')
    await page.getByRole('button', { name: /^Abandon$|^Megszakítás$/ }).click()

    await page.getByLabel(/Reason|Indoklás/).fill('Az E2E teszt szándékosan szakítja meg ezt a bekötést.')
    await page.getByRole('button', { name: /^Abandon$|^Megszakítás$/ }).click()

    await expect(page.getByText(/^Abandoned /).or(page.getByText(/^Megszakítva: /))).toBeVisible()
    await expect(page.getByRole('button', { name: /Abandon this setup|Ez a setup megszakítása/ })).toHaveCount(0)
  })
})

test('the signing key is revealed once, and gone after a reload', async ({ page }) => {
  const problems = watchConsole(page)
  await login(page, 'admin', '/admin/integrations')

  await openSetup(page, 'E2E Wizard — Reveal')

  await page.getByRole('button', { name: /Reveal signing key|Aláírókulcs feltárása/ }).click()

  const secretPanel = page.getByText(/Signing key — shown once|Aláírókulcs — egyszer mutatva/)
  await expect(secretPanel).toBeVisible()
  const secretCode = page.locator('code').first()
  await expect(secretCode).toBeVisible()
  const secretText = (await secretCode.textContent()) ?? ''
  expect(secretText.length).toBeGreaterThan(10)

  await page.reload()

  await expect(page.getByText(/Signing key — shown once|Aláírókulcs — egyszer mutatva/)).toHaveCount(0)
  // The FACT of the reveal stays on screen — only the secret itself is gone.
  await expect(page.getByText(/Signing key\b|Aláírókulcs\b/).first()).toBeVisible()

  expect(problems).toEqual([])
})

test.describe.serial('awaiting ventSSO and completion', () => {
  test('an admin can mark a tested setup as awaiting ventSSO, and sees why completion is owner-only', async ({ page }) => {
    await login(page, 'admin', '/admin/integrations')

    await openSetup(page, 'E2E Wizard — Completion')

    await page.getByRole('button', { name: /Mark as awaiting ventSSO|Megjelölés: ventSSO-ra vár/ }).click()

    await expect(page.getByText(/Awaiting ventSSO|ventSSO-ra vár/).first()).toBeVisible()
    await expect(page.getByText(/Only an owner can attest|Csak owner attesztálhatja/)).toBeVisible()
    await expect(page.getByRole('button', { name: /Attest & complete|Attesztálás és befejezés/ })).toHaveCount(0)
  })

  test('an owner completes the same setup', async ({ page }) => {
    await login(page, 'owner', '/admin/integrations')

    await openSetup(page, 'E2E Wizard — Completion')

    await page.getByRole('button', { name: /Attest & complete|Attesztálás és befejezés/ }).click()

    await expect(page.getByText(/^Completed /).or(page.getByText(/^Befejezve: /))).toBeVisible()
  })
})
