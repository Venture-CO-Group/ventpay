<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Gateway = {
  id: string
  provider: string
  displayName: string
  livemode: boolean
  // Where the credential comes from: 'env' until the KMS is live.
  credentialSource: 'env'
  webhookConfigured: boolean
  verifiedAt: string | null
}
type Invoicer = { id: string; provider: string; displayName: string; active: boolean }
type Switch = { env: string; on: boolean }

defineProps<{
  tenant: string | null
  gateways: Gateway[]
  invoicers: Invoicer[]
  // Display only: a switch is flipped by a person in the environment, never here.
  switches: Switch[]
  hasActiveInvoicer: boolean
  drivers: { payments: string; invoicing: string }
}>()

const { t } = useI18n()
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.connectors')" />

    <h1 class="con__title">{{ t('nav.connectors') }}</h1>

    <VtGlassPanel as="section" class="con__panel" :aria-label="t('connectors.switches')">
      <h2 class="con__heading">{{ t('connectors.switches') }}</h2>
      <p class="con__meta">{{ t('connectors.switchesNote') }}</p>
      <ul class="con__list">
        <li v-for="s in switches" :key="s.env" class="con__item">
          <span class="con__code">{{ s.env }}</span>
          <!-- The word carries the state; the colour only repeats it. -->
          <span class="con__state" :data-on="s.on">{{ s.on ? t('connectors.on') : t('connectors.off') }}</span>
        </li>
      </ul>
      <p class="con__meta">{{ t('connectors.drivers', { payments: drivers.payments, invoicing: drivers.invoicing }) }}</p>
    </VtGlassPanel>

    <p v-if="!tenant" class="con__meta">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <VtGlassPanel as="section" class="con__panel" :aria-label="t('connectors.gateways')">
        <h2 class="con__heading">{{ t('connectors.gateways') }}</h2>
        <p class="con__meta">{{ t('connectors.credentialsNote') }}</p>
        <p v-if="!gateways.length" class="con__meta">{{ t('connectors.noGateways') }}</p>
        <ul v-else class="con__list">
          <li v-for="g in gateways" :key="g.id" class="con__item">
            <div class="con__cell">
              <span class="con__name">{{ g.displayName }}</span>
              <span class="con__meta con__code">{{ g.provider }}</span>
            </div>
            <div class="con__cell">
              <span class="con__state" :data-on="g.livemode">{{ g.livemode ? t('connectors.livemode') : t('connectors.testmode') }}</span>
              <span class="con__meta">{{ t(`connectors.source.${g.credentialSource}`) }}</span>
            </div>
            <div class="con__cell">
              <span :class="g.webhookConfigured ? 'con__meta' : 'con__warn'">
                {{ g.webhookConfigured ? t('connectors.webhookSet') : t('connectors.webhookMissing') }}
              </span>
              <span class="con__meta">
                {{ g.verifiedAt ? t('connectors.verifiedAt', { date: g.verifiedAt }) : t('connectors.unverified') }}
              </span>
            </div>
          </li>
        </ul>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="con__panel" :aria-label="t('connectors.invoicers')">
        <h2 class="con__heading">{{ t('connectors.invoicers') }}</h2>
        <p class="con__meta">{{ t('connectors.invoicersNote') }}</p>
        <p v-if="!hasActiveInvoicer" class="con__warn">{{ t('connectors.noInvoicer') }}</p>
        <ul v-if="invoicers.length" class="con__list">
          <li v-for="i in invoicers" :key="i.id" class="con__item">
            <div class="con__cell">
              <span class="con__name">{{ i.displayName }}</span>
              <span class="con__meta con__code">{{ i.provider }}</span>
            </div>
            <!-- The normal state, so no warning colour: the word says it. -->
            <span class="con__state">{{ i.active ? t('connectors.active') : t('connectors.inactive') }}</span>
          </li>
        </ul>
      </VtGlassPanel>
    </template>
  </AdminLayout>
</template>

<style scoped>
.con__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h2);
  font-weight: var(--vt-weight-semibold);
}

.con__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.con__heading {
  margin: 0;
  font-size: var(--vt-fs-body);
  font-weight: var(--vt-weight-semibold);
}

.con__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.con__item {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: center;
}

.con__cell {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.con__name {
  font-weight: var(--vt-weight-semibold);
}

.con__code {
  font-family: var(--vt-font-mono);
}

.con__state {
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
  font-weight: var(--vt-weight-semibold);
}

.con__state[data-on='true'] {
  color: var(--vt-color-warning);
}

.con__warn {
  color: var(--vt-color-warning);
  font-size: var(--vt-fs-body-sm);
}

.con__meta {
  margin: 0;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

@media (max-width: 48rem) {
  .con__item {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
