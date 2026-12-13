<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtButton, VtCard, VtCheckbox, VtDataTable, VtEmptyState, VtKeyValue, VtPageHeader, type VtDataColumn } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Variable = { name: string; type: 'string' | 'integer' | 'boolean'; nullable: boolean; example: string }
type Notification = {
  event: string
  audience: 'customer'
  // The ventMail template key ventPay sends — the template itself is ventMail's.
  template: string
  // Null when the stored template owns the subject (ventMail v1.6.3).
  subject: string | null
  enabled: boolean
  // Null when no ventMail editor base is configured: the link is disabled.
  templateUrl: string | null
  variables: Variable[]
  // What ventPay WOULD send: never a rendered email.
  preview: { template: string; subject: string | null; variables: Record<string, string | number | boolean | null> }
}

defineProps<{
  tenant: string | null
  notifications: Notification[]
  ventmailEnabled: boolean
  written: 'enabled' | 'disabled' | null
}>()

const { t } = useI18n()
const page = usePage()
const isOwner = computed(() => (page.props.identity as { isOwner?: boolean } | null)?.isOwner === true)

type Bag = Partial<Record<'enabled' | 'notification', string>>
const bags = computed(() => (page.props.errors ?? {}) as Record<string, Bag>)
const errorFor = (event: string): Bag => bags.value[`notification-${event}`] ?? {}

// One Idempotency-Key per intention, renewed only after a write went through.
const keys = reactive<Record<string, string>>({})
const busy = ref<string | null>(null)

const toggle = (n: Notification, enabled: boolean): void => {
  keys[n.event] ??= crypto.randomUUID()
  busy.value = n.event
  router.post(`/admin/customer-notifications/${n.event}`, { enabled }, {
    headers: { 'Idempotency-Key': keys[n.event] as string },
    errorBag: `notification-${n.event}`,
    preserveScroll: true,
    onSuccess: () => {
      keys[n.event] = crypto.randomUUID()
    },
    onFinish: () => {
      busy.value = null
    },
  })
}

const json = (value: unknown): string => JSON.stringify(value, null, 2)

const variableColumns = computed<VtDataColumn<Variable>[]>(() => [
  { key: 'name', label: t('customerNotifications.varName'), mono: true },
  { key: 'type', label: t('customerNotifications.varType'), mono: true },
  { key: 'example', label: t('customerNotifications.varExample'), mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.customerNotifications')" />

    <VtPageHeader :title="t('nav.customerNotifications')" :description="t('customerNotifications.intro')" />

    <VtBanner v-if="written" tone="success" role="status">{{ t(`customerNotifications.done.${written}`) }}</VtBanner>
    <VtBanner v-if="!ventmailEnabled" tone="warning" role="status">{{ t('customerNotifications.ventmailOff') }}</VtBanner>

    <VtEmptyState v-if="!tenant" :title="t('dashboard.pickTenant')" icon="mail" :heading-level="2" />

    <template v-else>
      <VtCard v-for="n in notifications" :key="n.event" :aria-labelledby="`not-${n.event}`">
        <template #header>
          <div class="not__head">
            <div class="not__cell">
              <h2 :id="`not-${n.event}`" class="not__heading not__code">{{ n.event }}</h2>
              <span class="not__meta">{{ t('customerNotifications.audience.customer') }}</span>
            </div>
            <VtBadge :tone="n.enabled ? 'success' : 'neutral'">{{ n.enabled ? t('customerNotifications.enabled') : t('customerNotifications.disabled') }}</VtBadge>
            <VtCheckbox
              :id="`not-toggle-${n.event}`"
              :model-value="n.enabled"
              :disabled="!isOwner || busy !== null"
              @update:model-value="(value: boolean) => toggle(n, value)"
            >
              {{ t('customerNotifications.send') }}
            </VtCheckbox>
          </div>
        </template>

        <p v-if="!isOwner" class="not__meta">{{ t('customerNotifications.ownerOnly') }}</p>
        <VtBanner v-if="errorFor(n.event).notification || errorFor(n.event).enabled" tone="danger" role="alert">
          {{ t('customerNotifications.refused') }}
        </VtBanner>

        <VtKeyValue :label="t('customerNotifications.templateKey')"><code class="not__code">{{ n.template }}</code></VtKeyValue>
        <VtKeyValue :label="t('customerNotifications.subject')" :value="n.subject ?? t('customerNotifications.subjectInTemplate')" />
        <VtKeyValue :label="t('customerNotifications.template')">
          <a v-if="n.templateUrl" class="not__link" :href="n.templateUrl" target="_blank" rel="noopener noreferrer">
            {{ t('customerNotifications.editInVentmail') }}
          </a>
          <VtButton v-else variant="ghost" size="sm" disabled :title="t('customerNotifications.noLinkHint')">
            {{ t('customerNotifications.editInVentmail') }}
          </VtButton>
        </VtKeyValue>
        <p v-if="!n.templateUrl" class="not__meta">{{ t('customerNotifications.noLinkHint') }}</p>

        <h3 class="not__subheading">{{ t('customerNotifications.variables') }}</h3>
        <VtDataTable
          :columns="variableColumns"
          :rows="n.variables"
          row-key="name"
          role="region"
          :aria-label="t('customerNotifications.variablesCaption', { event: n.event })"
        >
          <template #cell="{ row, column, value }">
            <template v-if="column.key === 'type'">{{ row.type }}{{ row.nullable ? '?' : '' }}</template>
            <template v-else>{{ value }}</template>
          </template>
        </VtDataTable>

        <h3 class="not__subheading">{{ t('customerNotifications.preview') }}</h3>
        <p class="not__meta">{{ t('customerNotifications.previewNote') }}</p>
        <pre class="not__json" tabindex="0" :aria-label="t('customerNotifications.preview')">{{ json(n.preview) }}</pre>
      </VtCard>

      <VtEmptyState v-if="!notifications.length" :title="t('customerNotifications.none')" icon="mail" :heading-level="2" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.not__head {
  display: flex;
  flex: 1;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--vt-space-4);
}

.not__cell {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.not__heading {
  margin: 0;
  font: var(--vt-type-heading-h3);
}

.not__subheading {
  margin: var(--vt-space-3) 0 0;
  font: var(--vt-type-body-s-medium);
}

.not__code {
  font: var(--vt-type-mono-s);
}

.not__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.not__link {
  color: var(--vt-accent);
}

.not__json {
  margin: 0;
  padding: var(--vt-space-3);
  overflow-x: auto;
  border: thin solid var(--vt-border-subtle);
  border-radius: var(--vt-radius-md);
  background: var(--vt-surface-2);
  font: var(--vt-type-mono-s);
}
</style>
