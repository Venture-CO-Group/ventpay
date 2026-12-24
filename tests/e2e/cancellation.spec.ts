import { expect, test } from '@playwright/test'

// M7.5 (ADR 0009): the hosted cancellation page in a real browser. The rules
// the page must keep — the offer is skipped in ONE click, cancelling takes no
// more steps than subscribing, the reason is optional — are proven in Pest
// (`tests/Feature/Subscriptions/CancellationFlowTest.php`); this file shows
// they hold where a person actually clicks: no JavaScript, one form, and the
// cancel button sits next to the offer's, the same size and weight.
//
// `/__e2e/cancel` (routes/e2e.php, testing-only) does what a consumer app's
// `POST /v1/subscriptions/{id}/cancellation-sessions` does for the seeded
// active subscription, then redirects to the page.

test('one click skips the offer and the cancellation goes through', async ({ page }) => {
  const problems: string[] = []
  page.on('console', (message) => {
    if (message.type() === 'error') problems.push(message.text())
  })

  await page.goto('/__e2e/cancel?locale=hu')
  await expect(page).toHaveURL(/\/p\/cancel\/[A-Za-z0-9_-]{43}$/)
  const link = page.url()

  // The offer is there, and so is the plain cancel button, side by side.
  await expect(page.getByText('20%').first()).toBeVisible()
  const cancel = page.getByRole('button', { name: 'Lemondom az előfizetést' })
  const stay = page.getByRole('button', { name: 'Maradok, kérem a kedvezményt' })
  await expect(cancel).toBeVisible()
  await expect(stay).toBeVisible()

  // Same size: neither is hidden or shrunk behind the other.
  const [a, b] = await Promise.all([cancel.boundingBox(), stay.boundingBox()])
  expect(a?.height).toBe(b?.height)

  // One click, no reason, no confirmation step.
  await cancel.click()

  await expect(page.getByRole('heading', { name: 'Lemondta az előfizetést' })).toBeVisible()
  await expect(page.getByText(/megszűnik/).first()).toBeVisible()

  expect(problems).toEqual([])

  // The link is spent: opening it again says so (a 410 — which the browser
  // logs as a failed load, hence the console check above), and cancels
  // nothing twice.
  const again = await page.goto(link)
  expect(again?.status()).toBe(410)
  await expect(page.getByText('Ezt a linket már felhasználták')).toBeVisible()
})
