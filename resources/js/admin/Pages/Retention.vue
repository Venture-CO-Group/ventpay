<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import {
  VtBadge,
  VtButton,
  VtCard,
  VtDataTable,
  VtEmptyState,
  VtField,
  VtPageHeader,
  VtSelect,
  type VtDataColumn,
  type VtSelectOption,
} from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

// M7.5 (ADR 0009): the tenant's save offers and the cancellation statistics.
// Every figure arrives formatted from the backend — the acceptance rate too;
// this screen does no arithmetic. The customer's own words never reach it.
type Offer = { id: string; coupon: string | null; plan: string | null; active: boolean; createdAt: string }
type Coupon = { id: string; code: string; discount: string | null }
type Plan = { id: string; name: string }
type Reason = { code: string; count: number }
type Month = {
  month: string
  plan: string | null
  cancelled: number
  offered: number
  accepted: number
  abandoned: number
  // Accepted on an app's own screen: ventPay never sees that offer shown,
  // so it stays out of the rate.
  acceptedViaApi: number
  acceptanceRate: string | null
}

const props = defineProps<{
  tenant: string | null
  offers: Offer[]
  coupons: Coupon[]
  plans: Plan[]
  reasons: Reason[]
  months: Month[]
}>()

const { t } = useI18n()
const page = usePage()
const errors = computed(() => ((page.props.errors ?? {}) as Record<string, Record<string, string>>).retention ?? {})

const form = reactive({ coupon: '', plan: '' })
const key = ref(crypto.randomUUID())
const busy = ref(false)

const couponOptions = computed<VtSelectOption[]>(() => [
  { value: '', label: t('retention.chooseCoupon') },
  ...props.coupons.map((c) => ({ value: c.id, label: c.discount ? `${c.code} · ${c.discount}` : c.code })),
])
const planOptions = computed<VtSelectOption[]>(() => [
  { value: '', label: t('retention.everyPlan') },
  ...props.plans.map((p) => ({ value: p.id, label: p.name })),
])

const save = (): void => {
  if (form.coupon === '') return
  busy.value = true
  router.post(
    '/admin/retention/offers',
    { coupon_id: form.coupon, plan_id: form.plan === '' ? null : form.plan },
    {
      headers: { 'Idempotency-Key': key.value },
      errorBag: 'retention',
      preserveScroll: true,
      onSuccess: () => {
        if (Object.keys(errors.value).length === 0) {
          key.value = crypto.randomUUID()
          form.coupon = ''
          form.plan = ''
        }
      },
      onFinish: () => {
        busy.value = false
      },
    },
  )
}

const deactivate = (id: string): void => {
  busy.value = true
  router.post(`/admin/retention/offers/${id}/deactivate`, {}, {
    headers: { 'Idempotency-Key': crypto.randomUUID() },
    preserveScroll: true,
    onFinish: () => {
      busy.value = false
    },
  })
}

type ReasonRow = { key: string; reason: string; count: number }
const reasonColumns = computed<VtDataColumn<ReasonRow>[]>(() => [
  { key: 'reason', label: t('retention.reason') },
  { key: 'count', label: t('retention.count'), align: 'right', mono: true },
])
const reasonRows = computed<ReasonRow[]>(() =>
  props.reasons.map((r) => ({ key: r.code, reason: t(`cancellationReason.${r.code}`), count: r.count })),
)

type MonthRow = Month & { key: string; planLabel: string; rate: string }
const monthColumns = computed<VtDataColumn<MonthRow>[]>(() => [
  { key: 'month', label: t('retention.month'), mono: true },
  { key: 'planLabel', label: t('retention.plan') },
  { key: 'cancelled', label: t('retention.cancelled'), align: 'right', mono: true },
  { key: 'offered', label: t('retention.offered'), align: 'right', mono: true },
  { key: 'accepted', label: t('retention.accepted'), align: 'right', mono: true },
  { key: 'rate', label: t('retention.rate'), align: 'right', mono: true },
  { key: 'abandoned', label: t('retention.abandoned'), align: 'right', mono: true },
  { key: 'acceptedViaApi', label: t('retention.acceptedViaApi'), align: 'right', mono: true },
])
const monthRows = computed<MonthRow[]>(() =>
  props.months.map((m) => ({
    ...m,
    key: `${m.month}-${m.plan ?? ''}`,
    planLabel: m.plan ?? '—',
    rate: m.acceptanceRate ?? '—',
  })),
)
</script>

<template>
  <AdminLayout>
    <Head :title="t('retention.title')" />

    <VtPageHeader :title="t('retention.title')" :description="t('retention.lede')" />

    <VtEmptyState v-if="!tenant" :heading-level="2" icon="building" :title="t('dashboard.pickTenant')" />

    <template v-else>
      <VtCard class="ret__panel" :aria-label="t('retention.offers')">
        <h2 class="ret__heading">{{ t('retention.offers') }}</h2>
        <p class="ret__meta">{{ t('retention.rules') }}</p>

        <ul v-if="offers.length" class="ret__list">
          <li v-for="offer in offers" :key="offer.id" class="ret__item">
            <span class="ret__code">{{ offer.coupon ?? '—' }}</span>
            <span class="ret__meta">{{ offer.plan ?? t('retention.everyPlan') }} · {{ offer.createdAt }}</span>
            <VtBadge :tone="offer.active ? 'success' : 'neutral'">{{ offer.active ? t('catalog.active') : t('catalog.inactive') }}</VtBadge>
            <VtButton v-if="offer.active" variant="secondary" size="sm" :disabled="busy" @click="deactivate(offer.id)">{{ t('retention.deactivate') }}</VtButton>
          </li>
        </ul>
        <p v-else class="ret__meta">{{ t('retention.noOffers') }}</p>

        <form class="ret__form" @submit.prevent="save">
          <VtField :label="t('retention.coupon')" :error="errors.coupon_id" required>
            <VtSelect v-model="form.coupon" :options="couponOptions" />
          </VtField>
          <VtField :label="t('retention.plan')" :hint="t('retention.planHint')" :error="errors.plan_id">
            <VtSelect v-model="form.plan" :options="planOptions" />
          </VtField>
          <VtButton type="submit" :loading="busy" :disabled="busy || form.coupon === ''">{{ t('retention.save') }}</VtButton>
        </form>
      </VtCard>

      <VtCard class="ret__panel" :aria-label="t('retention.reasons')">
        <h2 class="ret__heading">{{ t('retention.reasons') }}</h2>
        <VtDataTable :columns="reasonColumns" :rows="reasonRows" row-key="key" :caption="t('retention.reasons')" />
      </VtCard>

      <VtCard class="ret__panel" :aria-label="t('retention.byMonth')">
        <h2 class="ret__heading">{{ t('retention.byMonth') }}</h2>
        <VtEmptyState v-if="!months.length" :heading-level="3" icon="chart" :title="t('retention.noData')" />
        <VtDataTable v-else :columns="monthColumns" :rows="monthRows" row-key="key" :caption="t('retention.byMonth')" />
      </VtCard>
    </template>
  </AdminLayout>
</template>

<style scoped>
.ret__panel {
  margin-block-end: var(--vt-space-4);
}

.ret__panel :deep(.vt-card__body) {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.ret__heading {
  margin: 0;
  font-size: var(--vt-type-body-m-size);
  font-weight: var(--vt-weight-semibold);
}

.ret__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.ret__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.ret__item {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: center;
}

.ret__code {
  font-family: var(--vt-font-mono);
}

.ret__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}
</style>
