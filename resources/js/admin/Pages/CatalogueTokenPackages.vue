<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtCard, VtEmptyState, VtPageHeader } from '@venture-co-group/ui'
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

    <VtPageHeader :title="t('nav.catalog')" :description="t('catalog.lede')">
      <template #actions>
        <VtButton :as="Link" href="/admin/catalog/token-packages/new" icon="plus" class="cat__new">{{ t('catalogWizard.newTokenPackage') }}</VtButton>
      </template>
    </VtPageHeader>
    <nav class="cat__tabs" :aria-label="t('nav.catalog')">
      <Link href="/admin/catalog" class="cat__tab">{{ t('catalog.plans') }}</Link>
      <Link href="/admin/catalog/coupons" class="cat__tab">{{ t('catalog.coupons') }}</Link>
      <Link href="/admin/catalog/token-packages" class="cat__tab" aria-current="page">{{ t('catalog.tokenPackages') }}</Link>
    </nav>

    <VtEmptyState v-if="!tenant" :heading-level="2" icon="building" :title="t('dashboard.pickTenant')" />

    <template v-else>
      <VtEmptyState v-if="!packages.length" :heading-level="2" icon="coins" :title="t('catalog.noTokenPackages')" />

      <ul v-else class="cat__grid">
        <li v-for="row in packages" :key="row.id">
          <VtCard class="cat__card">
            <div class="cat__top">
              <div class="cat__who">
                <span class="cat__product cat__code">{{ row.productKey }} / {{ row.key }}</span>
                <span class="cat__name">{{ row.name }}</span>
              </div>
              <VtBadge v-if="!row.published" tone="warning">{{ t('catalog.unpublishedPackage') }}</VtBadge>
              <VtBadge v-else-if="!row.active" tone="neutral">{{ t('catalog.inactive') }}</VtBadge>
              <VtBadge v-else tone="success">{{ t('catalog.onSale') }}</VtBadge>
            </div>
            <!-- Formatted by the backend — the frontend does not compute money. -->
            <span class="cat__value">{{ row.price }}</span>
            <span class="cat__meta">{{ t('catalog.tokens', { count: row.tokenCount }) }} · {{ row.expiresAfterDays === null ? t('catalog.neverExpires') : t('catalog.expiresAfter', { count: row.expiresAfterDays }) }}</span>
            <div class="cat__foot">
              <VtBadge tone="neutral" :dot="false">{{ t(`catalog.rateKind.${row.taxRateKind}`) }}</VtBadge>
              <VtButton v-if="!row.published" type="button" size="sm" variant="secondary" @click="publish(row.id)">{{ t('catalogWizard.putOnSale') }}</VtButton>
            </div>
          </VtCard>
        </li>
      </ul>

      <VtButton v-if="nextCursor" :as="Link" :href="`/admin/catalog/token-packages?cursor=${encodeURIComponent(nextCursor)}`" variant="secondary" class="cat__more">{{ t('catalog.more') }}</VtButton>
    </template>
  </AdminLayout>
</template>

<style scoped>
/* Plans · Coupons · Token packages: one catalogue, three route tabs. */
.cat__tabs {
  display: flex;
  gap: var(--vt-space-5);
  border-block-end: thin solid var(--vt-border-subtle);
}

.cat__tab {
  margin-block-end: calc(-1 * var(--vt-space-1) / 4);
  padding-block: var(--vt-space-2);
  border-block-end: calc(var(--vt-space-1) / 2) solid transparent;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}

.cat__tab:hover {
  color: var(--vt-text-primary);
}

.cat__tab[aria-current='page'] {
  border-block-end-color: var(--vt-accent);
  color: var(--vt-text-primary);
}

/* Figma: the catalogue as a grid of cards. */
.cat__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(calc(var(--vt-space-12) * 5), 1fr));
  gap: var(--vt-space-4);
  margin: 0;
  padding: 0;
  list-style: none;
}

.cat__card {
  block-size: 100%;
}

.cat__card :deep(.vt-card__body) {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  block-size: 100%;
}

.cat__top {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-2);
}

.cat__who {
  display: flex;
  flex-direction: column;
  min-inline-size: 0;
}

.cat__product {
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.cat__name,
.cat__link {
  overflow-wrap: anywhere;
  color: var(--vt-text-primary);
  font: var(--vt-type-heading-h3);
  text-decoration: none;
}

.cat__link:hover {
  color: var(--vt-accent-hover);
}

.cat__value {
  font: var(--vt-type-heading-h2);
  font-variant-numeric: tabular-nums;
}

.cat__code {
  font: var(--vt-type-mono-s);
}

.cat__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.cat__foot {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin-block-start: auto;
}

.cat__more {
  align-self: flex-start;
}
</style>
