import type { VtBadgeTone } from '@venture-co-group/ui'

// Connect V6a: a merchant payment as the admin lists receive it — every amount
// formatted by the server, the minor units only for the dialog's hint.
export type MerchantPaymentStatus =
  | 'requires_payment_method'
  | 'requires_action'
  | 'processing'
  | 'succeeded'
  | 'partially_refunded'
  | 'refunded'
  | 'failed'
  | 'canceled'
  | 'expired'

export type MerchantPaymentRow = {
  id: string
  merchantId: string
  customerId: string
  purpose: 'deposit' | 'balance' | 'full' | 'pass'
  status: MerchantPaymentStatus
  amount: string
  amountMinor: number
  currency: string
  refunded: string
  offSession: boolean
  disputed: boolean
  failureCode: string | null
  createdAt: string
}

export function merchantPaymentTone(status: MerchantPaymentStatus): VtBadgeTone {
  if (status === 'succeeded') return 'success'
  if (status === 'failed' || status === 'canceled' || status === 'expired') return 'danger'
  if (status === 'partially_refunded' || status === 'refunded') return 'neutral'
  return 'warning'
}
