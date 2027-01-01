<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtCard, VtCheckbox, VtField, VtInput, VtPageHeader, VtSelect, VtWizard, type VtSelectOption, type VtStep } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useCatalogueWizard } from '../Composables/useCatalogueWizard'
import { useWizardStep } from '../Composables/useWizardStep'
import AdminLayout from '../Layouts/AdminLayout.vue'

const props = defineProps<{
  // What token packages are sold in; a package has one price, in one of these.
  currencies: string[]
  // Kinds, never rates: the Tax module decides the rate at the sale.
  rateKinds: string[]
}>()

const { t } = useI18n()
const { errorText } = useCatalogueWizard()
const wizard = useWizardStep('package')

// Strings throughout: the backend parses the price.
const form = reactive({
  productKey: '',
  packageKey: '',
  name: '',
  tokenCount: '',
  expiresAfterDays: '',
  taxRateKind: props.rateKinds[0] ?? '',
  currency: props.currencies[0] ?? '',
  amount: '',
  publish: false,
})

const step = ref(0)

const steps = computed<VtStep[]>(() => [
  { id: 'identity', label: t('catalogWizard.tokenPackage.stepIdentity') },
  { id: 'tokens', label: t('catalogWizard.tokenPackage.stepTokens') },
  { id: 'price', label: t('catalogWizard.tokenPackage.stepPrice') },
])

const rateKindOptions = computed<VtSelectOption[]>(() => props.rateKinds.map((k) => ({ value: k, label: t(`catalog.rateKind.${k}`) })))

const currencyOptions = computed<VtSelectOption[]>(() => props.currencies.map((c) => ({ value: c, label: c })))

// A convenience only — the server validates every step.
const canAdvance = (index: number): boolean => {
  if (index === 0) {
    return form.productKey !== '' && form.packageKey !== '' && form.name !== ''
  }
  if (index === 1) {
    return form.tokenCount !== ''
  }
  return form.amount !== ''
}

const payload = () => ({
  product_key: form.productKey,
  package_key: form.packageKey,
  name: form.name,
  token_count: form.tokenCount,
  expires_after_days: form.expiresAfterDays || null,
  tax_rate_kind: form.taxRateKind,
  currency: form.currency,
  amount: form.amount,
  publish: form.publish,
})

const onNext = (from: number): void => {
  const id = steps.value[from]?.id ?? 'identity'
  wizard.submit('/admin/catalog/token-packages/validate', { ...payload(), step: id }, () => {
    step.value = from + 1
  })
}
const onBack = (from: number): void => {
  step.value = from - 1
}
const onFinish = (): void => wizard.submit('/admin/catalog/token-packages', payload())
</script>

<template>
  <AdminLayout>
    <Head :title="t('catalogWizard.tokenPackage.title')" />

    <VtPageHeader :title="t('catalogWizard.tokenPackage.title')">
      <template #overline><Link href="/admin/catalog/token-packages" class="cw__back">{{ t('catalog.tokenPackages') }}</Link></template>
    </VtPageHeader>

    <VtCard class="cw__panel">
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
        <template #identity>
          <div class="cw__fields">
            <VtField :label="t('catalogWizard.tokenPackage.productKey')" :hint="t('catalogWizard.plan.productKeyHint')" :error="errorText(wizard.errors.value.product_key)" required>
              <VtInput v-model="form.productKey" :invalid="!!wizard.errors.value.product_key" />
            </VtField>
            <VtField :label="t('catalogWizard.tokenPackage.packageKey')" :error="errorText(wizard.errors.value.package_key)" required>
              <VtInput v-model="form.packageKey" :invalid="!!wizard.errors.value.package_key" />
            </VtField>
            <VtField :label="t('catalogWizard.tokenPackage.name')" :error="errorText(wizard.errors.value.name)" required>
              <VtInput v-model="form.name" :invalid="!!wizard.errors.value.name" />
            </VtField>
          </div>
        </template>

        <template #tokens>
          <div class="cw__fields">
            <VtField :label="t('catalogWizard.tokenPackage.tokenCount')" :error="errorText(wizard.errors.value.token_count)" required>
              <VtInput v-model="form.tokenCount" :invalid="!!wizard.errors.value.token_count" />
            </VtField>
            <VtField :label="t('catalogWizard.tokenPackage.expiresAfterDays')" :error="errorText(wizard.errors.value.expires_after_days)">
              <VtInput v-model="form.expiresAfterDays" :invalid="!!wizard.errors.value.expires_after_days" />
            </VtField>
            <VtField :label="t('catalogWizard.tokenPackage.taxRateKind')" :hint="t('catalogWizard.tokenPackage.taxRateKindHint')" :error="errorText(wizard.errors.value.tax_rate_kind)" required>
              <VtSelect v-model="form.taxRateKind" :options="rateKindOptions" />
            </VtField>
          </div>
        </template>

        <template #price>
          <div class="cw__fields">
            <VtField :label="t('catalogWizard.tokenPackage.currency')" :hint="t('catalogWizard.tokenPackage.currencyHint')" :error="errorText(wizard.errors.value.currency)" required>
              <VtSelect v-model="form.currency" :options="currencyOptions" />
            </VtField>
            <VtField :label="`${t('catalogWizard.tokenPackage.amount')} (${form.currency})`" :hint="t('catalogWizard.tokenPackage.amountHint')" :error="errorText(wizard.errors.value.amount)" required>
              <VtInput v-model="form.amount" :invalid="!!wizard.errors.value.amount" />
            </VtField>
            <VtCheckbox v-model="form.publish">{{ t('catalogWizard.tokenPackage.publish') }}</VtCheckbox>
            <p class="cw__hint">{{ t('catalogWizard.tokenPackage.publishHint') }}</p>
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



.cw__fields {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-4);
  max-inline-size: calc(calc(var(--vt-space-8) * 4) * 4);
}

.cw__hint {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.cw__error {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-status-danger);
}
</style>
