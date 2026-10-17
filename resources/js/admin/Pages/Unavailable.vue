<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtAppIcon, VtButton, VtCard, VtGlowLine } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'

/**
 * The refusal, as a screen.
 *
 * Rendering it rather than throwing is what keeps an unauthenticated request
 * from reporting as a server error — every crawler writing an ERROR line, an
 * outage indistinguishable from a fault in the monitoring, and a stack trace
 * in debug mode.
 */
const props = defineProps<{
  reason: 'noSso' | 'signedOut' | 'forbidden' | 'signInFailed' | 'loggedOut'
  // Present when signing in can help: a full-page navigation to ventSSO, not an Inertia visit.
  signInUrl?: string
}>()

function signIn(): void {
  if (props.signInUrl) window.location.assign(props.signInUrl)
}

const { t } = useI18n()
</script>

<template>
  <div class="unavailable" data-app="pay">
    <Head :title="t('error.title')" />

    <!-- Unified UI v2: the solid card under the app/pay glow line (as ventSSO's sign-in card). -->
    <VtCard class="unavailable__card">
      <VtGlowLine app="pay" aria-hidden="true" />
      <div class="unavailable__brand">
        <VtAppIcon app="pay" :size="40" />
        <h1 class="unavailable__heading">{{ t('error.title') }}</h1>
      </div>
      <p class="unavailable__body">{{ t(`error.${reason}`) }}</p>
      <VtButton v-if="signInUrl" type="button" class="unavailable__action" @click="signIn">
        {{ t('error.signIn') }}
      </VtButton>
    </VtCard>
  </div>
</template>

<style scoped>
.unavailable {
  display: grid;
  place-items: center;
  min-block-size: 100vh;
  padding: var(--vt-space-6);
  background: radial-gradient(60% 60% at 50% 50%, var(--vt-surface-2), var(--vt-bg-base) 80%);
  color: var(--vt-text-primary);
}

.unavailable__card {
  inline-size: 100%;
  max-inline-size: calc(var(--vt-space-12) * 9);
}

.unavailable__card :deep(.vt-card__body) {
  gap: var(--vt-space-4);
  padding: var(--vt-space-8);
}

.unavailable__brand {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}

.unavailable__heading {
  margin: 0;
  font: var(--vt-type-heading-h2);
  letter-spacing: var(--vt-type-heading-h2-tracking);
}

.unavailable__action {
  align-self: flex-start;
}

.unavailable__body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
</style>
