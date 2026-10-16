<script setup lang="ts">
import { VtButton, VtField, VtInput, VtTextarea } from '@venture-co-group/ui'
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useWizardStep } from '../../Composables/useWizardStep'
import type { IntegrationSetupDetail } from '../../Composables/integrationSetup'

const props = defineProps<{
  setup: IntegrationSetupDetail
}>()

const { t } = useI18n()

const url = ref('')
const description = ref('')
// TODO @venture-co-group/ui: tag/multi-value input — the same stand-in
// `ScopesStep.vue`'s plan allow-list uses, for the same reason (reported,
// not built as a silent parallel — CLAUDE.md §11).
const events = ref<string[]>([])
const newEvent = ref('')

const addEvent = (): void => {
  const value = newEvent.value.trim()

  if (value !== '' && !events.value.includes(value)) {
    events.value.push(value)
  }

  newEvent.value = ''
}
const removeEvent = (name: string): void => {
  events.value = events.value.filter((e) => e !== name)
}

const { errors, code, versionConflict, busy, submit, reload } = useWizardStep('endpoint')

const onSubmit = (): void => {
  submit(`/admin/integrations/${props.setup.id}/endpoint`, {
    expected_version: props.setup.version,
    url: url.value,
    event_names: events.value,
    description: description.value.trim() === '' ? null : description.value,
  })
}
</script>

<template>
  <div class="iendpoint">
    <h2 class="iendpoint__heading">{{ t('integrations.endpoint.title') }}</h2>
    <p class="iendpoint__hint">{{ t('integrations.endpoint.hint') }}</p>
    <p class="iendpoint__meta">{{ t('integrations.endpoint.prefixNote', { prefix: setup.customerRefPrefix ?? '' }) }}</p>

    <VtField :label="t('integrations.endpoint.url')" :hint="t('integrations.endpoint.urlHint')" :error="errors.url" required>
      <VtInput v-model="url" type="url" :invalid="!!errors.url" />
    </VtField>

    <VtField :label="t('integrations.endpoint.events')" :hint="t('integrations.endpoint.eventsHint')" :error="errors.event_names">
      <div class="iendpoint__eventAdd">
        <VtInput v-model="newEvent" :placeholder="t('integrations.endpoint.eventPlaceholder')" @keydown.enter.prevent="addEvent" />
        <VtButton type="button" variant="ghost" size="sm" @click="addEvent">{{ t('integrations.endpoint.addEvent') }}</VtButton>
      </div>
    </VtField>
    <ul v-if="events.length" class="iendpoint__eventList">
      <li v-for="name in events" :key="name" class="iendpoint__eventItem">
        <span class="iendpoint__code">{{ name }}</span>
        <VtButton type="button" variant="ghost" size="sm" @click="removeEvent(name)">{{ t('integrations.endpoint.removeEvent') }}</VtButton>
      </li>
    </ul>

    <VtField :label="t('integrations.endpoint.description')" :hint="t('integrations.endpoint.descriptionHint')" :error="errors.description">
      <VtTextarea v-model="description" :rows="2" :invalid="!!errors.description" />
    </VtField>

    <p v-if="versionConflict" class="iendpoint__conflict" role="alert">
      {{ t('integrations.versionConflict.message') }}
      <VtButton type="button" variant="ghost" size="sm" @click="reload">{{ t('integrations.versionConflict.reload') }}</VtButton>
    </p>
    <p v-else-if="code" class="iendpoint__error" role="alert">{{ t(`integrations.endpoint.errors.${code}`) }}</p>

    <VtButton type="button" :loading="busy" :disabled="busy || url.trim() === '' || events.length === 0" @click="onSubmit">
      {{ t('integrations.endpoint.submit') }}
    </VtButton>
  </div>
</template>

<style scoped>
.iendpoint {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.iendpoint__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.iendpoint__hint,
.iendpoint__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iendpoint__eventAdd {
  display: flex;
  gap: var(--vt-space-2);
}

.iendpoint__eventList {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}

.iendpoint__eventItem {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-2);
}

.iendpoint__code {
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-body-m-size);
}

.iendpoint__error {
  margin: 0;
  color: var(--vt-status-danger);
  font-size: var(--vt-type-body-m-size);
}

.iendpoint__conflict {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}
</style>
