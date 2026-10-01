<script setup lang="ts">
import { VtButton, VtField, VtInput } from '@venture-co-group/ui'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useWizardStep } from '../../Composables/useWizardStep'
import type { IntegrationSetupDetail } from '../../Composables/integrationSetup'

const props = defineProps<{
  setup: IntegrationSetupDetail
}>()

const { t } = useI18n()

const clientId = ref(props.setup.customerRefPrefix ?? '')
const { errors, code, versionConflict, busy, submit, reload } = useWizardStep('client')

const onSubmit = (): void => {
  submit(`/admin/integrations/${props.setup.id}/client`, {
    expected_version: props.setup.version,
    client_id: clientId.value,
  })
}

const copied = ref(false)
const copyDevToken = async (): Promise<void> => {
  if (props.setup.devTokenSample === null) return

  await navigator.clipboard.writeText(props.setup.devTokenSample)
  copied.value = true
  window.setTimeout(() => {
    copied.value = false
  }, 2000)
}
</script>

<template>
  <div class="iclient">
    <template v-if="setup.serviceClientId === null">
      <h2 class="iclient__heading">{{ t('integrations.client.title') }}</h2>
      <p class="iclient__hint">{{ t('integrations.client.hint') }}</p>

      <VtField :label="t('integrations.client.clientId')" :hint="t('integrations.client.clientIdHint')" :error="errors.client_id" required>
        <VtInput v-model="clientId" :invalid="!!errors.client_id" />
      </VtField>

      <p v-if="versionConflict" class="iclient__conflict" role="alert">
        {{ t('integrations.versionConflict.message') }}
        <VtButton type="button" variant="subtle" size="sm" @click="reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
      </p>
      <p v-else-if="code" class="iclient__error" role="alert">{{ t(`integrations.client.errors.${code}`) }}</p>

      <VtButton type="button" :loading="busy" :disabled="busy || clientId.trim() === ''" @click="onSubmit">
        {{ t('integrations.client.submit') }}
      </VtButton>
    </template>

    <template v-else>
      <h2 class="iclient__heading">{{ t('integrations.client.pendingTitle') }}</h2>
      <p class="iclient__code">{{ setup.serviceClientId }}</p>
      <p class="iclient__status" :data-active="setup.completedAt !== null">
        {{ setup.completedAt !== null ? t('integrations.client.active') : t('integrations.client.pendingStatus') }}
      </p>

      <template v-if="setup.completedAt === null">
        <ol class="iclient__todo">
          <li>{{ t('integrations.client.todo1', { clientId: setup.serviceClientId }) }}</li>
          <li>{{ t('integrations.client.todo2', { prefix: setup.customerRefPrefix ?? '' }) }}</li>
          <li>{{ t('integrations.client.todo3') }}</li>
        </ol>

        <div v-if="setup.devTokenSample" class="iclient__devToken">
          <p class="iclient__devTokenTitle">{{ t('integrations.client.devTokenTitle') }}</p>
          <p class="iclient__meta">{{ t('integrations.client.devTokenHint') }}</p>
          <code class="iclient__devTokenValue">{{ setup.devTokenSample }}</code>
          <VtButton type="button" variant="subtle" size="sm" @click="copyDevToken">
            {{ copied ? t('integrations.client.devTokenCopied') : t('integrations.client.devTokenCopy') }}
          </VtButton>
          <p class="iclient__meta">{{ t('integrations.client.devTokenNote') }}</p>
        </div>
      </template>
    </template>
  </div>
</template>

<style scoped>
.iclient {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.iclient__heading {
  margin: 0;
  font-size: var(--vt-fs-body);
  font-weight: var(--vt-weight-semibold);
}

.iclient__hint,
.iclient__meta {
  margin: 0;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

.iclient__code {
  margin: 0;
  font-family: var(--vt-font-mono);
  font-size: var(--vt-fs-body);
}

.iclient__status {
  margin: 0;
  font-size: var(--vt-fs-caption);
  letter-spacing: var(--vt-tracking-wide);
  text-transform: uppercase;
  color: var(--vt-color-warning);
}

.iclient__status[data-active='true'] {
  color: var(--vt-color-success);
}

.iclient__todo {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding-inline-start: var(--vt-space-5);
  color: var(--vt-text);
  font-size: var(--vt-fs-body-sm);
}

.iclient__devToken {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface);
}

.iclient__devTokenTitle {
  margin: 0;
  font-weight: var(--vt-weight-semibold);
}

.iclient__devTokenValue {
  display: block;
  overflow-wrap: anywhere;
  font-family: var(--vt-font-mono);
  font-size: var(--vt-fs-body-sm);
}

.iclient__error {
  margin: 0;
  color: var(--vt-color-danger);
  font-size: var(--vt-fs-body-sm);
}

.iclient__conflict {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-color-warning);
  font-size: var(--vt-fs-body-sm);
}
</style>
