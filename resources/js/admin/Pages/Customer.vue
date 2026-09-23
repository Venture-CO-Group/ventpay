<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Address = {
  country: string
  postalCode: string | null
  city: string | null
  line1: string | null
  line2: string | null
}

type TaxIdentity = {
  kind: string
  value: string
  country: string
  validatedAt: string | null
}

// Brand and last four, and whether it is still attached. Nothing else about
// a card exists on this side of the server.
type Card = {
  brand: string | null
  lastFour: string | null
  detachedAt: string | null
}

defineProps<{
  customer: {
    id: string
    name: string
    email: string | null
    externalRef: string | null
    createdAt: string
    currency: string | null
    invoiceEmail: string | null
    address: Address | null
    taxIdentity: TaxIdentity | null
  }
  paymentMethods: Card[]
}>()

const { t } = useI18n()
</script>

<template>
  <AdminLayout>
    <Head :title="customer.name" />

    <Link href="/admin/customers" class="prof__back">{{ t('customer.back') }}</Link>

    <h1 class="prof__title">{{ customer.name }}</h1>

    <div class="prof__grid">
      <VtGlassPanel as="section" class="prof__panel" :aria-label="t('customer.profile')">
        <h2 class="prof__heading">{{ t('customer.profile') }}</h2>
        <dl class="prof__facts">
          <div class="prof__fact">
            <dt class="prof__label">{{ t('customer.email') }}</dt>
            <dd class="prof__value">{{ customer.email ?? t('customer.none') }}</dd>
          </div>
          <div class="prof__fact">
            <dt class="prof__label">{{ t('customer.externalRef') }}</dt>
            <dd class="prof__value prof__value--code">{{ customer.externalRef ?? t('customer.none') }}</dd>
          </div>
          <div class="prof__fact">
            <dt class="prof__label">{{ t('customer.since') }}</dt>
            <dd class="prof__value">{{ customer.createdAt }}</dd>
          </div>
        </dl>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="prof__panel" :aria-label="t('customer.billing')">
        <h2 class="prof__heading">{{ t('customer.billing') }}</h2>
        <dl class="prof__facts">
          <div class="prof__fact">
            <dt class="prof__label">{{ t('customer.currency') }}</dt>
            <dd class="prof__value">{{ customer.currency ?? t('customer.none') }}</dd>
          </div>
          <div class="prof__fact">
            <dt class="prof__label">{{ t('customer.invoiceEmail') }}</dt>
            <dd class="prof__value">{{ customer.invoiceEmail ?? t('customer.none') }}</dd>
          </div>
          <div class="prof__fact">
            <dt class="prof__label">{{ t('customer.address') }}</dt>
            <dd v-if="customer.address" class="prof__value">
              {{ [customer.address.line1, customer.address.line2].filter(Boolean).join(' ') }}<br />
              {{ [customer.address.postalCode, customer.address.city].filter(Boolean).join(' ') }}<br />
              {{ customer.address.country }}
            </dd>
            <!-- Said in words. "No address yet" is why an invoice cannot be
                 issued, and an empty cell reads as nothing to worry about. -->
            <dd v-else class="prof__value prof__value--missing">{{ t('customer.noAddress') }}</dd>
          </div>
          <div class="prof__fact">
            <dt class="prof__label">{{ t('customer.taxIdentity') }}</dt>
            <dd v-if="customer.taxIdentity" class="prof__value">
              <span class="prof__value--code">{{ customer.taxIdentity.value }}</span>
              · {{ customer.taxIdentity.country }}
              <!-- NEVER CHECKED is not the same as invalid, and not the same
                   as fine either (specifikáció 11.3). -->
              <span class="prof__note">
                {{
                  customer.taxIdentity.validatedAt
                    ? t('customer.validated', { date: customer.taxIdentity.validatedAt })
                    : t('customer.neverValidated')
                }}
              </span>
            </dd>
            <dd v-else class="prof__value prof__value--missing">{{ t('customer.noTaxIdentity') }}</dd>
          </div>
        </dl>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="prof__panel" :aria-label="t('customer.cards')">
        <h2 class="prof__heading">{{ t('customer.cards') }}</h2>
        <p v-if="!paymentMethods.length" class="prof__value--missing">{{ t('customer.noCards') }}</p>
        <ul v-else class="prof__cards">
          <li v-for="(card, index) in paymentMethods" :key="index" class="prof__card">
            <span>{{ card.brand ?? t('customer.unknownBrand') }}</span>
            <span class="prof__value--code">•••• {{ card.lastFour ?? '????' }}</span>
            <span class="prof__note">
              {{ card.detachedAt ? t('customer.detached', { date: card.detachedAt }) : t('customer.attached') }}
            </span>
          </li>
        </ul>
      </VtGlassPanel>
    </div>
  </AdminLayout>
</template>

<style scoped>
.prof__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

.prof__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h2);
  font-weight: var(--vt-weight-semibold);
}

.prof__grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--vt-space-4);
}

.prof__panel {
  padding: var(--vt-space-4);
}

.prof__heading {
  margin: 0 0 var(--vt-space-4);
  font-size: var(--vt-fs-body);
  font-weight: var(--vt-weight-semibold);
}

.prof__facts {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
}

.prof__label {
  margin: 0;
  color: var(--vt-text-muted);
  font-size: var(--vt-fs-caption);
  letter-spacing: var(--vt-tracking-wide);
  text-transform: uppercase;
}

.prof__value {
  margin: var(--vt-space-1) 0 0;
  overflow-wrap: anywhere;
}

.prof__value--code {
  font-family: var(--vt-font-mono);
}

.prof__value--missing {
  color: var(--vt-color-warning);
}

.prof__note {
  display: block;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

.prof__cards {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.prof__card {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
}

/* A breakpoint, not a size token: the width at which three panels stop fitting. */
@media (max-width: 64rem) {
  .prof__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
