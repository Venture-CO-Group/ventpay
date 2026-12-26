import { useToast } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import { outcomeOfFlash, type RevokeOutcome } from './publicLinkRevoke'

// The toast of a public-link revoke (M7.7), shared by the button (a refusal) and the
// document page (the success, which arrives as the redirect's flash on a page whose
// button is already gone — the link was the last live one).
export function usePublicLinkToast() {
  const { t } = useI18n()
  const { toast } = useToast()

  const announce = (outcome: RevokeOutcome): void => {
    toast({
      title: t(`publicLink.toast.${outcome.key}`),
      variant: outcome.variant,
      // An error stays until read; a success fades.
      duration: outcome.variant === 'danger' ? 0 : 5000,
    })
  }

  const announceFlash = (revoked: number | null): void => {
    const outcome = outcomeOfFlash(revoked)
    if (outcome) announce(outcome)
  }

  return { announce, announceFlash }
}
