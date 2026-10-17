<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { computed } from 'vue'
import { VtAvatar, VtBadge, VtCard, VtCardBrand, VtDayGroupedList, VtEmptyState, VtKeyValue, VtPageHeader, type VtBadgeTone, type VtCardBrandName } from '@venture-co-group/ui'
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
// A subscription's state as a badge: the word always, the tone only underlines it.
function stateTone(state: string): VtBadgeTone {
  if (state === 'active' || state === 'trialing') return 'success'
  if (state === 'past_due' || state === 'unpaid') return 'warning'

  return 'neutral'
}

const datedPayments = computed(() => (props.payments ?? []).filter((p): p is PaymentRow & { date: string } => p.date !== null))
</script>

<template>
  <AdminLayout>
    <Head :title="customer.name" />

    <Link href="/admin/customers" class="prof__back">{{ t('customer.back') }}</Link>

    <header class="prof__head">
      <VtAvatar :name="customer.name" size="xl" class="prof__avatar" />
      <VtPageHeader :title="customer.name" class="prof__header">
        <template #description>
          {{ [customer.email ?? t('customer.none'), t('customers.since', { date: customer.createdAt })].join(' · ') }}
        </template>
      </VtPageHeader>
    </header>

    <div class="prof__layout">
      <div class="prof__main">
        <VtCard :title="t('customer.subscriptions')" :heading-level="2" :aria-label="t('customer.subscriptions')">
          <VtEmptyState v-if="!subscriptions.length" :title="t('customer.noSubscriptions')" icon="repeat" />
          <ul v-else class="prof__subs">
            <li v-for="sub in subscriptions" :key="sub.id" class="prof__sub">
              <div class="prof__sub-head">
                <span class="prof__sub-plan">{{ sub.plan }}</span>
                <VtBadge :tone="stateTone(sub.state)" :data-state="sub.state">{{ t(`state.${sub.state}`) }}</VtBadge>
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
                  <VtKeyValue :label="t('customer.nextInvoiceNet')"><span class="prof__number">{{ sub.nextInvoice.subtotal }}</span></VtKeyValue>
                  <VtKeyValue :label="t('customer.nextInvoiceTax')"><span class="prof__number">{{ sub.nextInvoice.tax }}</span></VtKeyValue>
                  <VtKeyValue :label="t('customer.nextInvoiceTotal')"><strong class="prof__number">{{ sub.nextInvoice.total }}</strong></VtKeyValue>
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
        </VtCard>

        <VtCard :title="t('customer.payments')" :heading-level="2" :aria-label="t('customer.payments')">
          <p v-if="payments === null" class="prof__note">{{ t('customer.moneyHidden') }}</p>
          <VtEmptyState v-else-if="!datedPayments.length" :title="t('customer.noPayments')" icon="card" />
          <VtDayGroupedList v-else :items="datedPayments" :locale="locale" :heading-level="3">
            <template #item="{ item }">
              <Link :href="`/admin/payments/${item.id}`" class="prof__payment">
                <span>{{ t(`paymentState.${item.state}`) }}</span>
                <span class="prof__number">{{ item.amount }}</span>
              </Link>
            </template>
          </VtDayGroupedList>
        </VtCard>
      </div>

      <div class="prof__side">
        <VtCard :title="t('customer.profile')" :heading-level="2" :aria-label="t('customer.profile')">
          <VtKeyValue :label="t('customer.email')" :value="customer.email ?? t('customer.none')" />
          <VtKeyValue :label="t('customer.externalRef')"><code class="prof__code">{{ customer.externalRef ?? t('customer.none') }}</code></VtKeyValue>
          <VtKeyValue :label="t('customer.since')" :value="customer.createdAt" />
        </VtCard>

        <VtCard :title="t('customer.billing')" :heading-level="2" :aria-label="t('customer.billing')">
          <VtKeyValue :label="t('customer.currency')" :value="customer.currency ?? t('customer.none')" />
          <VtKeyValue :label="t('customer.invoiceEmail')" :value="customer.invoiceEmail ?? t('customer.none')" />
          <div class="prof__block">
            <span class="prof__label">{{ t('customer.address') }}</span>
            <span v-if="customer.address" class="prof__value">
              {{ [customer.address.line1, customer.address.line2].filter(Boolean).join(' ') }}<br />
              {{ [customer.address.postalCode, customer.address.city].filter(Boolean).join(' ') }}<br />
              {{ customer.address.country }}
            </span>
            <!-- Said in words. "No address yet" is why an invoice cannot be
                 issued, and an empty cell reads as nothing to worry about. -->
            <span v-else class="prof__value prof__value--missing">{{ t('customer.noAddress') }}</span>
          </div>
          <div class="prof__block">
            <span class="prof__label">{{ t('customer.taxIdentity') }}</span>
            <span v-if="customer.taxIdentity" class="prof__value">
              <code class="prof__code">{{ customer.taxIdentity.value }}</code>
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
            </span>
            <span v-else class="prof__value prof__value--missing">{{ t('customer.noTaxIdentity') }}</span>
          </div>
        </VtCard>

        <VtCard :title="t('customer.cards')" :heading-level="2" :aria-label="t('customer.cards')">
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
        </VtCard>
      </div>
    </div>
  </AdminLayout>
</template>

<style scoped>
.prof__back {
  align-self: flex-start;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}

.prof__head {
  display: flex;
  align-items: flex-start;
  gap: var(--vt-space-5);
}

.prof__avatar {
  flex: none;
}

.prof__header {
  flex: 1;
  min-inline-size: 0;
}

/* Figma "Pay · Customer detail": the customer's money on the left, its facts on the right. */
.prof__layout {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
  align-items: start;
  gap: var(--vt-space-5);
}

.prof__main,
.prof__side {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  min-inline-size: 0;
}

.prof__subs,
.prof__cards,
.prof__lines {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.prof__sub + .prof__sub {
  padding-block-start: var(--vt-space-3);
  border-block-start: thin solid var(--vt-border-subtle);
}

.prof__sub-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.prof__sub-plan {
  font: var(--vt-type-body-s-medium);
}

.prof__next {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin-block-start: var(--vt-space-3);
}

.prof__subheading {
  margin: 0;
  font: var(--vt-type-heading-h3);
}

.prof__line,
.prof__payment {
  display: flex;
  justify-content: space-between;
  gap: var(--vt-space-3);
}

.prof__payment {
  color: var(--vt-text-primary);
  text-decoration: none;
}

.prof__payment:hover {
  color: var(--vt-accent-hover);
}

.prof__number {
  font-variant-numeric: tabular-nums;
}

.prof__block {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  padding-block: var(--vt-space-2);
  border-block-end: thin solid var(--vt-border-subtle);
}

.prof__label {
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
}

.prof__value {
  font: var(--vt-type-body-s-medium);
}

.prof__value--missing {
  color: var(--vt-status-warning);
}

.prof__note {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.prof__code {
  font: var(--vt-type-mono-s);
}

.prof__card {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
}

@media (max-width: 64rem) {
  .prof__layout {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
