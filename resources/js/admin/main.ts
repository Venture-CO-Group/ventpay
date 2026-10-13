import { createApp, h, type DefineComponent } from 'vue'
import { createInertiaApp } from '@inertiajs/vue3'
import { VentureUI } from '@venture-co-group/ui'
import { createI18n } from 'vue-i18n'

// The design system's tokens and the component library's styles, imported
// once, here. Nothing else in this application is allowed to declare a
// colour, a spacing or a font (CLAUDE.md §11) — the contract test in
// tests/Contract/FrontendUsesOnlyTokensTest.php is what makes that true
// rather than intended.
import '@venture-co-group/design/tokens.css'
import '@venture-co-group/design/utilities.css'
import '@venture-co-group/ui/style.css'

import en from './i18n/en'
import hu from './i18n/hu'

// EN is the base and HU the first translation (specifikáció 20.3). The rest
// arrive as their own bundles; nothing here assumes there are only two.
//
// `legacy: false` because the composition API is the one this application
// uses, and the legacy mode silently changes what `t` means inside setup().
// The language picker's choice wins over the server's default, per browser.
const storedLocale = (() => {
    try {
        return window.localStorage.getItem('ventpay.admin.locale')
    } catch {
        return null
    }
})()

const i18n = createI18n({
    legacy: false,
    locale: storedLocale === 'hu' || storedLocale === 'en' ? storedLocale : document.documentElement.lang || 'en',
    fallbackLocale: 'en',
    messages: { en, hu },
})

void createInertiaApp({
    title: (title) => (title ? `${title} · ventPay` : 'ventPay'),
    resolve: (name) => {
        const pages = import.meta.glob<DefineComponent>('./Pages/**/*.vue', { eager: true })
        const page = pages[`./Pages/${name}.vue`]

        if (!page) {
            // Louder than a blank screen. A missing page component renders as
            // nothing at all otherwise, and "nothing at all" is the hardest
            // failure to diagnose from a screenshot.
            throw new Error(`No admin page component for "${name}".`)
        }

        return page
    },
    setup({ el, App, props, plugin }) {
        createApp({ render: () => h(App, props) })
            .use(plugin)
            .use(i18n)
            .use(VentureUI)
            .mount(el)
    },
})
