<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Row = {
  id: string
  code: string
  // Formatted by the backend: "20%" or "5.00 EUR".
  discount: string
  duration: 'once' | 'repeating' | 'forever'
  periods: number | null
  redeemBy: string | null
  redeemed: number
  maxRedemptions: number | null
  stackable: boolean
  active: boolean
  // Null: every plan.
  planKey: string | null
  productKey: string | null
}

defineProps<{
  tenant: string | null
  coupons: Row[]
  nextCursor?: string | null
}>()

const { t } = useI18n()
</script>

<template>
  <AdminLayout>
    <Head :title="t('catalog.coupons')" />

    <h1 class="cat__title">{{ t('nav.catalog') }}</h1>
    <nav class="cat__tabs" :aria-label="t('nav.catalog')">
      <Link href="/admin/catalog" class="cat__tab">{{ t('catalog.plans') }}</Link>
      <Link href="/admin/catalog/coupons" class="cat__tab" aria-current="page">{{ t('catalog.coupons') }}</Link>
      <Link href="/admin/catalog/token-packages" class="cat__tab">{{ t('catalog.tokenPackages') }}</Link>
    </nav>
    <Link href="/admin/catalog/coupons/new" class="cat__more cat__new">{{ t('catalogWizard.newCoupon') }}</Link>


    <p v-if="!tenant" class="cat__meta">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <p v-if="!coupons.length" class="cat__meta">{{ t('catalog.noCoupons') }}</p>

      <ul v-else class="cat__list">
        <li v-for="row in coupons" :key="row.id">
          <VtGlassPanel class="cat__row">
            <div class="cat__cell">
              <span class="cat__link cat__code">{{ row.code }}</span>
              <span class="cat__meta"><template v-if="row.planKey">{{ row.productKey }} / {{ row.planKey }}</template><template v-else>{{ t('catalog.everyPlan') }}</template></span>
            </div>
            <div class="cat__cell">
              <span class="cat__code">{{ row.discount }}</span>
              <span class="cat__meta">
                {{ t(`couponDuration.${row.duration}`) }}<template v-if="row.periods !== null"> · {{ t('catalog.periods', row.periods) }}</template>
              </span>
            </div>
            <div class="cat__cell">
              <span class="cat__meta">
                {{ row.maxRedemptions === null ? t('catalog.redeemed', row.redeemed) : t('catalog.redeemedOf', { n: row.redeemed, max: row.maxRedemptions }) }}
              </span>
              <span v-if="row.redeemBy" class="cat__meta">{{ t('catalog.redeemBy', { date: row.redeemBy }) }}</span>
              <span v-if="row.stackable" class="cat__meta">{{ t('catalog.stackable') }}</span>
              <span v-if="!row.active" class="cat__warn">{{ t('catalog.inactive') }}</span>
            </div>
          </VtGlassPanel>
        </li>
      </ul>

      <Link v-if="nextCursor" :href="`/admin/catalog/coupons?cursor=${encodeURIComponent(nextCursor)}`" class="cat__more">{{ t('catalog.more') }}</Link>
    </template>
  </AdminLayout>
</template>

<style scoped>
.cat__title {
  margin: 0 0 var(--vt-space-3);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.cat__tabs {
  display: flex;
  gap: var(--vt-space-4);
  margin-block-end: var(--vt-space-5);
}

.cat__tab {
  color: var(--vt-text-tertiary);
}

.cat__tab[aria-current='page'] {
  color: var(--vt-text-primary);
  font-weight: var(--vt-weight-semibold);
}

.cat__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.cat__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: center;
  padding: var(--vt-space-4);
}

.cat__cell {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.cat__link {
  color: var(--vt-text-primary);
  font-weight: var(--vt-weight-semibold);
  text-decoration: none;
}

.cat__code {
  font-family: var(--vt-font-mono);
  font-variant-numeric: tabular-nums;
}

.cat__warn {
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.cat__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.cat__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
  color: var(--vt-accent);
}

@media (max-width: 48rem) {
  .cat__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
.cat__new {
  margin-block: 0 var(--vt-space-4);
}
</style>
