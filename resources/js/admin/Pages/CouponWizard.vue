<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtCheckbox, VtField, VtGlassPanel, VtInput, VtSelect, VtWizard, type VtSelectOption, type VtStep } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useCatalogueWizard } from '../Composables/useCatalogueWizard'
import { useWizardStep } from '../Composables/useWizardStep'
import AdminLayout from '../Layouts/AdminLayout.vue'

const props = defineProps<{
  currencies: { code: string; exponent: number }[]
  durations: string[]
  plans: { id: string; label: string }[]
}>()

const { t } = useI18n()
const { errorText } = useCatalogueWizard()
const wizard = useWizardStep('coupon')

// Text all the way: the backend parses "12.5" and "5.00". The screen holds
// strings and never turns one into a number.
const form = reactive({
  kind: 'percent',
  percent: '',
  currency: props.currencies[0]?.code ?? '',
  amount: '',
  duration: 'once',
  durationInPeriods: '',
  redeemBy: '',
  maxRedemptions: '',
  stackable: false,
  planId: '',
  code: '',
})

const step = ref(0)

const steps = computed<VtStep[]>(() => [
  { id: 'discount', label: t('catalogWizard.coupon.stepDiscount') },
  { id: 'terms', label: t('catalogWizard.coupon.stepTerms') },
  { id: 'review', label: t('catalogWizard.coupon.stepReview') },
])

const kindOptions = computed<VtSelectOption[]>(() => [
  { value: 'percent', label: t('catalogWizard.coupon.kindPercent') },
  { value: 'amount', label: t('catalogWizard.coupon.kindAmount') },
])
const currencyOptions = computed<VtSelectOption[]>(() => props.currencies.map((c) => ({ value: c.code, label: c.code })))
const durationOptions = computed<VtSelectOption[]>(() => props.durations.map((d) => ({ value: d, label: t(`couponDuration.${d}`) })))
const planOptions = computed<VtSelectOption[]>(() => [
  { value: '', label: t('catalogWizard.coupon.anyPlan') },
  ...props.plans.map((p) => ({ value: p.id, label: p.label })),
])

// Only a convenience: the button waits for something to check. The server
// decides what is valid, at every step.
const canAdvance = (index: number): boolean => {
  if (index === 0) {
    return form.kind === 'percent' ? form.percent !== '' : form.amount !== ''
  }
  if (index === 2) {
    return form.code !== ''
  }
  return true
}

const payload = () => ({
  kind: form.kind,
  percent: form.kind === 'percent' ? form.percent : null,
  amount: form.kind === 'amount' ? form.amount : null,
  currency: form.kind === 'amount' ? form.currency : null,
  duration: form.duration,
  duration_in_periods: form.duration === 'repeating' ? form.durationInPeriods : null,
  redeem_by: form.redeemBy || null,
  max_redemptions: form.maxRedemptions || null,
  stackable: form.stackable,
  plan_id: form.planId || null,
  code: form.code,
})

// Steps 0 and 1 are checked by the server before the wizard moves on; the
// wizard's own "next" only asks, it does not decide.
const onNext = (from: number): void => {
  const id = steps.value[from]?.id ?? 'discount'
  wizard.submit('/admin/catalog/coupons/validate', { ...payload(), step: id }, () => {
    step.value = from + 1
  })
}
const onBack = (from: number): void => {
  step.value = from - 1
}
const onFinish = (): void => wizard.submit('/admin/catalog/coupons', payload())
</script>

<template>
  <AdminLayout>
    <Head :title="t('catalogWizard.coupon.title')" />

    <Link href="/admin/catalog/coupons" class="cw__back">{{ t('catalog.coupons') }}</Link>
    <h1 class="cw__title">{{ t('catalogWizard.coupon.title') }}</h1>

    <VtGlassPanel class="cw__panel">
      <p v-if="wizard.errors.value.wizard || wizard.errors.value.tenant_offboarded" class="cw__error" role="alert">
        {{ errorText(wizard.errors.value.wizard ?? 'tenant_offboarded') }}
      </p>

      <VtWizard
        :steps="steps"
        :model-value="step"
        :can-advance="canAdvance"
        :busy="wizard.busy.value"
        :label="t('catalogWizard.stepsLabel')"
        :labels="{ back: t('catalogWizard.back'), next: t('catalogWizard.next'), finish: t('catalogWizard.finish') }"
        :status-labels="{ complete: t('catalogWizard.step.complete'), current: t('catalogWizard.step.current'), upcoming: t('catalogWizard.step.upcoming') }"
        @next="onNext"
        @back="onBack"
        @finish="onFinish"
      >
        <template #discount>
          <div class="cw__fields">
            <VtField :label="t('catalogWizard.coupon.kind')">
              <VtSelect v-model="form.kind" :options="kindOptions" />
            </VtField>
            <VtField v-if="form.kind === 'percent'" :label="t('catalogWizard.coupon.percent')" :hint="t('catalogWizard.coupon.percentHint')" :error="errorText(wizard.errors.value.percent)" required>
              <VtInput v-model="form.percent" :invalid="!!wizard.errors.value.percent" />
            </VtField>
            <template v-else>
              <VtField :label="t('catalogWizard.coupon.currency')" :error="errorText(wizard.errors.value.currency)" required>
                <VtSelect v-model="form.currency" :options="currencyOptions" />
              </VtField>
              <VtField :label="t('catalogWizard.coupon.amount')" :hint="t('catalogWizard.coupon.amountHint')" :error="errorText(wizard.errors.value.amount)" required>
                <VtInput v-model="form.amount" :invalid="!!wizard.errors.value.amount" />
              </VtField>
            </template>
          </div>
        </template>

        <template #terms>
          <div class="cw__fields">
            <VtField :label="t('catalogWizard.coupon.duration')" :error="errorText(wizard.errors.value.duration)">
              <VtSelect v-model="form.duration" :options="durationOptions" />
            </VtField>
            <VtField v-if="form.duration === 'repeating'" :label="t('catalogWizard.coupon.periods')" :error="errorText(wizard.errors.value.duration_in_periods)" required>
              <VtInput v-model="form.durationInPeriods" :invalid="!!wizard.errors.value.duration_in_periods" />
            </VtField>
            <VtField :label="t('catalogWizard.coupon.redeemBy')" :error="errorText(wizard.errors.value.redeem_by)">
              <VtInput v-model="form.redeemBy" type="date" :invalid="!!wizard.errors.value.redeem_by" />
            </VtField>
            <VtField :label="t('catalogWizard.coupon.maxRedemptions')" :error="errorText(wizard.errors.value.max_redemptions)">
              <VtInput v-model="form.maxRedemptions" :invalid="!!wizard.errors.value.max_redemptions" />
            </VtField>
            <VtField :label="t('catalogWizard.coupon.plan')" :error="errorText(wizard.errors.value.plan_id)">
              <VtSelect v-model="form.planId" :options="planOptions" />
            </VtField>
            <VtCheckbox v-model="form.stackable">{{ t('catalogWizard.coupon.stackable') }}</VtCheckbox>
          </div>
        </template>

        <template #review>
          <div class="cw__fields">
            <VtField :label="t('catalogWizard.coupon.code')" :hint="t('catalogWizard.coupon.codeHint')" :error="errorText(wizard.errors.value.code)" required>
              <VtInput v-model="form.code" :invalid="!!wizard.errors.value.code" />
            </VtField>
          </div>
        </template>
      </VtWizard>
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.cw__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.cw__title {
  margin: 0 0 var(--vt-space-4);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.cw__panel {
  padding: var(--vt-space-5);
}

.cw__fields {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  max-inline-size: calc(calc(var(--vt-space-8) * 4) * 4);
}

.cw__error {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-status-danger);
}
</style>
