<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'

/**
 * The refusal, as a screen.
 *
 * Rendering it rather than throwing is what keeps an unauthenticated request
 * from reporting as a server error — every crawler writing an ERROR line, an
 * outage indistinguishable from a fault in the monitoring, and a stack trace
 * in debug mode.
 */
defineProps<{ reason: 'noSso' | 'signedOut' | 'forbidden' }>()

const { t } = useI18n()
</script>

<template>
  <div class="unavailable">
    <Head :title="t('error.title')" />

    <VtGlassPanel class="unavailable__panel">
      <h1 class="unavailable__heading">{{ t('error.title') }}</h1>
      <p class="unavailable__body">{{ t(`error.${reason}`) }}</p>
    </VtGlassPanel>
  </div>
</template>

<style scoped>
.unavailable {
  display: grid;
  place-items: center;
  min-block-size: 100vh;
  padding: var(--vt-space-6);
  background: var(--vt-bg);
  color: var(--vt-text);
  font-family: var(--vt-font-body);
}

.unavailable__panel {
  max-inline-size: var(--vt-space-32);
  padding: var(--vt-space-6);
}

.unavailable__heading {
  margin: 0 0 var(--vt-space-3);
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h4);
  font-weight: var(--vt-weight-semibold);
}

.unavailable__body {
  margin: 0;
  color: var(--vt-text-subtle);
}
</style>
