<script setup lang="ts">
import { VtButton } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import { useWizardStep } from '../../Composables/useWizardStep'
import type { IntegrationSetupDetail } from '../../Composables/integrationSetup'

const props = defineProps<{
  setup: IntegrationSetupDetail
  isOwner: boolean
}>()

const { t } = useI18n()

// `'wizard'`, matching `IntegrationSetupVersionRequest::$errorBag` — the
// form request both of these steps (and `probe`) share (PR #99 review).
// Mutually exclusive on screen (`setup.state` picks one template branch),
// so the two instances never actually race for the same bag.
const marking = useWizardStep('wizard')
const completing = useWizardStep('wizard')

const markAwaiting = (): void => {
  marking.submit(`/admin/integrations/${props.setup.id}/awaiting`, {
    expected_version: props.setup.version,
  })
}

const complete = (): void => {
  completing.submit(`/admin/integrations/${props.setup.id}/complete`, {
    expected_version: props.setup.version,
  })
}
</script>

<template>
  <div class="iawaiting">
    <template v-if="setup.state === 'tested'">
      <h2 class="iawaiting__heading">{{ t('integrations.awaiting.markTitle') }}</h2>
      <p class="iawaiting__hint">{{ t('integrations.awaiting.markHint') }}</p>

      <p v-if="marking.versionConflict.value" class="iawaiting__conflict" role="alert">
        {{ t('integrations.versionConflict.message') }}
        <VtButton type="button" variant="ghost" size="sm" @click="marking.reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
      </p>
      <p v-else-if="marking.code.value" class="iawaiting__error" role="alert">{{ t(`integrations.awaiting.errors.${marking.code.value}`) }}</p>

      <VtButton type="button" :loading="marking.busy.value" :disabled="marking.busy.value" @click="markAwaiting">
        {{ t('integrations.awaiting.markSubmit') }}
      </VtButton>
    </template>

    <template v-else>
      <h2 class="iawaiting__heading">{{ t('integrations.awaiting.completeTitle') }}</h2>
      <p class="iawaiting__hint">{{ t('integrations.awaiting.completeHint') }}</p>

      <template v-if="isOwner">
        <p v-if="completing.versionConflict.value" class="iawaiting__conflict" role="alert">
          {{ t('integrations.versionConflict.message') }}
          <VtButton type="button" variant="ghost" size="sm" @click="completing.reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
        </p>
        <p v-else-if="completing.code.value" class="iawaiting__error" role="alert">
          {{ t(`integrations.awaiting.errors.${completing.code.value}`) }}
        </p>

        <VtButton type="button" :loading="completing.busy.value" :disabled="completing.busy.value" @click="complete">
          {{ t('integrations.awaiting.completeSubmit') }}
        </VtButton>
      </template>
      <p v-else class="iawaiting__ownerOnly">{{ t('integrations.awaiting.ownerOnly') }}</p>
    </template>
  </div>
</template>

<style scoped>
.iawaiting {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.iawaiting__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.iawaiting__hint {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iawaiting__ownerOnly {
  margin: 0;
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iawaiting__error {
  margin: 0;
  color: var(--vt-status-danger);
  font-size: var(--vt-type-body-m-size);
}

.iawaiting__conflict {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}
</style>
