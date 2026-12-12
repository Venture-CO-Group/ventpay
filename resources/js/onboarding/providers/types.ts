import type { ClientBootstrap } from '../bootstrap'

/** What the page hands a provider's glue. */
export interface MountOptions {
    /** Where the component goes. */
    container: HTMLElement
    /** ventPay's component names: onboarding, management, notifications. */
    components: string[]
    /** The first bootstrap, already fetched: its key and language. */
    bootstrap: ClientBootstrap
    /** Its secret while no component has asked for it yet: `takeOnce` it. */
    unused: Unused
    /** A fresh bootstrap, as often as the component asks (the nonce-bound refresh). */
    refresh: () => Promise<ClientBootstrap>
    /** The provider's loader script, as the server's CSP names it. */
    loaderUrl: string
    /** The page's language. */
    locale: string
    /** The merchant left the component (finished or closed it). */
    onExit: () => void
}

export type Mount = (options: MountOptions) => Promise<void>

/** A fetched secret not yet handed to a component. */
export interface Unused {
    value: { s: string; e: number } | null
}

/**
 * The unused secret, once, and only while it has a margin before it expires
 * (then null: the caller asks for a fresh one). A page whose provider script
 * failed to load keeps its secret for the retry, so a retry spends no refresh.
 */
export function takeOnce(unused: Unused, nowSeconds: number = Date.now() / 1000): string | null {
    const held = unused.value
    unused.value = null

    return held !== null && held.e - 30 > nowSeconds ? held.s : null
}

/**
 * Loads a provider script from an address the page's CSP allows. Done means
 * the provider's global is there (`ready`): a tag already on the page without
 * it — a load that failed or never finished — is replaced, and a failed load
 * takes its tag away, so the page's retry starts clean.
 */
export function loadScript(src: string, ready: () => boolean, doc: Document = document): Promise<void> {
    return new Promise((resolve, reject) => {
        const existing = doc.querySelector<HTMLScriptElement>(`script[src="${src.replace(/["\\]/g, '\\$&')}"]`)

        if (existing !== null) {
            if (ready()) {
                resolve()
                return
            }

            existing.remove()
        }

        const script = doc.createElement('script')
        const fail = (): void => {
            script.remove()
            reject(new Error('provider script failed to load'))
        }

        script.src = src
        script.async = true
        script.addEventListener('load', () => (ready() ? resolve() : fail()))
        script.addEventListener('error', fail)
        doc.head.appendChild(script)
    })
}
