import { mountStripeConnect } from './stripeConnect'
import type { Mount } from './types'

/**
 * The glue for each component the bootstrap's header can name. `null` (the
 * Null driver) has none: the page says so and offers the way back.
 */
export const providers: Record<string, Mount | undefined> = {
    'stripe-connect': mountStripeConnect,
}
