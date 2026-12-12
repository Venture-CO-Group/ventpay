// The `client_bootstrap` blob (ADR 0012 5., owner decision #149 A): base64url
// JSON `{ v, c, s, k, e, l? }`. ventPay's own hosted onboarding page opens it
// here; elsewhere only `@venture-co-group/sdk` does. Version 1 only — an
// unknown version is refused, never guessed at.

export interface ClientBootstrap {
    /** Format version: 1. */
    v: 1
    /** Which provider component loads it: the glue is chosen by this. */
    c: string
    /** The session secret — a bearer credential, never logged or stored. */
    s: string
    /** The provider's public key, or null. */
    k: string | null
    /** Expiry, unix seconds. */
    e: number
    /** The component's language (two letters), when the app named one. */
    l?: string
}

export function decodeBootstrap(blob: string): ClientBootstrap {
    const base64 = blob.replace(/-/g, '+').replace(/_/g, '/')
    const padded = base64 + '='.repeat((4 - (base64.length % 4)) % 4)
    const bytes = Uint8Array.from(atob(padded), (ch) => ch.charCodeAt(0))
    const parsed: unknown = JSON.parse(new TextDecoder().decode(bytes))

    if (typeof parsed !== 'object' || parsed === null) {
        throw new Error('bootstrap: not an object')
    }

    const value = parsed as Record<string, unknown>

    if (value.v !== 1 || typeof value.c !== 'string' || typeof value.s !== 'string' || typeof value.e !== 'number') {
        throw new Error('bootstrap: unsupported format')
    }

    return {
        v: 1,
        c: value.c,
        s: value.s,
        k: typeof value.k === 'string' ? value.k : null,
        e: value.e,
        ...(typeof value.l === 'string' ? { l: value.l } : {}),
    }
}
