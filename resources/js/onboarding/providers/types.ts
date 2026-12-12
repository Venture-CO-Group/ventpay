import type { ClientBootstrap } from '../bootstrap'

/** What the page hands a provider's glue. */
export interface MountOptions {
    /** Where the component goes. */
    container: HTMLElement
    /** ventPay's component names: onboarding, management, notifications. */
    components: string[]
    /** The first bootstrap, already fetched. */
    bootstrap: ClientBootstrap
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

/** Loads a script once, from an address the page's CSP allows. */
export function loadScript(src: string): Promise<void> {
    return new Promise((resolve, reject) => {
        const existing = document.querySelector<HTMLScriptElement>(`script[src="${CSS.escape(src)}"]`)

        if (existing !== null) {
            resolve()
            return
        }

        const script = document.createElement('script')
        script.src = src
        script.async = true
        script.addEventListener('load', () => resolve())
        script.addEventListener('error', () => reject(new Error('provider script failed to load')))
        document.head.appendChild(script)
    })
}
