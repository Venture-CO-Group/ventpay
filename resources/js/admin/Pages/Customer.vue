<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import { VtCardBrand, VtDayGroupedList, VtGlassPanel, type VtCardBrandName } from '@venture-co-group/ui'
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

// Brand, last four, the expiry the provider reported (`MM/YY`, null when it
// never did) and whether it is still attached. Nothing else about a card
// exists on this side of the server.
type Card = {
  brand: string | null
  lastFour: string | null
  expiry: string | null
  detachedAt: string | null
}

type InvoiceLine = { kind: string; quantity: number; amount: string }

// What the billing run itself would raise next — computed server-side by the
// run's own calculator. Every figure is already formatted.
type NextInvoice = {
  periodStart: string
  periodEnd: string
  raisedAt: string
  inAdvance: boolean
  subtotal: string
  tax: string
  total: string
  taxReviewReason: string | null
  lines: InvoiceLine[]
}

type Subscription = {
  id: string
  state: string
  plan: string
  currency: string
  periodStart: string
  periodEnd: string
  cancelAtPeriodEnd: boolean
  // Absent below the finance role; null when nothing is due.
  nextInvoice?: NextInvoice | null
}

type PaymentRow = { id: string; date: string | null; state: string; amount: string }

const BRANDS: readonly VtCardBrandName[] = ['visa', 'mastercard', 'amex', 'discover', 'jcb', 'unionpay']

function brandOf(brand: string | null): VtCardBrandName {
  return brand !== null && (BRANDS as readonly string[]).includes(brand) ? (brand as VtCardBrandName) : 'unknown'
}

const props = defineProps<{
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
  seesMoney: boolean
  subscriptions: Subscription[]
  // Null below the finance role; the page says so instead of showing "none".
  payments: PaymentRow[] | null
}>()

const { t, locale } = useI18n()

// `VtDayGroupedList` wants a `date` on every item; a payment with no known
// creation time cannot be placed on a day and is left out of the grouping.
const datedPayments = computed(() => (props.payments ?? []).filter((p): p is PaymentRow & { date: string } => p.date !== null))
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
            <VtCardBrand
              :brand="brandOf(card.brand)"
              :last4="card.lastFour ?? '0000'"
              :expiry="card.expiry ?? undefined"
              :unknown-label="t('customer.unknownBrand')"
              :expiry-label="t('customer.expiryLabel')"
            />
            <span class="prof__note">
              {{ card.detachedAt ? t('customer.detached', { date: card.detachedAt }) : t('customer.attached') }}
            </span>
          </li>
        </ul>
      </VtGlassPanel>
    </div>

    <VtGlassPanel as="section" class="prof__panel prof__wide" :aria-label="t('customer.subscriptions')">
      <h2 class="prof__heading">{{ t('customer.subscriptions') }}</h2>
      <p v-if="!subscriptions.length" class="prof__note">{{ t('customer.noSubscriptions') }}</p>
      <ul v-else class="prof__subs">
        <li v-for="sub in subscriptions" :key="sub.id" class="prof__sub">
          <div class="prof__sub-head">
            <span class="prof__sub-plan">{{ sub.plan }}</span>
            <span class="prof__state" :data-state="sub.state">{{ t(`state.${sub.state}`) }}</span>
            <span class="prof__note">{{ t('customer.periodRange', { from: sub.periodStart, to: sub.periodEnd }) }}</span>
            <span v-if="sub.cancelAtPeriodEnd" class="prof__note prof__value--missing">{{ t('customer.cancelsAtPeriodEnd') }}</span>
          </div>

          <template v-if="seesMoney">
            <section v-if="sub.nextInvoice" class="prof__next" :aria-label="t('customer.nextInvoice')">
              <h3 class="prof__subheading">{{ t('customer.nextInvoice') }}</h3>
              <p class="prof__note">
                {{ t('customer.nextInvoiceAt', { date: sub.nextInvoice.raisedAt, from: sub.nextInvoice.periodStart, to: sub.nextInvoice.periodEnd }) }}
                · {{ sub.nextInvoice.inAdvance ? t('customer.nextInvoiceInAdvance') : t('customer.nextInvoiceInArrears') }}
              </p>
              <ul class="prof__lines">
                <li v-for="(line, index) in sub.nextInvoice.lines" :key="index" class="prof__line">
                  <span>{{ t(`lineKind.${line.kind}`) }} <span class="prof__note">× {{ line.quantity }}</span></span>
                  <span class="prof__number">{{ line.amount }}</span>
                </li>
              </ul>
              <dl class="prof__totals">
                <div class="prof__line">
                  <dt>{{ t('customer.nextInvoiceNet') }}</dt>
                  <dd class="prof__number">{{ sub.nextInvoice.subtotal }}</dd>
                </div>
                <div class="prof__line">
                  <dt>{{ t('customer.nextInvoiceTax') }}</dt>
                  <dd class="prof__number">{{ sub.nextInvoice.tax }}</dd>
                </div>
                <div class="prof__line prof__line--total">
                  <dt>{{ t('customer.nextInvoiceTotal') }}</dt>
                  <dd class="prof__number">{{ sub.nextInvoice.total }}</dd>
                </div>
              </dl>
              <!-- Said in words: a zero tax that is really "not decided yet"
                   must not read as "tax-free". -->
              <p v-if="sub.nextInvoice.taxReviewReason" class="prof__note prof__value--missing">{{ t('customer.nextInvoiceTaxPending') }}</p>
              <p class="prof__note">{{ t('customer.nextInvoiceFromRun') }}</p>
            </section>
            <p v-else class="prof__note">{{ t('customer.nextInvoiceNone') }}</p>
          </template>
        </li>
      </ul>
      <p v-if="!seesMoney" class="prof__note">{{ t('customer.moneyHidden') }}</p>
    </VtGlassPanel>

    <VtGlassPanel as="section" class="prof__panel prof__wide" :aria-label="t('customer.payments')">
      <h2 class="prof__heading">{{ t('customer.payments') }}</h2>
      <p v-if="payments === null" class="prof__note">{{ t('customer.moneyHidden') }}</p>
      <p v-else-if="!datedPayments.length" class="prof__note">{{ t('customer.noPayments') }}</p>
      <VtDayGroupedList v-else :items="datedPayments" :locale="locale" :heading-level="3">
        <template #item="{ item }">
          <Link :href="`/admin/payments/${item.id}`" class="prof__payment">
            <span>{{ t(`paymentState.${item.state}`) }}</span>
            <span class="prof__number">{{ item.amount }}</span>
          </Link>
        </template>
      </VtDayGroupedList>
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.prof__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.prof__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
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
  font-size: var(--vt-type-body-m-size);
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
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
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
  color: var(--vt-status-warning);
}

.prof__note {
  display: block;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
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
  align-items: center;
}

.prof__wide {
  margin-block-start: var(--vt-space-4);
}

.prof__subs {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  margin: 0;
  padding: 0;
  list-style: none;
}

.prof__sub-head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
}

.prof__sub-plan {
  font-weight: var(--vt-weight-semibold);
}

.prof__state {
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.prof__state[data-state='past_due'],
.prof__state[data-state='unpaid'] { color: var(--vt-status-warning); }
.prof__state[data-state='canceled'],
.prof__state[data-state='incomplete_expired'] { color: var(--vt-text-tertiary); }

.prof__subheading {
  margin: var(--vt-space-3) 0 var(--vt-space-1);
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.prof__lines,
.prof__totals {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: var(--vt-space-2) 0 0;
  padding: 0;
  list-style: none;
}

.prof__line {
  display: flex;
  justify-content: space-between;
  gap: var(--vt-space-3);
}

.prof__line dd {
  margin: 0;
}

.prof__line--total {
  font-weight: var(--vt-weight-semibold);
}

.prof__number {
  font-family: var(--vt-font-mono);
  font-variant-numeric: tabular-nums;
}

.prof__payment {
  display: flex;
  justify-content: space-between;
  gap: var(--vt-space-3);
  color: inherit;
}

/* A breakpoint, not a size token: the width at which three panels stop fitting. */
@media (max-width: 64rem) {
  .prof__grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
