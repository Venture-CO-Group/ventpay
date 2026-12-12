<script setup lang="ts">
// A row's side drawer (U5): `?open=<id>` holds it, so it deep-links. The
// server sends structure — fields, a timeline of event kinds — and the words
// are ours, in the viewer's language. Money arrives formatted; nothing here
// computes an amount. Metadata is shown read-only: none of these resources
// has a metadata store yet (the server says `metadataEditable: false`).
import { Link } from '@inertiajs/vue3'
import { VtButton, VtDrawer, VtEmptyState, VtKeyValue, VtMetadataEditor, VtTimeline, type VtTimelineEvent, type VtTimelineTone } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { DrawerData, DrawerEvent, DrawerField, ListKind } from '../../Composables/lists'

const props = defineProps<{
  kind: ListKind
  /** The id in `?open=`, or null. */
  open: string | null
  /** What the server found for it — null for an id that is not here. */
  drawer: DrawerData | null
}>()

const emit = defineEmits<{ close: [] }>()

const { t, te, locale } = useI18n()

// Which dictionary names a state, per kind of record / event.
const FIELD_STATE: Partial<Record<ListKind, string>> = {
  subscriptions: 'state',
  payments: 'paymentState',
  documents: 'documentStatus',
  dunning: 'dunningState',
  merchants: 'merchantStatus',
  merchant_payments: 'merchantPaymentStatus',
}

const EVENT_STATE: Record<string, string> = {
  'subscription.state': 'state',
  'payment.attempt': 'paymentState',
  'payment.refund': 'paymentState',
  'payment.dispute': 'disputeState',
  'dunning.attempt': 'dunningOutcome',
  'dunning.ended': 'dunningState',
  'merchant_payment.refund': 'merchantRefundStatus',
}

const DETAIL: Partial<Record<ListKind, string>> = {
  customers: '/admin/customers/',
  payments: '/admin/payments/',
  documents: '/admin/documents/',
  dunning: '/admin/dunning/',
  tokens: '/admin/tokens/',
  merchants: '/admin/merchants/',
  merchant_payments: '/admin/merchant-payments/',
}

const DANGER = new Set(['failed', 'past_due', 'unpaid', 'exhausted', 'lost', 'needs_response', 'warning_needs_response', 'canceled', 'void', 'uncollectible'])
const GOOD = new Set(['succeeded', 'active', 'paid', 'won', 'recovered', 'trialing'])

const isOpen = computed(() => props.open !== null)
const detailHref = computed(() => (props.open !== null && DETAIL[props.kind] ? `${DETAIL[props.kind]}${props.open}` : null))

function label(namespace: string | undefined, value: string): string {
  return namespace !== undefined && te(`${namespace}.${value}`) ? t(`${namespace}.${value}`) : value
}

function fieldValue(field: DrawerField): string {
  const value = field.value

  if (value === null || value === '') return t('drawer.none')

  switch (field.as) {
    case 'state':
      return label(FIELD_STATE[props.kind], String(value))
    case 'bool':
      return value === true ? t('drawer.yes') : t('drawer.no')
    case 'datetime':
      return new Date(String(value)).toLocaleString(locale.value)
    case 'interval':
      return t(`interval.${field.unit ?? 'month'}`, Number(value))
    case 'number':
      return Number(value).toLocaleString(locale.value)
    default:
      return String(value)
  }
}

function tone(state: string | null): VtTimelineTone {
  if (state === null) return 'neutral'
  if (DANGER.has(state)) return 'danger'
  if (GOOD.has(state)) return 'success'
  return 'neutral'
}

function toEvent(event: DrawerEvent): VtTimelineEvent {
  const key = event.kind.replace(/\./g, '_')
  const state = event.state === null ? '' : label(EVENT_STATE[event.kind], event.state)
  // The same title for a kind the dictionary does not know yet, rather than a key on screen.
  const title = te(`drawer.event.${key}`)
    ? t(`drawer.event.${key}`, { state, amount: event.amount ?? '' })
    : t('drawer.event.generic')

  return {
    id: event.id,
    time: new Date(event.at).toLocaleString(locale.value, { dateStyle: 'short', timeStyle: 'short' }),
    datetime: event.at,
    title,
    description: event.code ? t('drawer.code', { code: event.code }) : undefined,
    tone: tone(event.state),
  }
}

const events = computed<VtTimelineEvent[]>(() => (props.drawer?.timeline ?? []).map(toEvent))

const metadataLabels = computed(() => ({
  key: t('drawer.metadataKey'),
  value: t('drawer.metadataValue'),
  empty: t('drawer.metadataEmpty'),
}))
</script>

<template>
  <VtDrawer
    :open="isOpen"
    :title="t(`drawer.title.${kind}`)"
    :close-label="t('drawer.close')"
    side="right"
    @update:open="(value: boolean) => !value && emit('close')"
    @close="emit('close')"
  >
    <VtEmptyState v-if="drawer === null" :title="t('drawer.notFound')" icon="search" role="status" />

    <template v-else>
      <div class="drw__fields">
        <VtKeyValue v-for="field in drawer.fields" :key="field.key" :label="t(`drawer.field.${field.key}`)">
          <span :class="{ 'drw__mono': field.as === 'money' || field.as === 'number' }">{{ fieldValue(field) }}</span>
        </VtKeyValue>
      </div>

      <section class="drw__section" :aria-label="t('drawer.timeline')">
        <h3 class="drw__heading">{{ t('drawer.timeline') }}</h3>
        <VtTimeline :events="events" :label="t('drawer.timeline')" />
      </section>

      <section class="drw__section" :aria-label="t('drawer.metadata')">
        <h3 class="drw__heading">{{ t('drawer.metadata') }}</h3>
        <VtMetadataEditor :model-value="drawer.metadata" :label="t('drawer.metadata')" :labels="metadataLabels" readonly />
        <p v-if="!drawer.metadataEditable" class="drw__note">{{ t('drawer.metadataReadOnly') }}</p>
      </section>
    </template>

    <template #footer>
      <VtButton v-if="detailHref" :as="Link" :href="detailHref" variant="secondary" icon="arrow-up-right">{{ t('drawer.detail') }}</VtButton>
    </template>
  </VtDrawer>
</template>

<style scoped>
.drw__fields {
  display: flex;
  flex-direction: column;
}

.drw__mono {
  font: var(--vt-type-mono-s);
  font-variant-numeric: tabular-nums;
  overflow-wrap: anywhere;
}

.drw__section {
  margin-block-start: var(--vt-space-6);
}

.drw__heading {
  margin: 0 0 var(--vt-space-3);
  font: var(--vt-type-heading-h3);
}

.drw__note {
  margin: var(--vt-space-2) 0 0;
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}
</style>
