<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3'
import { VtButton, VtCard, VtField, VtInput, VtPageHeader, VtSelect, VtTable, VtWizard, type VtColumn, type VtSelectOption, type VtStep } from '@venture-co-group/ui'
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useCatalogueWizard } from '../Composables/useCatalogueWizard'
import { useWizardStep } from '../Composables/useWizardStep'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Tier = { upTo: number | null; unitAmount: string; flatAmount: string | null }
type Price = {
  id: string
  // Whether the server lets a country carry its own amount on this price.
  overridable: boolean
  currency: string
  interval: 'day' | 'week' | 'month' | 'year'
  intervalCount: number
  model: string
  // Formatted by the backend.
  amount: string | null
  // Gross or net (M7.4); the breakdown is worked out and formatted by the backend.
  taxBehavior: 'exclusive' | 'inclusive'
  taxBreakdown: BreakdownRow[]
  packageSize: number | null
  meterKey: string | null
  tiers: Tier[]
}

// One country's figures for one price; every field is text from the backend.
type BreakdownRow = { country: string; rate: string | null; net: string | null; tax: string | null; gross: string | null }

// A country's own amount for one price; the amount is formatted by the backend.
type Override = { priceId: string; country: string; amount: string }

const props = defineProps<{
  // Null on the first step: nothing exists yet.
  plan: { id: string; productKey: string; planKey: string; name: string } | null
  version: { id: string; version: number; published: boolean } | null
  prices: Price[]
  overrides: Override[]
  countries: string[]
  currencies: { code: string; exponent: number }[]
  models: string[]
  intervals: string[]
}>()

const { t } = useI18n()
const { errorText } = useCatalogueWizard()
// One error bag per kind of write: an error on one must not light up another.
const planStep = useWizardStep('plan')
const priceStep = useWizardStep('price')
// Adding is one intention; each removal is its own (below). They share one error
// bag because both answer on the same part of the screen.
const overrideStep = useWizardStep('override')
const publishStep = useWizardStep('publish')

// Everything typed is text; the backend parses it. The screen never turns a
// field into a number.
const plan = reactive({ productKey: '', planKey: '', name: '' })
const blankTier = () => ({ upTo: '', unitAmount: '', flatAmount: '' })
const price = reactive({
  currency: props.currencies[0]?.code ?? '',
  interval: 'month',
  intervalCount: '1',
  model: 'flat',
  taxBehavior: 'exclusive',
  amount: '',
  packageSize: '',
  meterKey: '',
  tiers: [blankTier()],
})

// With a plan the wizard opens on the prices; without one, on the plan.
const step = ref(props.plan ? 1 : 0)
watch(() => props.plan?.id, (id) => {
  if (id) {
    step.value = 1
  }
})

const overrideForm = reactive({ priceId: '', country: '', amount: '' })
const overridablePrices = computed(() => props.prices.filter((p) => p.overridable))
watch(
  overridablePrices,
  (list) => {
    if (!list.some((p) => p.id === overrideForm.priceId)) {
      overrideForm.priceId = list[0]?.id ?? ''
    }
  },
  { immediate: true },
)

const steps = computed<VtStep[]>(() => [
  { id: 'plan', label: t('catalogWizard.plan.stepPlan') },
  { id: 'prices', label: t('catalogWizard.plan.stepPrices') },
  { id: 'publish', label: t('catalogWizard.plan.stepPublish') },
])

const isTiered = computed(() => price.model === 'tiered_graduated' || price.model === 'tiered_volume')
const hasAmount = computed(() => !isTiered.value)
const exponent = computed(() => props.currencies.find((c) => c.code === price.currency)?.exponent ?? 0)

const priceLabel = (p: Price): string => `${p.currency} / ${t(`interval.${p.interval}`, p.intervalCount)}`
const overridePriceOptions = computed<VtSelectOption[]>(() => overridablePrices.value.map((p) => ({ value: p.id, label: priceLabel(p) })))
const overrideCountryOptions = computed<VtSelectOption[]>(() => props.countries.map((c) => ({ value: c, label: c })))
const overrideCurrency = computed(() => props.prices.find((p) => p.id === overrideForm.priceId)?.currency ?? '')
const overrideExponent = computed(() => props.currencies.find((c) => c.code === overrideCurrency.value)?.exponent ?? 0)

type OverrideRow = Override & { price: string; remove: string }
const overrideRows = computed<OverrideRow[]>(() =>
  props.overrides.map((o) => {
    const price = props.prices.find((p) => p.id === o.priceId)

    return { ...o, price: price ? priceLabel(price) : '', remove: '' }
  }),
)
const overrideColumns = computed<VtColumn<OverrideRow>[]>(() => [
  { key: 'country', label: t('catalogWizard.plan.overrideCountry'), mono: true },
  { key: 'price', label: t('catalogWizard.plan.overridePrice') },
  { key: 'amount', label: t('catalogWizard.plan.amount'), align: 'right', mono: true },
  { key: 'remove', label: '' },
])

const addOverride = (): void => {
  overrideStep.submit(`${base.value}/overrides`, { price_id: overrideForm.priceId, country: overrideForm.country, amount: overrideForm.amount }, () => {
    overrideForm.amount = ''
  })
}
// A redirect that carries an error is a stored answer to its key: reusing the key
// would replay that refusal. So the key is renewed whenever a request finishes,
// success or not — one key per row, and the loading state is per row too.
watch(overrideStep.busy, (busy) => {
  if (!busy) {
    overrideStep.renewKey()
  }
})
const rowId = (row: Override): string => `${row.priceId}:${row.country}`
const removalKeys = new Map<string, string>()
const removing = ref<string[]>([])
const removeOverride = (row: OverrideRow): void => {
  const id = rowId(row)
  if (removing.value.includes(id)) {
    return
  }
  const key = removalKeys.get(id) ?? crypto.randomUUID()
  removalKeys.set(id, key)
  removing.value = [...removing.value, id]
  router.post(`${base.value}/overrides/remove`, { price_id: row.priceId, country: row.country }, {
    headers: { 'Idempotency-Key': key },
    errorBag: 'override',
    preserveScroll: true,
    onFinish: () => {
      removalKeys.delete(id)
      removing.value = removing.value.filter((x) => x !== id)
    },
  })
}

const currencyOptions = computed<VtSelectOption[]>(() => props.currencies.map((c) => ({ value: c.code, label: c.code })))
const intervalOptions = computed<VtSelectOption[]>(() => props.intervals.map((i) => ({ value: i, label: t(`interval.${i}`, 1) })))
const modelOptions = computed<VtSelectOption[]>(() => props.models.map((m) => ({ value: m, label: t(`pricingModel.${m}`) })))
const taxBehaviorOptions = computed<VtSelectOption[]>(() => [
  { value: 'exclusive', label: t('catalogWizard.plan.taxBehaviorExclusive') },
  { value: 'inclusive', label: t('catalogWizard.plan.taxBehaviorInclusive') },
])

// Only a fixed-amount price has a breakdown; the backend leaves the others empty.
const breakdownPrices = computed(() => props.prices.filter((p) => p.taxBreakdown.length > 0))
type BreakdownTableRow = BreakdownRow & { id: string }
const breakdownColumns = computed<VtColumn<BreakdownTableRow>[]>(() => [
  { key: 'country', label: t('catalogWizard.plan.breakdownCountry'), mono: true },
  { key: 'rate', label: t('catalogWizard.plan.breakdownRate'), align: 'right', mono: true },
  { key: 'net', label: t('catalogWizard.plan.breakdownNet'), align: 'right', mono: true },
  { key: 'tax', label: t('catalogWizard.plan.breakdownTax'), align: 'right', mono: true },
  { key: 'gross', label: t('catalogWizard.plan.breakdownGross'), align: 'right', mono: true },
])
const breakdownRows = (p: Price): BreakdownTableRow[] => p.taxBreakdown.map((r) => ({ ...r, id: `${p.id}:${r.country}` }))

// A convenience only — the server validates every step.
const canAdvance = (index: number): boolean => {
  if (index === 0) {
    return props.plan !== null || (plan.productKey !== '' && plan.planKey !== '' && plan.name !== '')
  }
  if (index === 1) {
    return props.prices.length > 0
  }
  return true
}

const base = computed(() => (props.plan && props.version ? `/admin/catalog/plans/${props.plan.id}/versions/${props.version.id}` : ''))

const onNext = (from: number): void => {
  if (from === 0 && !props.plan) {
    // The write itself: it comes back as a redirect to the setup page.
    planStep.submit('/admin/catalog/plans', { product_key: plan.productKey, plan_key: plan.planKey, name: plan.name })
    return
  }
  step.value = from + 1
}
const onBack = (from: number): void => {
  step.value = from - 1
}

const addTier = (): void => {
  price.tiers.push(blankTier())
}
const removeTier = (index: number): void => {
  price.tiers.splice(index, 1)
}

const addPrice = (): void => {
  const common = { currency: price.currency, interval: price.interval, interval_count: price.intervalCount || null, model: price.model, tax_behavior: price.taxBehavior }
  const body = isTiered.value
    ? { ...common, tiers: price.tiers.map((x) => ({ up_to: x.upTo || null, unit_amount: x.unitAmount, flat_amount: x.flatAmount || null })) }
    : {
        ...common,
        amount: price.amount,
        package_size: price.model === 'package' ? price.packageSize : null,
        meter_key: price.model === 'metered' ? price.meterKey : null,
      }

  priceStep.submit(`${base.value}/prices`, body, () => {
    price.amount = ''
    price.packageSize = ''
    price.meterKey = ''
    price.tiers = [blankTier()]
  })
}

const onFinish = (): void => publishStep.submit(`${base.value}/publish`, {})

const columns = computed<VtColumn<Price>[]>(() => [
  { key: 'currency', label: t('catalogWizard.plan.currency'), mono: true },
  { key: 'interval', label: t('catalogWizard.plan.interval') },
  { key: 'model', label: t('catalogWizard.plan.model') },
  { key: 'taxBehavior', label: t('catalogWizard.plan.taxBehavior') },
  { key: 'amount', label: t('catalogWizard.plan.amount'), align: 'right', mono: true },
])

const tierError = (index: number, field: string): string | undefined =>
  errorText((priceStep.errors.value as Record<string, string | undefined>)[`tiers.${index}.${field}`])
</script>

<template>
  <AdminLayout>
    <Head :title="t('catalogWizard.plan.title')" />

    <VtPageHeader :title="t('catalogWizard.plan.title')">
      <template #overline><Link href="/admin/catalog" class="cw__back">{{ t('cataloguePlan.back') }}</Link></template>
      <template v-if="plan && version" #description>
        <span class="cw__meta"><span class="cw__code">{{ props.plan?.productKey }} / {{ props.plan?.planKey }}</span> · {{ props.plan?.name }}</span>
      </template>
    </VtPageHeader>

    <VtCard class="cw__panel">
      <p
        v-for="bag in [planStep, publishStep]"
        :key="bag === planStep ? 'plan' : 'publish'"
        v-show="bag.errors.value.wizard || bag.errors.value.tenant_offboarded"
        class="cw__error"
        role="alert"
      >
        {{ errorText(bag.errors.value.wizard ?? 'tenant_offboarded') }}
      </p>

      <VtWizard
        :steps="steps"
        :model-value="step"
        :can-advance="canAdvance"
        :busy="planStep.busy.value || publishStep.busy.value"
        :label="t('catalogWizard.stepsLabel')"
        :labels="{ back: t('catalogWizard.back'), next: t('catalogWizard.next'), finish: t('catalogWizard.plan.publish') }"
        :status-labels="{ complete: t('catalogWizard.step.complete'), current: t('catalogWizard.step.current'), upcoming: t('catalogWizard.step.upcoming') }"
        @next="onNext"
        @back="onBack"
        @finish="onFinish"
      >
        <template #plan>
          <div v-if="props.plan" class="cw__fields">
            <p class="cw__meta"><span class="cw__code">{{ props.plan.productKey }} / {{ props.plan.planKey }}</span> · {{ props.plan.name }}</p>
            <p v-if="version" class="cw__meta">{{ t('catalogWizard.plan.draftNote', { n: version.version }) }}</p>
          </div>
          <div v-else class="cw__fields">
            <VtField :label="t('catalogWizard.plan.productKey')" :hint="t('catalogWizard.plan.productKeyHint')" :error="errorText(planStep.errors.value.product_key)" required>
              <VtInput v-model="plan.productKey" :invalid="!!planStep.errors.value.product_key" />
            </VtField>
            <VtField :label="t('catalogWizard.plan.planKey')" :error="errorText(planStep.errors.value.plan_key)" required>
              <VtInput v-model="plan.planKey" :invalid="!!planStep.errors.value.plan_key" />
            </VtField>
            <VtField :label="t('catalogWizard.plan.name')" :error="errorText(planStep.errors.value.name)" required>
              <VtInput v-model="plan.name" :invalid="!!planStep.errors.value.name" />
            </VtField>
          </div>
        </template>

        <template #prices>
          <div class="cw__fields cw__fields--wide">
            <h2 v-if="version" class="cw__heading">{{ t('catalogWizard.plan.pricesTitle', { n: version.version }) }}</h2>

            <p v-if="!prices.length" class="cw__meta">{{ t('catalogWizard.plan.noPrices') }}</p>
            <div v-else class="cw__scroll">
              <VtTable :columns="columns" :rows="prices" :caption="t('cataloguePlan.prices')">
                <template #cell="{ row, column, value }">
                  <template v-if="column.key === 'interval'">{{ t(`interval.${row.interval}`, row.intervalCount) }}</template>
                  <template v-else-if="column.key === 'model'">{{ t(`pricingModel.${row.model}`) }}</template>
                  <template v-else-if="column.key === 'taxBehavior'">{{ t(`catalogWizard.plan.taxBehavior${row.taxBehavior === 'inclusive' ? 'Inclusive' : 'Exclusive'}`) }}</template>
                  <template v-else-if="column.key === 'amount'">
                    <template v-if="row.tiers.length">
                      <span v-for="(tier, i) in row.tiers" :key="i" class="cw__tier">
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

            <p v-if="priceStep.errors.value.wizard || priceStep.errors.value.tenant_offboarded" class="cw__error" role="alert">
              {{ errorText(priceStep.errors.value.wizard ?? 'tenant_offboarded') }}
            </p>

            <div class="cw__fields">
              <VtField :label="t('catalogWizard.plan.currency')" :error="errorText(priceStep.errors.value.currency)" required>
                <VtSelect v-model="price.currency" :options="currencyOptions" />
              </VtField>
              <VtField :label="t('catalogWizard.plan.interval')" :error="errorText(priceStep.errors.value.interval)">
                <VtSelect v-model="price.interval" :options="intervalOptions" />
              </VtField>
              <VtField :label="t('catalogWizard.plan.intervalCount')" :error="errorText(priceStep.errors.value.interval_count)">
                <VtInput v-model="price.intervalCount" :invalid="!!priceStep.errors.value.interval_count" />
              </VtField>
              <VtField :label="t('catalogWizard.plan.model')" :error="errorText(priceStep.errors.value.model)">
                <VtSelect v-model="price.model" :options="modelOptions" />
              </VtField>

              <VtField :label="t('catalogWizard.plan.taxBehavior')" :hint="t('catalogWizard.plan.taxBehaviorHint')" :error="errorText(priceStep.errors.value.tax_behavior)">
                <VtSelect v-model="price.taxBehavior" :options="taxBehaviorOptions" />
              </VtField>

              <VtField v-if="hasAmount" :label="t('catalogWizard.plan.amount')" :hint="t('catalogWizard.plan.amountHint', { n: exponent })" :error="errorText(priceStep.errors.value.amount)" required>
                <VtInput v-model="price.amount" :invalid="!!priceStep.errors.value.amount" />
              </VtField>
              <VtField v-if="price.model === 'package'" :label="t('catalogWizard.plan.packageSize')" :error="errorText(priceStep.errors.value.package_size)" required>
                <VtInput v-model="price.packageSize" :invalid="!!priceStep.errors.value.package_size" />
              </VtField>
              <VtField v-if="price.model === 'metered'" :label="t('catalogWizard.plan.meterKey')" :error="errorText(priceStep.errors.value.meter_key)" required>
                <VtInput v-model="price.meterKey" :invalid="!!priceStep.errors.value.meter_key" />
              </VtField>

              <fieldset v-if="isTiered" class="cw__tiers">
                <legend class="cw__legend">{{ t('catalogWizard.plan.tiers') }}</legend>
                <p v-if="priceStep.errors.value.tiers" class="cw__error" role="alert">{{ errorText(priceStep.errors.value.tiers) }}</p>
                <div v-for="(tier, index) in price.tiers" :key="index" class="cw__tier-row">
                  <VtField :label="t('catalogWizard.plan.upTo')" :error="tierError(index, 'up_to')">
                    <VtInput v-model="tier.upTo" />
                  </VtField>
                  <VtField :label="t('catalogWizard.plan.unitAmount')" :hint="t('catalogWizard.plan.amountHint', { n: exponent })" :error="tierError(index, 'unit_amount')" required>
                    <VtInput v-model="tier.unitAmount" />
                  </VtField>
                  <VtField :label="t('catalogWizard.plan.flatAmount')" :error="tierError(index, 'flat_amount')">
                    <VtInput v-model="tier.flatAmount" />
                  </VtField>
                  <VtButton v-if="price.tiers.length > 1" type="button" variant="ghost" size="sm" @click="removeTier(index)">
                    {{ t('catalogWizard.plan.removeTier') }}
                  </VtButton>
                </div>
                <VtButton type="button" variant="ghost" size="sm" @click="addTier">{{ t('catalogWizard.plan.addTier') }}</VtButton>
              </fieldset>

              <VtButton type="button" variant="secondary" :loading="priceStep.busy.value" @click="addPrice">{{ t('catalogWizard.plan.addPrice') }}</VtButton>
            </div>

            <section v-if="breakdownPrices.length" class="cw__fields cw__fields--wide" :aria-label="t('catalogWizard.plan.breakdownTitle')">
              <h2 class="cw__heading">{{ t('catalogWizard.plan.breakdownTitle') }}</h2>
              <p class="cw__meta">{{ t('catalogWizard.plan.breakdownHint') }}</p>
              <div v-for="p in breakdownPrices" :key="p.id" class="cw__scroll">
                <VtTable :columns="breakdownColumns" :rows="breakdownRows(p)" :caption="`${priceLabel(p)} — ${t(`catalogWizard.plan.taxBehavior${p.taxBehavior === 'inclusive' ? 'Inclusive' : 'Exclusive'}`)}`">
                  <template #cell="{ value }">
                    <template v-if="value === null">{{ t('catalogWizard.plan.breakdownNoRate') }}</template>
                    <template v-else>{{ value }}</template>
                  </template>
                </VtTable>
              </div>
            </section>

            <section v-if="overridablePrices.length" class="cw__fields cw__fields--wide" :aria-label="t('catalogWizard.plan.overridesTitle')">
              <h2 class="cw__heading">{{ t('catalogWizard.plan.overridesTitle') }}</h2>
              <p class="cw__meta">{{ t('catalogWizard.plan.overridesHint') }}</p>

              <div v-if="overrideRows.length" class="cw__scroll">
                <VtTable :columns="overrideColumns" :rows="overrideRows" :caption="t('catalogWizard.plan.overridesTitle')">
                  <template #cell="{ row, column, value }">
                    <VtButton v-if="column.key === 'remove'" type="button" variant="ghost" size="sm" :loading="removing.includes(rowId(row))" @click="removeOverride(row)">
                      {{ t('catalogWizard.plan.overrideRemove') }}
                    </VtButton>
                    <template v-else>{{ value }}</template>
                  </template>
                </VtTable>
              </div>

              <p v-if="overrideStep.errors.value.wizard || overrideStep.errors.value.tenant_offboarded" class="cw__error" role="alert">
                {{ errorText(overrideStep.errors.value.wizard ?? 'tenant_offboarded') }}
              </p>

              <div class="cw__fields">
                <VtField :label="t('catalogWizard.plan.overridePrice')" :error="errorText(overrideStep.errors.value.price_id)" required>
                  <VtSelect v-model="overrideForm.priceId" :options="overridePriceOptions" />
                </VtField>
                <VtField :label="t('catalogWizard.plan.overrideCountry')" :error="errorText(overrideStep.errors.value.country)" required>
                  <VtSelect v-model="overrideForm.country" :options="overrideCountryOptions" />
                </VtField>
                <VtField :label="t('catalogWizard.plan.amount')" :hint="t('catalogWizard.plan.amountHint', { n: overrideExponent })" :error="errorText(overrideStep.errors.value.amount)" required>
                  <VtInput v-model="overrideForm.amount" :invalid="!!overrideStep.errors.value.amount" />
                </VtField>
                <VtButton type="button" variant="secondary" :loading="overrideStep.busy.value" @click="addOverride">{{ t('catalogWizard.plan.overrideAdd') }}</VtButton>
              </div>
            </section>
          </div>
        </template>

        <template #publish>
          <div class="cw__fields cw__fields--wide">
            <h2 v-if="version" class="cw__heading">{{ t('catalogWizard.plan.reviewTitle', { n: version.version }) }}</h2>
            <div class="cw__scroll">
              <VtTable :columns="columns" :rows="prices" :caption="t('cataloguePlan.prices')">
                <template #cell="{ row, column, value }">
                  <template v-if="column.key === 'interval'">{{ t(`interval.${row.interval}`, row.intervalCount) }}</template>
                  <template v-else-if="column.key === 'model'">{{ t(`pricingModel.${row.model}`) }}</template>
                  <template v-else-if="column.key === 'taxBehavior'">{{ t(`catalogWizard.plan.taxBehavior${row.taxBehavior === 'inclusive' ? 'Inclusive' : 'Exclusive'}`) }}</template>
                  <template v-else-if="column.key === 'amount'">
                    <template v-if="row.tiers.length">
                      <span v-for="(tier, i) in row.tiers" :key="i" class="cw__tier">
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
            <p class="cw__warn">{{ t('catalogWizard.plan.reviewWarning') }}</p>
          </div>
        </template>
      </VtWizard>
    </VtCard>
  </AdminLayout>
</template>

<style scoped>
.cw__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}


.cw__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.cw__panel {
  margin-block-start: var(--vt-space-4);
}

.cw__fields {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  max-inline-size: calc(calc(var(--vt-space-8) * 4) * 4);
}

.cw__fields--wide {
  max-inline-size: none;
}

.cw__tiers {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: var(--vt-space-3);
  border: thin solid var(--vt-border-strong);
  border-radius: var(--vt-radius-md);
}

.cw__legend {
  padding-inline: var(--vt-space-2);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.cw__tier-row {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: var(--vt-space-3);
  align-items: end;
}

.cw__tier {
  display: block;
}

.cw__scroll {
  overflow-x: auto;
}

.cw__code {
  font-family: var(--vt-font-mono);
}

.cw__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.cw__warn {
  margin: 0;
  color: var(--vt-status-warning);
}

.cw__error {
  margin: 0;
  color: var(--vt-status-danger);
}
</style>
