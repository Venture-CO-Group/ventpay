<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtButton, VtGlassPanel } from '@venture-co-group/ui'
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
  <div class="unavailable">
    <Head :title="t('error.title')" />

    <VtGlassPanel class="unavailable__panel">
      <h1 class="unavailable__heading">{{ t('error.title') }}</h1>
      <p class="unavailable__body">{{ t(`error.${reason}`) }}</p>
      <VtButton v-if="signInUrl" type="button" class="unavailable__action" @click="signIn">
        {{ t('error.signIn') }}
      </VtButton>
    </VtGlassPanel>
  </div>
</template>

<style scoped>
.unavailable {
  display: grid;
  place-items: center;
  min-block-size: 100vh;
  padding: var(--vt-space-6);
  background: var(--vt-bg-base);
  color: var(--vt-text-primary);
  font-family: var(--vt-font-body);
}

.unavailable__panel {
  /* One spacing step alone was far narrower than the text and button it holds. */
  inline-size: 100%;
  max-inline-size: calc(calc(var(--vt-space-8) * 4) * 4);
  padding: var(--vt-space-6);
}

.unavailable__heading {
  margin: 0 0 var(--vt-space-3);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-m-size);
  font-weight: var(--vt-weight-semibold);
}

.unavailable__action {
  margin-block-start: var(--vt-space-4);
}

.unavailable__body {
  margin: 0;
  color: var(--vt-text-tertiary);
}
</style>
