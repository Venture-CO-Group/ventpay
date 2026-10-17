<script setup lang="ts">
import { VtButton } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import { useWizardStep } from '../../Composables/useWizardStep'
import type { IntegrationSetupDetail } from '../../Composables/integrationSetup'

const props = defineProps<{
  setup: IntegrationSetupDetail
}>()

const { t } = useI18n()
// `'wizard'`, matching `IntegrationSetupVersionRequest::$errorBag` — the
// form request this step (and `awaiting`/`complete`) shares (PR #99 review).
const { code, versionConflict, busy, submit, reload } = useWizardStep('wizard')

const onSubmit = (): void => {
  submit(`/admin/integrations/${props.setup.id}/probe`, {
    expected_version: props.setup.version,
  })
}
</script>

<template>
  <div class="iprobe">
    <h2 class="iprobe__heading">{{ t('integrations.probe.title') }}</h2>
    <p class="iprobe__hint">{{ t('integrations.probe.hint') }}</p>

    <!-- The last attempt's own result, if this is a retry — the setup stays
         at this step on anything but `passed` (ADR 0003 §2 step 7). -->
    <p v-if="setup.probeOutcome === 'signature_unverified'" class="iprobe__blocking" role="alert">
      {{ t('integrations.probe.outcome.signature_unverified') }}
    </p>
    <p v-else-if="setup.probeOutcome === 'failed'" class="iprobe__failed" role="alert">
      {{ t('integrations.probe.outcome.failed') }}
    </p>

    <p v-if="versionConflict" class="iprobe__conflict" role="alert">
      {{ t('integrations.versionConflict.message') }}
      <VtButton type="button" variant="ghost" size="sm" @click="reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
    </p>
    <p v-else-if="code" class="iprobe__error" role="alert">{{ t(`integrations.probe.errors.${code}`) }}</p>

    <VtButton type="button" :loading="busy" :disabled="busy" @click="onSubmit">
      {{ setup.probeOutcome === null ? t('integrations.probe.run') : t('integrations.probe.retry') }}
    </VtButton>
  </div>
</template>

<style scoped>
.iprobe {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.iprobe__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.iprobe__hint {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iprobe__blocking {
  margin: 0;
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-1);
  color: var(--vt-status-danger);
  font-size: var(--vt-type-body-m-size);
}

.iprobe__failed {
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.iprobe__error {
  margin: 0;
  color: var(--vt-status-danger);
  font-size: var(--vt-type-body-m-size);
}

.iprobe__conflict {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}
</style>
