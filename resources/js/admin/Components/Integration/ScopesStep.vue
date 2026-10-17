<script setup lang="ts">
import { VtButton, VtCheckbox, VtField, VtInput } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useWizardStep } from '../../Composables/useWizardStep'
import type { IntegrationSetupDetail } from '../../Composables/integrationSetup'

const props = defineProps<{
  setup: IntegrationSetupDetail
  isOwner: boolean
  // `App\Modules\Identity\Domain\ServiceScope::values()`/`::ownerOnly()`
  // (PR #99 review, NIT): the backend's own closed catalogue, not a copy
  // typed here that could silently drift from the one `/v1` actually checks.
  scopeCatalogue: string[]
  ownerOnlyScopes: string[]
}>()

const { t } = useI18n()

// vue-i18n reads a dotted message key as a NESTED path, so `subscriptions.read`
// cannot be a message key by itself — the dictionary names it
// `subscriptions_read` instead, and this is the one place that translates
// between the two.
const scopeKey = (scope: string): string => scope.replace(/\./g, '_')

const selected = reactive<Record<string, boolean>>(Object.fromEntries(props.scopeCatalogue.map((s) => [s, false])))
const canToggle = (scope: string): boolean => props.isOwner || !props.ownerOnlyScopes.includes(scope)

// TODO @venture-co-group/ui: tag/multi-value input — this list-with-add/
// remove stands in for a `VtTagInput`/`VtComboBox` the package does not
// have yet (reported, not built as a silent parallel — CLAUDE.md §11).
const planAllowList = ref<string[]>([])
const newPlanId = ref('')
const addPlanId = (): void => {
  const value = newPlanId.value.trim()

  if (value !== '' && !planAllowList.value.includes(value)) {
    planAllowList.value.push(value)
  }

  newPlanId.value = ''
}
const removePlanId = (id: string): void => {
  planAllowList.value = planAllowList.value.filter((p) => p !== id)
}

const { errors, code, versionConflict, busy, submit, reload } = useWizardStep('scopes')

const chosenCount = computed(() => props.scopeCatalogue.filter((s) => selected[s]).length)

const onSubmit = (): void => {
  const scopes = props.scopeCatalogue.filter((s) => selected[s])

  submit(`/admin/integrations/${props.setup.id}/scopes`, {
    expected_version: props.setup.version,
    scopes,
    plan_allow_list: planAllowList.value.length > 0 ? planAllowList.value : null,
  })
}
</script>

<template>
  <div class="iscope">
    <h2 class="iscope__heading">{{ t('integrations.scopes.title') }}</h2>
    <p class="iscope__hint">{{ t('integrations.scopes.hint') }}</p>

    <fieldset class="iscope__fieldset">
      <legend class="iscope__legend">{{ t('integrations.scopes.title') }}</legend>
      <div v-for="scope in scopeCatalogue" :key="scope" class="iscope__row">
        <VtCheckbox :model-value="selected[scope]" :disabled="!canToggle(scope)" @update:model-value="(v) => (selected[scope] = v)">
          {{ t(`integrations.scopeName.${scopeKey(scope)}`) }}
        </VtCheckbox>
        <p v-if="!canToggle(scope)" class="iscope__ownerOnly">{{ t('integrations.scopes.ownerOnly') }}</p>
      </div>
    </fieldset>
    <p v-if="errors.scopes" class="iscope__error" role="alert">{{ errors.scopes }}</p>

    <VtField :label="t('integrations.scopes.planAllowList')" :hint="t('integrations.scopes.planAllowListHint')">
      <div class="iscope__planAdd">
        <VtInput v-model="newPlanId" :placeholder="t('integrations.scopes.planAllowListPlaceholder')" @keydown.enter.prevent="addPlanId" />
        <VtButton type="button" variant="ghost" size="sm" @click="addPlanId">{{ t('integrations.scopes.planAllowListAdd') }}</VtButton>
      </div>
    </VtField>
    <ul v-if="planAllowList.length" class="iscope__planList">
      <li v-for="id in planAllowList" :key="id" class="iscope__planItem">
        <span class="iscope__code">{{ id }}</span>
        <VtButton type="button" variant="ghost" size="sm" @click="removePlanId(id)">{{ t('integrations.scopes.planAllowListRemove') }}</VtButton>
      </li>
    </ul>
    <p v-else class="iscope__meta">{{ t('integrations.scopes.planAllowListAll') }}</p>
    <p v-if="errors.plan_allow_list" class="iscope__error" role="alert">{{ errors.plan_allow_list }}</p>

    <p v-if="versionConflict" class="iscope__conflict" role="alert">
      {{ t('integrations.versionConflict.message') }}
      <VtButton type="button" variant="ghost" size="sm" @click="reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
    </p>
    <p v-else-if="code" class="iscope__error" role="alert">{{ t(`integrations.scopes.errors.${code}`) }}</p>

    <VtButton type="button" :loading="busy" :disabled="busy || chosenCount === 0" @click="onSubmit">
      {{ t('integrations.scopes.submit') }}
    </VtButton>
  </div>
</template>

<style scoped>
.iscope {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.iscope__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.iscope__hint,
.iscope__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iscope__fieldset {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  border: 0;
}

.iscope__legend {
  padding: 0;
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
  color: var(--vt-text-tertiary);
}

.iscope__row {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
}

.iscope__ownerOnly {
  margin: 0 0 0 var(--vt-space-6);
  color: var(--vt-status-warning);
  font-size: var(--vt-type-caption-size);
}

.iscope__planAdd {
  display: flex;
  gap: var(--vt-space-2);
}

.iscope__planList {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}

.iscope__planItem {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}

.iscope__code {
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-body-m-size);
}

.iscope__error {
  margin: 0;
  color: var(--vt-status-danger);
  font-size: var(--vt-type-body-m-size);
}

.iscope__conflict {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}
</style>
