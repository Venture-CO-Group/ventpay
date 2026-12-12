// The `stripe-connect` component (ADR 0012 5.): Connect.js from the
// provider's own origin, never self-hosted, then its embedded components.
// Only this file of ventPay's hosted page knows the provider.
import { loadScript, type Mount } from './types'

interface ConnectElement extends HTMLElement {
    setOnExit?: (listener: () => void) => void
}

interface ConnectInstance {
    create: (tagName: string) => ConnectElement
}

interface ConnectLoader {
    init: (params: {
        publishableKey: string
        fetchClientSecret: () => Promise<string>
        locale?: string
    }) => ConnectInstance
}

declare global {
    interface Window {
        StripeConnect?: ConnectLoader & { onLoad?: () => void }
    }
}

const TAGS: Record<string, string> = {
    onboarding: 'account-onboarding',
    management: 'account-management',
    notifications: 'notification-banner',
}

// ventPay's languages as the component names them.
const LOCALES: Record<string, string> = {
    en: 'en-GB',
    hu: 'hu-HU',
    de: 'de-DE',
    fr: 'fr-FR',
    it: 'it-IT',
    es: 'es-ES',
    ru: 'ru-RU',
}

export const mountStripeConnect: Mount = async (options) => {
    if (options.bootstrap.k === null) {
        throw new Error('stripe-connect: no publishable key')
    }

    await loadScript(options.loaderUrl)

    const loader = window.StripeConnect

    if (loader === undefined || typeof loader.init !== 'function') {
        throw new Error('stripe-connect: loader missing')
    }

    // The first secret is the one already fetched; every later one is new.
    let first: string | null = options.bootstrap.s
    const language = options.bootstrap.l ?? options.locale

    const instance = loader.init({
        publishableKey: options.bootstrap.k,
        fetchClientSecret: async () => {
            if (first !== null) {
                const secret = first
                first = null

                return secret
            }

            return (await options.refresh()).s
        },
        locale: LOCALES[language],
    })

    for (const component of options.components) {
        const tag = TAGS[component]

        if (tag === undefined) {
            continue
        }

        const element = instance.create(tag)

        if (component === 'onboarding' && typeof element.setOnExit === 'function') {
            element.setOnExit(options.onExit)
        }

        options.container.appendChild(element)
    }
}
