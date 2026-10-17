<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtGlassPanel, VtInput } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import type { IntegrationSetupSummary } from '../Composables/integrationSetup'

defineProps<{
  tenant: string | null
  setups: IntegrationSetupSummary[]
  // HUMAN-QUEUE #80 review (PR #100), SHOULD #3: disables the "start" form.
  tenantOffboarded: boolean
}>()

const { t } = useI18n()
const page = usePage()

// `tenant_offboarded` is the ONE central guard's own field
// (`RequireActiveTenant`), never written by this form — a fallback for a
// stale page, since the prop above already disables the form before this
// could ever be reached.
type Bag = Partial<Record<'app_name' | 'customer_ref_prefix' | 'start' | 'tenant_offboarded', string>>
const errors = computed<Bag>(() => (page.props.errors as Record<string, Bag> | undefined)?.start ?? {})

const form = reactive({ appName: '', customerRefPrefix: '' })
const newKey = (): string => crypto.randomUUID()
const key = ref(newKey())
const busy = ref(false)

const submit = (): void => {
  busy.value = true
  router.post('/admin/integrations', { app_name: form.appName, customer_ref_prefix: form.customerRefPrefix }, {
    headers: { 'Idempotency-Key': key.value },
    errorBag: 'start',
    preserveScroll: true,
    onFinish: () => {
      busy.value = false
    },
    onError: () => {
      // A refused start keeps the key: the same intention, corrected and
      // resubmitted, must not look like a second attempt to the server.
    },
  })
}
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.integrations')" />

    <h1 class="iwiz__title">{{ t('nav.integrations') }}</h1>

    <p v-if="!tenant" class="iwiz__meta">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <VtGlassPanel as="section" class="iwiz__panel" :aria-label="t('integrations.start.title')">
        <h2 class="iwiz__heading">{{ t('integrations.start.title') }}</h2>
        <p class="iwiz__meta">{{ t('integrations.start.hint') }}</p>

        <!--
          HUMAN-QUEUE #80 review (PR #100), SHOULD #3: the prop disables
          this form before its own `X-Inertia` request ever goes out; the
          same text also answers a `tenant_offboarded` error in the
          `start` bag, the fallback for a stale page.
        -->
        <p v-if="tenantOffboarded || errors.tenant_offboarded" class="iwiz__error" role="status">
          {{ t('integrations.tenantOffboarded') }}
        </p>

        <form class="iwiz__form" @submit.prevent="submit">
          <VtField :label="t('integrations.start.appName')" :hint="t('integrations.start.appNameHint')" :error="errors.app_name" required>
            <VtInput v-model="form.appName" :invalid="!!errors.app_name" :disabled="tenantOffboarded" />
          </VtField>
          <VtField
            :label="t('integrations.start.prefix')"
            :hint="t('integrations.start.prefixHint')"
            :error="errors.customer_ref_prefix"
            required
          >
            <VtInput v-model="form.customerRefPrefix" :invalid="!!errors.customer_ref_prefix" :disabled="tenantOffboarded" />
          </VtField>
          <p v-if="errors.start" class="iwiz__error" role="alert">{{ t(`integrations.start.errors.${errors.start}`) }}</p>
          <VtButton type="submit" :loading="busy" :disabled="busy || tenantOffboarded">{{ t('integrations.start.submit') }}</VtButton>
        </form>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="iwiz__panel" :aria-label="t('integrations.list.title')">
        <h2 class="iwiz__heading">{{ t('integrations.list.title') }}</h2>
        <p v-if="!setups.length" class="iwiz__meta">{{ t('integrations.list.empty') }}</p>
        <ul v-else class="iwiz__list">
          <li v-for="setup in setups" :key="setup.id">
            <Link :href="`/admin/integrations/${setup.id}`" class="iwiz__row">
              <div class="iwiz__cell">
                <span class="iwiz__name">{{ setup.appName ?? t('integrations.list.unnamed') }}</span>
                <span class="iwiz__meta iwiz__code">{{ setup.customerRefPrefix ?? '—' }}</span>
              </div>
              <span class="iwiz__state" :data-state="setup.state">{{ t(`integrations.state.${setup.state}`) }}</span>
              <span class="iwiz__meta">
                {{ t('integrations.list.created') }}
                <time :datetime="setup.createdAt">{{ setup.createdAt }}</time>
              </span>
            </Link>
          </li>
        </ul>
      </VtGlassPanel>
    </template>
  </AdminLayout>
</template>

<style scoped>
.iwiz__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.iwiz__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.iwiz__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.iwiz__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  /* One spacing step alone was far narrower than the text and button it holds. */
  inline-size: 100%;
  max-inline-size: calc(calc(var(--vt-space-8) * 4) * 4);
}

.iwiz__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.iwiz__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: center;
  padding: var(--vt-space-3);
  border-radius: var(--vt-radius-md);
  color: var(--vt-text-primary);
  text-decoration: none;
}

.iwiz__row:hover {
  background: var(--vt-surface-1);
}

.iwiz__cell {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.iwiz__name {
  font-weight: var(--vt-weight-semibold);
}

.iwiz__code {
  font-family: var(--vt-font-mono);
}

.iwiz__state {
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
  color: var(--vt-text-tertiary);
}

.iwiz__state[data-state='completed'] { color: var(--vt-status-success); }
.iwiz__state[data-state='abandoned'] { color: var(--vt-text-secondary); }
.iwiz__state[data-state='awaiting_ventsso'] { color: var(--vt-status-warning); }

.iwiz__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.iwiz__error {
  margin: 0;
  color: var(--vt-status-danger);
  font-size: var(--vt-type-body-m-size);
}

@media (max-width: 48rem) {
  .iwiz__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
