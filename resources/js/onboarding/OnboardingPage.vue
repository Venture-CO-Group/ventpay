<script setup lang="ts">
// ventPay's hosted onboarding page (Connect V5a, ADR 0012 4., 7.). Only the
// design system's components; the provider's component goes into `slot`,
// loaded by the glue the bootstrap's header names. Every word comes from the
// server (data-labels); the page computes nothing about money.
import { onMounted, ref } from 'vue'
import { VtBanner, VtButton, VtCard, VtSkeleton } from '@venture-co-group/ui'
import { decodeBootstrap, type ClientBootstrap } from './bootstrap'
import { providers } from './providers'
import type { Unused } from './providers/types'

export interface OnboardingLabels {
    loading: string
    failed: string
    gone: string
    retry: string
    back: string
    done: string
    test_mode: string
    no_component: string
}

const props = defineProps<{
    merchant: string
    nonce: string
    sessionUrl: string
    returnUrl: string
    components: string[]
    loader: string
    locale: string
    testMode: boolean
    labels: OnboardingLabels
}>()

type State = 'loading' | 'ready' | 'none' | 'failed' | 'gone'

const state = ref<State>('loading')
const slot = ref<HTMLElement | null>(null)
// A fetched secret no component has asked for yet. A retry after the
// provider's script failed reuses it while it lasts: the page's token was
// spent once, by the form that opened it, and a retry spends no refresh.
const unused: Unused = { value: null }
let held: ClientBootstrap | null = null

class Gone extends Error {}

async function refresh(): Promise<ClientBootstrap> {
    const response = await fetch(props.sessionUrl, {
        method: 'POST',
        // No cookie exists here; none is sent either way.
        credentials: 'omit',
        cache: 'no-store',
        referrerPolicy: 'no-referrer',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: JSON.stringify({ nonce: props.nonce }),
    })

    if (response.status === 410 || response.status === 404) {
        throw new Gone()
    }

    if (!response.ok) {
        throw new Error(`refresh: ${response.status}`)
    }

    const body = (await response.json()) as { client_bootstrap?: unknown }

    if (typeof body.client_bootstrap !== 'string') {
        throw new Error('refresh: no bootstrap')
    }

    return decodeBootstrap(body.client_bootstrap)
}

function back(): void {
    window.location.assign(props.returnUrl)
}

async function start(): Promise<void> {
    state.value = 'loading'

    try {
        if (held === null || unused.value === null || unused.value.e - 30 <= Date.now() / 1000) {
            held = await refresh()
            unused.value = { s: held.s, e: held.e }
        }

        const bootstrap = held
        const mount = providers[bootstrap.c]

        if (mount === undefined || slot.value === null || props.loader === '') {
            state.value = 'none'
            return
        }

        await mount({
            container: slot.value,
            components: props.components,
            bootstrap,
            unused,
            refresh,
            loaderUrl: props.loader,
            locale: props.locale,
            onExit: back,
        })
        state.value = 'ready'
    } catch (error) {
        state.value = error instanceof Gone ? 'gone' : 'failed'
    }
}

onMounted(start)
</script>

<template>
    <main class="onboarding">
        <VtBanner v-if="testMode" tone="warning" :description="labels.test_mode" />
        <VtCard :title="merchant">
            <VtSkeleton v-if="state === 'loading'" shape="rect" :aria-label="labels.loading" />
            <VtBanner v-if="state === 'failed'" tone="danger" :description="labels.failed" />
            <VtBanner v-if="state === 'gone'" tone="warning" :description="labels.gone" />
            <VtBanner v-if="state === 'none'" tone="info" :description="labels.no_component" />
            <div ref="slot" class="onboarding__component" />
            <div class="onboarding__actions">
                <VtButton v-if="state === 'failed'" variant="secondary" @click="start">{{ labels.retry }}</VtButton>
                <VtButton :href="returnUrl" variant="ghost" rel="noreferrer">{{ state === 'ready' ? labels.done : labels.back }}</VtButton>
            </div>
        </VtCard>
    </main>
</template>

<style>
body {
  margin: 0;
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
  font: var(--vt-type-body-m);
}

.onboarding {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  margin: 0 auto;
  padding: var(--vt-space-5) var(--vt-space-4);
}

.onboarding__component {
  margin-top: var(--vt-space-4);
}

.onboarding__actions {
  display: flex;
  gap: var(--vt-space-3);
  justify-content: flex-end;
  margin-top: var(--vt-space-4);
}
</style>
