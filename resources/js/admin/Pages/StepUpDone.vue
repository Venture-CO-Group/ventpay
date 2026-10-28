<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtAppIcon, VtButton, VtCard, VtGlowLine } from '@venture-co-group/ui'
import { onMounted } from 'vue'
import { useI18n } from 'vue-i18n'

/**
 * The end of a step-up round trip (ADR 0005), in the window the money dialog
 * opened. It tells the opener how it went — same origin only — and the opener
 * sends its request again. Nothing here moves money.
 */
const props = defineProps<{
  outcome: 'satisfied' | 'failed' | 'declined' | 'no_second_factor' | 'expired' | 'unavailable'
}>()

const { t } = useI18n()

function close(): void {
  window.close()
}

onMounted(() => {
  if (window.opener && !window.opener.closed) {
    window.opener.postMessage({ type: 'ventpay.step_up', outcome: props.outcome }, window.location.origin)
    if (props.outcome === 'satisfied') window.close()
  }
})
</script>

<template>
  <div class="step-up" data-app="pay">
    <Head :title="t('stepUpDone.title')" />
    <VtCard class="step-up__card">
      <VtGlowLine app="pay" aria-hidden="true" />
      <div class="step-up__brand">
        <VtAppIcon app="pay" :size="40" />
        <h1 class="step-up__heading">{{ t('stepUpDone.title') }}</h1>
      </div>
      <p class="step-up__body" role="status">{{ t(`stepUpDone.${outcome}`) }}</p>
      <VtButton type="button" class="step-up__action" @click="close">{{ t('stepUpDone.close') }}</VtButton>
    </VtCard>
  </div>
</template>

<style scoped>
.step-up {
  display: grid;
  place-items: center;
  min-block-size: 100vh;
  padding: var(--vt-space-6);
  background: radial-gradient(60% 60% at 50% 50%, var(--vt-surface-2), var(--vt-bg-base) 80%);
  color: var(--vt-text-primary);
}

.step-up__card {
  inline-size: 100%;
  max-inline-size: calc(var(--vt-space-12) * 9);
}

.step-up__card :deep(.vt-card__body) {
  gap: var(--vt-space-4);
  padding: var(--vt-space-8);
}

.step-up__brand {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
}

.step-up__heading {
  margin: 0;
  font: var(--vt-type-heading-h2);
  letter-spacing: var(--vt-type-heading-h2-tracking);
}

.step-up__action {
  align-self: flex-start;
}

.step-up__body {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}
</style>
