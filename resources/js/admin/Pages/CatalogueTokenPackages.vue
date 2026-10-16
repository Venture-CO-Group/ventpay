<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtButton, VtGlassPanel } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Row = {
  id: string
  productKey: string
  key: string
  name: string
  tokenCount: number
  expiresAfterDays: number | null
  // The kind, never a rate: the Tax module decides the rate at the sale.
  taxRateKind: string
  // Formatted by the backend — the frontend does not compute money.
  price: string
  published: boolean
  active: boolean
}

defineProps<{
  tenant: string | null
  packages: Row[]
  nextCursor?: string | null
}>()

const { t } = useI18n()

// One Idempotency-Key per intention, kept across a retry of the same click.
const keys: Record<string, string> = {}
const publish = (id: string): void => {
  keys[id] ??= crypto.randomUUID()
  router.post(`/admin/catalog/token-packages/${id}/publish`, {}, {
    headers: { 'Idempotency-Key': keys[id] },
    preserveScroll: true,
    onSuccess: () => {
      delete keys[id]
    },
  })
}
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.catalog')" />

    <h1 class="cat__title">{{ t('nav.catalog') }}</h1>
    <nav class="cat__tabs" :aria-label="t('nav.catalog')">
      <Link href="/admin/catalog" class="cat__tab">{{ t('catalog.plans') }}</Link>
      <Link href="/admin/catalog/coupons" class="cat__tab">{{ t('catalog.coupons') }}</Link>
      <Link href="/admin/catalog/token-packages" class="cat__tab" aria-current="page">{{ t('catalog.tokenPackages') }}</Link>
    </nav>
    <Link href="/admin/catalog/token-packages/new" class="cat__more cat__new">{{ t('catalogWizard.newTokenPackage') }}</Link>


    <p v-if="!tenant" class="cat__meta">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <p v-if="!packages.length" class="cat__meta">{{ t('catalog.noTokenPackages') }}</p>

      <ul v-else class="cat__list">
        <li v-for="row in packages" :key="row.id">
          <VtGlassPanel class="cat__row">
            <div class="cat__cell">
              <span class="cat__name">{{ row.name }}</span>
              <span class="cat__meta"><span class="cat__code">{{ row.productKey }} / {{ row.key }}</span></span>
            </div>
            <div class="cat__cell">
              <span class="cat__code">{{ row.price }}</span>
              <span class="cat__meta">{{ t('catalog.tokens', { count: row.tokenCount }) }}</span>
              <span class="cat__meta">{{ row.expiresAfterDays === null ? t('catalog.neverExpires') : t('catalog.expiresAfter', { count: row.expiresAfterDays }) }}</span>
            </div>
            <div class="cat__cell">
              <span class="cat__meta">{{ t(`catalog.rateKind.${row.taxRateKind}`) }}</span>
              <template v-if="!row.published">
                <span class="cat__warn">{{ t('catalog.unpublishedPackage') }}</span>
                <VtButton type="button" size="sm" variant="ghost" @click="publish(row.id)">{{ t('catalogWizard.putOnSale') }}</VtButton>
              </template>
              <span v-else-if="!row.active" class="cat__warn">{{ t('catalog.inactive') }}</span>
              <span v-else class="cat__meta">{{ t('catalog.onSale') }}</span>
            </div>
          </VtGlassPanel>
        </li>
      </ul>

      <Link v-if="nextCursor" :href="`/admin/catalog/token-packages?cursor=${encodeURIComponent(nextCursor)}`" class="cat__more">{{ t('catalog.more') }}</Link>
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

.cat__name,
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
