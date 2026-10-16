<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtBadge, VtCheckbox, VtButton, VtGlassPanel } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Variable = { name: string; type: 'string' | 'integer' | 'boolean'; nullable: boolean; example: string }
type Notification = {
  event: string
  audience: 'customer'
  // The ventMail template key ventPay sends — the template itself is ventMail's.
  template: string
  subject: string
  enabled: boolean
  // Null when no ventMail editor base is configured: the link is disabled.
  templateUrl: string | null
  variables: Variable[]
  // What ventPay WOULD send: never a rendered email.
  preview: { template: string; subject: string; variables: Record<string, string | number | boolean | null> }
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
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.customerNotifications')" />

    <h1 class="not__title">{{ t('nav.customerNotifications') }}</h1>
    <p class="not__meta">{{ t('customerNotifications.intro') }}</p>

    <p v-if="written" class="not__done" role="status">{{ t(`customerNotifications.done.${written}`) }}</p>
    <p v-if="!ventmailEnabled" class="not__meta" role="status">{{ t('customerNotifications.ventmailOff') }}</p>

    <p v-if="!tenant" class="not__meta">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <VtGlassPanel
        v-for="n in notifications"
        :key="n.event"
        as="section"
        class="not__panel"
        :aria-labelledby="`not-${n.event}`"
      >
        <header class="not__head">
          <div class="not__cell">
            <h2 :id="`not-${n.event}`" class="not__heading not__code">{{ n.event }}</h2>
            <span class="not__meta">{{ t('customerNotifications.audience.customer') }}</span>
          </div>
          <VtBadge>{{ n.enabled ? t('customerNotifications.enabled') : t('customerNotifications.disabled') }}</VtBadge>
          <VtCheckbox
            :id="`not-toggle-${n.event}`"
            :model-value="n.enabled"
            :disabled="!isOwner || busy !== null"
            @update:model-value="(value: boolean) => toggle(n, value)"
          >
            {{ t('customerNotifications.send') }}
          </VtCheckbox>
        </header>
        <p v-if="!isOwner" class="not__meta">{{ t('customerNotifications.ownerOnly') }}</p>
        <p v-if="errorFor(n.event).notification || errorFor(n.event).enabled" class="not__warn" role="alert">
          {{ t('customerNotifications.refused') }}
        </p>

        <dl class="not__facts">
          <div class="not__cell">
            <dt class="not__meta">{{ t('customerNotifications.templateKey') }}</dt>
            <dd class="not__code">{{ n.template }}</dd>
          </div>
          <div class="not__cell">
            <dt class="not__meta">{{ t('customerNotifications.subject') }}</dt>
            <dd>{{ n.subject }}</dd>
          </div>
          <div class="not__cell">
            <dt class="not__meta">{{ t('customerNotifications.template') }}</dt>
            <dd>
              <!-- TODO ventMail: the editor's address comes from VENTMAIL_TEMPLATES_URL once ventMail publishes it. -->
              <a v-if="n.templateUrl" class="not__link" :href="n.templateUrl" target="_blank" rel="noopener noreferrer">
                {{ t('customerNotifications.editInVentmail') }}
              </a>
              <VtButton v-else variant="ghost" disabled :title="t('customerNotifications.noLinkHint')">
                {{ t('customerNotifications.editInVentmail') }}
              </VtButton>
              <span v-if="!n.templateUrl" class="not__meta"> {{ t('customerNotifications.noLinkHint') }}</span>
            </dd>
          </div>
        </dl>

        <h3 class="not__heading">{{ t('customerNotifications.variables') }}</h3>
        <table class="not__table" :aria-label="t('customerNotifications.variablesCaption', { event: n.event })">
          <thead>
            <tr>
              <th scope="col">{{ t('customerNotifications.varName') }}</th>
              <th scope="col">{{ t('customerNotifications.varType') }}</th>
              <th scope="col">{{ t('customerNotifications.varExample') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="v in n.variables" :key="v.name">
              <td class="not__code">{{ v.name }}</td>
              <td class="not__code">{{ v.type }}{{ v.nullable ? '?' : '' }}</td>
              <td class="not__code">{{ v.example }}</td>
            </tr>
          </tbody>
        </table>

        <h3 class="not__heading">{{ t('customerNotifications.preview') }}</h3>
        <p class="not__meta">{{ t('customerNotifications.previewNote') }}</p>
        <pre class="not__json" tabindex="0" :aria-label="t('customerNotifications.preview')">{{ json(n.preview) }}</pre>
      </VtGlassPanel>

      <p v-if="!notifications.length" class="not__meta">{{ t('customerNotifications.none') }}</p>
    </template>
  </AdminLayout>
</template>

<style scoped>
.not__title {
  margin: 0 0 var(--vt-space-2);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.not__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.not__head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-4);
  align-items: center;
  justify-content: space-between;
}

.not__facts {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(calc(var(--vt-space-8) * 4), 1fr));
  gap: var(--vt-space-4);
  margin: 0;
}

.not__facts dd {
  margin: 0;
}

.not__cell {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.not__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.not__code {
  font-family: var(--vt-font-mono);
}

.not__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.not__done {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-status-success);
}

.not__warn {
  margin: 0;
  color: var(--vt-status-warning);
  font-size: var(--vt-type-body-m-size);
}

.not__link {
  color: var(--vt-accent);
}

.not__link:focus-visible {
  outline: thin solid var(--vt-accent);
  outline-offset: var(--vt-space-1);
}

.not__table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--vt-type-body-m-size);
}

.not__table th,
.not__table td {
  padding: var(--vt-space-2);
  text-align: start;
  border-block-end: thin solid var(--vt-border);
}

.not__json {
  margin: 0;
  padding: var(--vt-space-3);
  overflow-x: auto;
  font-family: var(--vt-font-mono);
  font-size: var(--vt-type-body-m-size);
  border: thin solid var(--vt-border);
  border-radius: var(--vt-radius-md);
}

</style>
