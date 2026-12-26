// The words of the "revoke public link" button on a document page (M7.7), with no
// Vue and no DOM so `node --test` can drive them. The write is the server's
// `POST /admin/documents/{id}/public-link/revoke`; this only decides which toast
// a redirect's flash (how many links it withdrew) or a refusal's status earns.

export type RevokeOutcome = {
  variant: 'success' | 'info' | 'danger'
  // A key under `publicLink.toast.` in the admin catalogue.
  key: 'done' | 'nothing' | 'forbidden' | 'missing' | 'signedOut' | 'busy' | 'failed'
}

/** One Idempotency-Key per intention: kept across a retry, renewed only once the write went through. */
export const newRevokeKey = (): string => crypto.randomUUID()

/** The redirect's flash: the count the server withdrew; null on any plain visit. */
export function outcomeOfFlash(revoked: number | null | undefined): RevokeOutcome | null {
  if (revoked === null || revoked === undefined) return null
  // Nothing live left to withdraw is the same end state, said calmly.
  return revoked > 0 ? { variant: 'success', key: 'done' } : { variant: 'info', key: 'nothing' }
}

/** A non-redirect answer: the status the admin session, the role guard or the idempotency middleware gave. */
export function outcomeOfRefusal(status: number): RevokeOutcome {
  switch (status) {
    case 401:
    case 419:
      return { variant: 'danger', key: 'signedOut' }
    case 403:
      return { variant: 'danger', key: 'forbidden' }
    case 404:
      return { variant: 'danger', key: 'missing' }
    case 409:
      return { variant: 'danger', key: 'busy' }
    default:
      return { variant: 'danger', key: 'failed' }
  }
}
