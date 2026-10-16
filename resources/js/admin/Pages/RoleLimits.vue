<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtGlassPanel, VtInput } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Limit = { role: string; perTransactionMinor: number; dailyMinor: number; configured: boolean }

// UI v2 U9 (ADR 0005): the owner's per-role limits. Whole forints (HUF has no
// minor part), so what is shown is what is sent. A role with no row shows 0 and
// says so — which is exactly what it enforces. The owner has no limit.
const props = defineProps<{
  tenant: string | null
  currency: string
  thresholdMinor: number
  defaultPerTransactionMinor: number
  defaultDailyMinor: number
  limits: Limit[]
}>()

const { t } = useI18n()
const page = usePage()

type Bag = Partial<Record<'per_transaction_limit_minor' | 'daily_limit_minor', string>>
const errors = computed(() => (page.props.errors ?? {}) as Record<string, Bag>)

// One form state and one Idempotency-Key per role, the key renewed only after a
// write went through.
const form = reactive<Record<string, { perTransaction: string; daily: string }>>(
  Object.fromEntries(
    props.limits.map((l) => [
      l.role,
      l.configured
        ? { perTransaction: String(l.perTransactionMinor), daily: String(l.dailyMinor) }
        : // Offered, not enforced: nothing is allowed until the owner saves.
          { perTransaction: String(props.defaultPerTransactionMinor), daily: String(props.defaultDailyMinor) },
    ]),
  ),
)
const keys = reactive<Record<string, string>>({})
const busy = ref<string | null>(null)
const invalid = ref<string | null>(null)

const save = (role: string): void => {
  const row = form[role]
  if (!row) return
  invalid.value = null
  if (!/^\d{1,12}$/.test(row.perTransaction.trim()) || !/^\d{1,12}$/.test(row.daily.trim())) {
    invalid.value = role
    return
  }
  keys[role] ??= crypto.randomUUID()
  busy.value = role
  router.post(
    `/admin/settings/role-limits/${role}`,
    { per_transaction_limit_minor: Number.parseInt(row.perTransaction, 10), daily_limit_minor: Number.parseInt(row.daily, 10) },
    {
      headers: { 'Idempotency-Key': keys[role] as string },
      errorBag: 'limits',
      preserveScroll: true,
      onSuccess: () => {
        if (Object.keys(errors.value.limits ?? {}).length === 0) keys[role] = crypto.randomUUID()
      },
      onFinish: () => {
        busy.value = null
      },
    },
  )
}
</script>

<template>
  <AdminLayout>
    <Head :title="t('roleLimits.title')" />

    <h1 class="rl__title">{{ t('roleLimits.title') }}</h1>
    <p class="rl__meta">{{ t('roleLimits.intro', { currency }) }}</p>
    <p class="rl__meta">{{ t('roleLimits.ownerNote', { threshold: thresholdMinor }) }}</p>

    <VtGlassPanel v-for="limit in limits" :key="limit.role" as="section" class="rl__panel" :aria-label="t(`roleLimits.roles.${limit.role}`)">
      <h2 class="rl__heading">
        {{ t(`roleLimits.roles.${limit.role}`) }}
        <span v-if="!limit.configured" class="rl__unset">{{ t('roleLimits.notConfigured') }}</span>
      </h2>
      <form v-if="form[limit.role]" class="rl__form" @submit.prevent="save(limit.role)">
        <VtField :label="t('roleLimits.perTransaction', { currency })" :error="errors.limits?.per_transaction_limit_minor" required>
          <VtInput v-model="form[limit.role]!.perTransaction" type="text" :invalid="invalid === limit.role" />
        </VtField>
        <VtField :label="t('roleLimits.daily', { currency })" :hint="t('roleLimits.dailyHint')" :error="errors.limits?.daily_limit_minor" required>
          <VtInput v-model="form[limit.role]!.daily" type="text" :invalid="invalid === limit.role" />
        </VtField>
        <p v-if="invalid === limit.role" class="rl__refused" role="alert">{{ t('roleLimits.invalid') }}</p>
        <VtButton type="submit" :loading="busy === limit.role" :disabled="busy !== null">{{ t('roleLimits.save') }}</VtButton>
      </form>
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.rl__title {
  margin: 0 0 var(--vt-space-3);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.rl__meta {
  margin: 0 0 var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.rl__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.rl__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.rl__unset {
  margin-inline-start: var(--vt-space-2);
  color: var(--vt-status-warning);
  font-size: var(--vt-type-caption-size);
  font-weight: var(--vt-weight-regular);
}

.rl__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.rl__refused {
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}
</style>
