<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtButton, VtField, VtInput, VtKeyValue, VtTextarea } from '@venture-co-group/ui'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'

// ADR 0014 (M7.8b): the owner enters a connector key here. It is write-only —
// no key, no hash and no length ever comes back to this page; the screen shows
// whether one is set, when it was changed and by whom. The field is cleared as
// soon as the request is out, whatever the answer.
export type SecretStatus = { source: 'env' | 'kms'; set: boolean; setAt: string | null; setBy: string | null }

const props = defineProps<{
  kind: 'gateway' | 'invoicer'
  accountId: string
  // The key ring is usable. When it is not, the form is closed and says why.
  available: boolean
  status: SecretStatus | null
  // Offboarded tenants take no more changes.
  disabled: boolean
}>()

const { t } = useI18n()
const page = usePage()
const field = props.kind === 'gateway' ? 'api_key' : 'agent_key'
const secret = ref('')
const reason = ref('')
const busy = ref<'replace' | 'remove' | null>(null)
// ONE Idempotency-Key per intention: kept across a retry, renewed after a write went through.
const keys = { replace: crypto.randomUUID(), remove: crypto.randomUUID() }

type Bag = Partial<Record<'reason' | 'api_key' | 'agent_key' | 'connector', string>>
const errors = computed<Bag>(() => ((page.props.errors ?? {}) as Record<string, Bag>)[`${props.kind}-${props.accountId}`] ?? {})
const refusal = computed<string | null>(() => errors.value.connector ?? null)

const submit = (action: 'replace' | 'remove'): void => {
  busy.value = action
  const body: Record<string, string> = { reason: reason.value }
  if (action === 'replace') {
    body[field] = secret.value
  }
  // The key leaves the field at once: nothing of it stays in the page's state.
  secret.value = ''
  router.post(`/admin/connectors/${props.kind}s/${props.accountId}/${action === 'replace' ? 'secret' : 'secret/remove'}`, body, {
    headers: { 'Idempotency-Key': keys[action] },
    errorBag: `${props.kind}-${props.accountId}`,
    preserveScroll: true,
    onSuccess: () => {
      keys[action] = crypto.randomUUID()
      reason.value = ''
    },
    onFinish: () => {
      busy.value = null
    },
  })
}
</script>

<template>
  <section class="secret" :aria-label="t('connectors.secret.title')">
    <h3 class="secret__title">{{ t('connectors.secret.title') }}</h3>
    <div class="secret__facts">
      <VtKeyValue :label="t('connectors.secret.state')">
        <VtBadge :tone="status?.set ? 'success' : 'neutral'">{{ status?.set ? t('connectors.secret.set') : t('connectors.secret.notSet') }}</VtBadge>
      </VtKeyValue>
      <VtKeyValue :label="t('connectors.credentials')">{{ t(`connectors.source.${status?.source ?? 'env'}`) }}</VtKeyValue>
      <VtKeyValue v-if="status?.setAt" :label="t('connectors.secret.changed')">{{ t('connectors.secret.changedBy', { date: status.setAt, actor: status.setBy ?? '—' }) }}</VtKeyValue>
    </div>

    <VtBanner v-if="!available" tone="warning" role="status">{{ t('connectors.secret.unavailable') }}</VtBanner>

    <form v-else-if="!disabled" class="secret__form" autocomplete="off" @submit.prevent="submit('replace')">
      <VtField :label="t(`connectors.secret.field.${kind}`)" :hint="t('connectors.secret.hint')" :error="errors[field]" required>
        <VtInput v-model="secret" type="password" autocomplete="off" spellcheck="false" :invalid="!!errors[field]" />
      </VtField>
      <VtField :label="t('connectors.reason')" :hint="t('connectors.reasonHint')" :error="errors.reason" required>
        <VtTextarea v-model="reason" :rows="2" :invalid="!!errors.reason" />
      </VtField>
      <p v-if="refusal" class="secret__warn" role="alert">{{ t(`connectors.secret.refusal.${refusal}`) }}</p>
      <div class="secret__actions">
        <VtButton type="submit" variant="secondary" :loading="busy === 'replace'" :disabled="busy !== null || secret === ''">
          {{ status?.set ? t('connectors.secret.replace') : t('connectors.secret.save') }}
        </VtButton>
        <VtButton v-if="status?.source === 'kms'" type="button" variant="danger" :loading="busy === 'remove'" :disabled="busy !== null" @click="submit('remove')">
          {{ t('connectors.secret.remove') }}
        </VtButton>
      </div>
    </form>
  </section>
</template>

<style scoped>
.secret {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  padding-block-start: var(--vt-space-3);
  border-block-start: thin solid var(--vt-border-subtle);
}

.secret__title {
  font: var(--vt-type-body-m);
  color: var(--vt-text-primary);
}

.secret__facts,
.secret__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
}

.secret__actions {
  display: flex;
  gap: var(--vt-space-2);
}

.secret__warn {
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s);
}
</style>
