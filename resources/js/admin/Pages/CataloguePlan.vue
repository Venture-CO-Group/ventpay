<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtCard, VtPageHeader, VtTable, type VtColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

// flatAmount: null when the tier has none.
type Tier = { upTo: number | null; unitAmount: string; flatAmount: string | null }
type Price = {
  currency: string
  interval: 'day' | 'week' | 'month' | 'year'
  intervalCount: number
  model: string
  // Formatted by the backend; null for tiered prices, whose amounts are on the tiers.
  amount: string | null
  packageSize: number | null
  meterKey: string | null
  tiers: Tier[]
}
type Feature = { key: string; limit: number | null }
type Version = {
  id: string
  version: number
  published: boolean
  current: boolean
  // An old draft behind the selling version: publishing it would change nothing.
  superseded: boolean
  publishedAt: string | null
  effectiveFrom: string | null
  prices: Price[]
  features: Feature[]
}

defineProps<{
  plan: {
    id: string
    productKey: string
    productName: string
    planKey: string
    name: string
    active: boolean
    currentVersion: number | null
    draftVersion: number | null
  }
  // Newest first.
  versions: Version[]
}>()

const { t } = useI18n()

const draftKey = crypto.randomUUID()
const newVersion = (planId: string): void => {
  router.post(`/admin/catalog/plans/${planId}/versions`, {}, { headers: { 'Idempotency-Key': draftKey } })
}

const priceColumns = computed<VtColumn<Price>[]>(() => [
  { key: 'currency', label: t('cataloguePlan.currency'), mono: true },
  { key: 'interval', label: t('cataloguePlan.interval') },
  { key: 'model', label: t('cataloguePlan.model') },
  { key: 'amount', label: t('cataloguePlan.amount'), align: 'right', mono: true },
])

const featureColumns = computed<VtColumn<Feature>[]>(() => [
  { key: 'key', label: t('cataloguePlan.feature'), mono: true },
  { key: 'limit', label: t('cataloguePlan.limit'), align: 'right', mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="plan.name" />

    <VtPageHeader :title="plan.name">
      <template #overline><Link href="/admin/catalog" class="cp__back">{{ t('cataloguePlan.back') }}</Link></template>
      <template #description>
        <span class="cp__meta">
          <span class="cp__code">{{ plan.productKey }} / {{ plan.planKey }}</span> · {{ plan.productName }}
          <VtBadge v-if="!plan.active" tone="neutral">{{ t('catalog.inactive') }}</VtBadge>
        </span>
      </template>
      <template #actions>
        <VtButton v-if="plan.draftVersion === null" type="button" variant="secondary" icon="plus" @click="newVersion(plan.id)">{{ t('catalogWizard.newVersion') }}</VtButton>
      </template>
    </VtPageHeader>

    <VtCard v-for="v in versions" :key="v.id" class="cp__panel" :aria-label="t('cataloguePlan.version', { n: v.version })">
      <h2 class="cp__heading">
        {{ t('cataloguePlan.version', { n: v.version }) }}
        <span v-if="v.current" class="cp__status">{{ t('cataloguePlan.current') }}</span>
        <span v-else-if="v.superseded" class="cp__warn">{{ t('cataloguePlan.superseded') }}</span>
        <span v-else-if="!v.published" class="cp__warn">{{ t('cataloguePlan.draft') }}</span>
      </h2>
      <Link v-if="!v.published && !v.superseded" :href="`/admin/catalog/plans/${plan.id}/versions/${v.id}/setup`" class="cp__status">{{ t('catalogWizard.continueSetup') }}</Link>
      <p class="cp__meta">
        <template v-if="v.publishedAt">{{ t('cataloguePlan.publishedAt', { date: v.publishedAt }) }}</template>
        <template v-else>{{ t('cataloguePlan.notFrozen') }}</template>
        <template v-if="v.effectiveFrom"> · {{ t('cataloguePlan.effectiveFrom', { date: v.effectiveFrom }) }}</template>
      </p>

      <p v-if="!v.prices.length" class="cp__meta">{{ t('cataloguePlan.noPrices') }}</p>
      <div v-else class="cp__scroll">
        <VtTable :columns="priceColumns" :rows="v.prices" :caption="t('cataloguePlan.prices')">
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'interval'">
              {{ t(`interval.${row.interval}`, row.intervalCount) }}
            </template>
            <template v-else-if="column.key === 'model'">
              {{ t(`pricingModel.${row.model}`) }}
              <span v-if="row.packageSize !== null" class="cp__meta">{{ t('cataloguePlan.packageOf', { n: row.packageSize }) }}</span>
              <span v-if="row.meterKey" class="cp__meta cp__code">{{ row.meterKey }}</span>
            </template>
            <template v-else-if="column.key === 'amount'">
              <template v-if="row.tiers.length">
                <span v-for="(tier, i) in row.tiers" :key="i" class="cp__tier">
                  {{ tier.upTo === null ? t('cataloguePlan.above') : t('cataloguePlan.upTo', { n: tier.upTo }) }}:
                  {{ tier.unitAmount }}<template v-if="tier.flatAmount !== null"> + {{ tier.flatAmount }}</template>
                </span>
              </template>
              <template v-else>{{ value }}</template>
            </template>
            <template v-else>{{ value }}</template>
          </template>
        </VtTable>
      </div>

      <div v-if="v.features.length" class="cp__scroll">
        <VtTable :columns="featureColumns" :rows="v.features" :caption="t('cataloguePlan.features')">
          <template #cell="{ column, value }">
            <template v-if="column.key === 'limit'">{{ value ?? t('cataloguePlan.unlimited') }}</template>
            <template v-else>{{ value }}</template>
          </template>
        </VtTable>
      </div>
    </VtCard>
  </AdminLayout>
</template>

<style scoped>
.cp__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}


.cp__panel {
  margin-block: var(--vt-space-4);
}

.cp__panel :deep(.vt-card__body) {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.cp__heading {
  display: flex;
  gap: var(--vt-space-3);
  align-items: baseline;
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.cp__status {
  color: var(--vt-accent);
  font-size: var(--vt-type-body-m-size);
}

.cp__warn {
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.cp__code {
  font-family: var(--vt-font-mono);
}

.cp__tier {
  display: block;
}

.cp__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.cp__scroll {
  overflow-x: auto;
}
</style>
