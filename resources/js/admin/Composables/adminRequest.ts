// The two JSON calls the shell makes outside Inertia's page cycle (the
// command palette and the bell). Both are session-authenticated like every
// admin screen, so they carry the CSRF token; a write also carries an
// Idempotency-Key. A redirect means the session ended: the shell reloads and
// lands on the sign-in, instead of following a cross-origin redirect.

export class SignedOut extends Error {}

/** Thrown only for `strict` calls: the HTTP status of a refusal, for a caller that tells them apart. */
export class RequestFailed extends Error {
  readonly status: number

  constructor(status: number) {
    super(`request failed: ${status}`)
    this.status = status
  }
}

const csrf = (): string => document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? ''

export async function adminRequest<T>(
  method: 'GET' | 'POST',
  url: string,
  options: { body?: unknown; write?: boolean; strict?: boolean; signal?: AbortSignal } = {},
): Promise<T | null> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    'X-CSRF-TOKEN': csrf(),
    'X-Requested-With': 'XMLHttpRequest',
  }

  if (options.body !== undefined) headers['Content-Type'] = 'application/json'
  if (options.write === true) headers['Idempotency-Key'] = crypto.randomUUID()

  const response = await fetch(url, {
    method,
    headers,
    credentials: 'same-origin',
    redirect: 'manual',
    signal: options.signal,
    body: options.body === undefined ? undefined : JSON.stringify(options.body),
  })

  if (response.type === 'opaqueredirect' || response.status === 401) throw new SignedOut()
  if (!response.ok) {
    if (options.strict === true) throw new RequestFailed(response.status)

    return null
  }
  if (response.status === 204) return null

  return (await response.json()) as T
}
