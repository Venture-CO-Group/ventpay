// The hosted onboarding page's entry (Connect V5a). A Vue page built only
// from @venture-co-group/ui (CLAUDE.md 11.), compiled ahead of time — no
// runtime template compiler, no eval, no inline script: the CSP is
// `script-src 'self'` plus the provider's origins and nothing else.
import { createApp } from 'vue'
import { VentureUI } from '@venture-co-group/ui'

import '@venture-co-group/design/fonts.css'
import '@venture-co-group/design/tokens.css'
import '@venture-co-group/design/typography.css'
import '@venture-co-group/ui/style.css'

import OnboardingPage, { type OnboardingLabels } from './OnboardingPage.vue'

const root = document.getElementById('onboarding')

if (root !== null) {
    const data = root.dataset
    const components: unknown = JSON.parse(data.components ?? '[]')
    const labels = JSON.parse(data.labels ?? '{}') as OnboardingLabels

    createApp(OnboardingPage, {
        merchant: data.merchant ?? '',
        nonce: data.nonce ?? '',
        sessionUrl: data.sessionUrl ?? '',
        returnUrl: data.returnUrl ?? '',
        components: Array.isArray(components) ? components.filter((c): c is string => typeof c === 'string') : [],
        loader: data.loader ?? '',
        locale: data.locale ?? 'en',
        testMode: data.testMode === '1',
        labels,
    })
        .use(VentureUI)
        .mount(root)
}
