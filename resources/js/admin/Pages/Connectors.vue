<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtButton, VtField, VtGlassPanel, VtModal, VtTextarea } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Gateway = {
  id: string
  provider: string
  displayName: string
  livemode: boolean
  // Where the credential comes from: 'env' until the KMS is live.
  credentialSource: 'env'
  webhookConfigured: boolean
  verifiedAt: string | null
  // Switched off for new charges by the owner (HUMAN-QUEUE #71 b).
  newChargesStoppedAt: string | null
  newChargesStoppedReason: string | null
}
type Invoicer = { id: string; provider: string; displayName: string; active: boolean }
type Switch = { env: string; on: boolean }

const props = defineProps<{
  tenant: string | null
  gateways: Gateway[]
  invoicers: Invoicer[]
  // Display only: a switch is flipped by a person in the environment, never here.
  switches: Switch[]
  hasActiveInvoicer: boolean
  drivers: { payments: string; invoicing: string }
  // The last owner write, confirmed on the screen (HUMAN-QUEUE #71).
  written: 'gateway_stopped' | 'gateway_resumed' | 'invoicer_activated' | null
  // HUMAN-QUEUE #80 review (PR #100), (4): disables RESUME and ACTIVATE —
  // STOP stays enabled, it is not a guarded write (it only ever stops).
  tenantOffboarded: boolean
}>()

const { t } = useI18n()

// The owner's writes (HUMAN-QUEUE #71). One form per account, one bag per
// kind of write, ONE Idempotency-Key per intention: kept across a retry of the
// same submission, renewed only after the write went through.
const page = usePage()
// `tenant_offboarded` is the ONE central guard's own field
// (`RequireActiveTenant`), never written by this form — a fallback for a
// stale page, since the prop above already disables the form before this
// could ever be reached.
type Bag = Partial<Record<'reason' | 'connector' | 'tenant_offboarded', string>>
const bags = computed(() => (page.props.errors ?? {}) as Record<string, Bag>)
// One bag per account: an error on one form does not light up the others.
const errorFor = (kind: 'gateway' | 'invoicer', accountId: string): Bag => bags.value[`${kind}-${accountId}`] ?? {}
const newKey = (): string => crypto.randomUUID()
const reasons = reactive<Record<string, string>>({})
const keys = reactive<Record<string, string>>({})
const busy = ref<string | null>(null)

// Stopping a whole account's new charges is asked twice, as stopping a chase is.
const confirmingStop = ref<string | null>(null)

const write = (kind: 'gateway' | 'invoicer', accountId: string, path: string): void => {
  keys[accountId] ??= newKey()
  busy.value = accountId
  router.post(path, { reason: reasons[accountId] ?? '' }, {
    headers: { 'Idempotency-Key': keys[accountId] },
    errorBag: `${kind}-${accountId}`,
    preserveScroll: true,
    // A refusal or a validation error wrote nothing and the server gave the
    // key back (onError keeps it); only a write that went through renews it.
    onSuccess: () => {
      keys[accountId] = newKey()
      reasons[accountId] = ''
    },
    onFinish: () => {
      busy.value = null
      confirmingStop.value = null
    },
  })
}

const submitGateway = (g: Gateway): void => {
  if (g.newChargesStoppedAt) {
    write('gateway', g.id, `/admin/connectors/gateways/${g.id}/resume`)
  } else {
    confirmingStop.value = g.id
  }
}

// HUMAN-QUEUE #80 review (PR #100), (4): this ONE form serves both actions —
// disabled only when it would RESUME (guarded); a not-yet-stopped account's
// STOP stays enabled, the kill switch HUMAN-QUEUE #80 keeps reachable.
const resumeDisabled = (g: Gateway): boolean => props.tenantOffboarded && !!g.newChargesStoppedAt
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.connectors')" />

    <h1 class="con__title">{{ t('nav.connectors') }}</h1>

    <p v-if="written" class="con__done" role="status">{{ t(`connectors.done.${written}`) }}</p>

    <!--
      HUMAN-QUEUE #80 review (PR #100), (4): shown from the page's own
      `tenantOffboarded` prop — before either guarded form's own
      `X-Inertia` request ever goes out. `stop` is not guarded and stays
      enabled below.
    -->
    <p v-if="tenantOffboarded" class="con__warn" role="status">{{ t('connectors.tenantOffboarded') }}</p>

    <VtGlassPanel as="section" class="con__panel" :aria-label="t('connectors.switches')">
      <h2 class="con__heading">{{ t('connectors.switches') }}</h2>
      <p class="con__meta">{{ t('connectors.switchesNote') }}</p>
      <ul class="con__list">
        <li v-for="s in switches" :key="s.env" class="con__item">
          <span class="con__code">{{ s.env }}</span>
          <!-- The word carries the state; the colour only repeats it. -->
          <span class="con__state" :data-on="s.on">{{ s.on ? t('connectors.on') : t('connectors.off') }}</span>
        </li>
      </ul>
      <p class="con__meta">{{ t('connectors.drivers', { payments: drivers.payments, invoicing: drivers.invoicing }) }}</p>
    </VtGlassPanel>

    <p v-if="!tenant" class="con__meta">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <VtGlassPanel as="section" class="con__panel" :aria-label="t('connectors.gateways')">
        <h2 class="con__heading">{{ t('connectors.gateways') }}</h2>
        <p class="con__meta">{{ t('connectors.credentialsNote') }}</p>
        <p v-if="!gateways.length" class="con__meta">{{ t('connectors.noGateways') }}</p>
        <ul v-else class="con__list">
          <li v-for="g in gateways" :key="g.id" class="con__item">
            <div class="con__cell">
              <span class="con__name">{{ g.displayName }}</span>
              <span class="con__meta con__code">{{ g.provider }}</span>
            </div>
            <div class="con__cell">
              <span class="con__state" :data-on="g.livemode">{{ g.livemode ? t('connectors.livemode') : t('connectors.testmode') }}</span>
              <span class="con__meta">{{ t(`connectors.source.${g.credentialSource}`) }}</span>
            </div>
            <div class="con__cell">
              <span :class="g.webhookConfigured ? 'con__meta' : 'con__warn'">
                {{ g.webhookConfigured ? t('connectors.webhookSet') : t('connectors.webhookMissing') }}
              </span>
              <span class="con__meta">
                {{ g.verifiedAt ? t('connectors.verifiedAt', { date: g.verifiedAt }) : t('connectors.unverified') }}
              </span>
            </div>
            <div class="con__cell">
              <span :class="g.newChargesStoppedAt ? 'con__warn' : 'con__meta'">
                {{ g.newChargesStoppedAt ? t('connectors.newChargesStopped', { date: g.newChargesStoppedAt }) : t('connectors.newChargesTaken') }}
              </span>
              <span v-if="g.newChargesStoppedReason" class="con__meta">{{ g.newChargesStoppedReason }}</span>
            </div>
            <form class="con__form" @submit.prevent="submitGateway(g)">
              <VtField :label="t('connectors.reason')" :hint="t('connectors.reasonHint')" :error="errorFor('gateway', g.id).reason" required>
                <VtTextarea v-model="reasons[g.id]" :rows="2" :invalid="!!errorFor('gateway', g.id).reason" :disabled="resumeDisabled(g)" />
              </VtField>
              <p v-if="errorFor('gateway', g.id).connector" class="con__warn">{{ t('connectors.refused') }}</p>
              <p v-if="errorFor('gateway', g.id).tenant_offboarded" class="con__warn">{{ t('connectors.tenantOffboarded') }}</p>
              <VtButton type="submit" variant="subtle" :loading="busy === g.id" :disabled="busy !== null || resumeDisabled(g)">
                {{ g.newChargesStoppedAt ? t('connectors.resumeNewCharges') : t('connectors.stopNewCharges') }}
              </VtButton>
            </form>
          </li>
        </ul>
      </VtGlassPanel>

      <VtGlassPanel as="section" class="con__panel" :aria-label="t('connectors.invoicers')">
        <h2 class="con__heading">{{ t('connectors.invoicers') }}</h2>
        <p class="con__meta">{{ t('connectors.invoicersNote') }}</p>
        <!--
          HUMAN-QUEUE #95 (a), owner decision 2026-10-01 (PR #101 review,
          SHOULD 6): a real provider cannot SWITCH its active account until
          #22 — but the FIRST activation, with none active yet, is not a
          switch, and stays allowed even on a real provider. So the warning
          and the disablement below both need an active account to apply to.
        -->
        <p v-if="drivers.invoicing !== 'null' && hasActiveInvoicer" class="con__warn">{{ t('connectors.invoicerSwitchForbidden') }}</p>
        <p v-if="!hasActiveInvoicer" class="con__warn">{{ t('connectors.noInvoicer') }}</p>
        <ul v-if="invoicers.length" class="con__list">
          <li v-for="i in invoicers" :key="i.id" class="con__item">
            <div class="con__cell">
              <span class="con__name">{{ i.displayName }}</span>
              <span class="con__meta con__code">{{ i.provider }}</span>
            </div>
            <!-- The normal state, so no warning colour: the word says it. -->
            <span class="con__state">{{ i.active ? t('connectors.active') : t('connectors.inactive') }}</span>
            <form v-if="!i.active" class="con__form" @submit.prevent="write('invoicer', i.id, `/admin/connectors/invoicers/${i.id}/activate`)">
              <VtField :label="t('connectors.reason')" :hint="t('connectors.reasonHint')" :error="errorFor('invoicer', i.id).reason" required>
                <VtTextarea v-model="reasons[i.id]" :rows="2" :invalid="!!errorFor('invoicer', i.id).reason" :disabled="tenantOffboarded || (drivers.invoicing !== 'null' && hasActiveInvoicer)" />
              </VtField>
              <p v-if="errorFor('invoicer', i.id).connector === 'invoicer_switch_forbidden'" class="con__warn">{{ t('connectors.invoicerSwitchForbidden') }}</p>
              <p v-else-if="errorFor('invoicer', i.id).connector" class="con__warn">{{ t('connectors.refused') }}</p>
              <p v-if="errorFor('invoicer', i.id).tenant_offboarded" class="con__warn">{{ t('connectors.tenantOffboarded') }}</p>
              <VtButton type="submit" variant="subtle" :loading="busy === i.id" :disabled="busy !== null || tenantOffboarded || (drivers.invoicing !== 'null' && hasActiveInvoicer)">
                {{ t('connectors.activateInvoicer') }}
              </VtButton>
            </form>
          </li>
        </ul>
      </VtGlassPanel>
    </template>

    <VtModal :open="confirmingStop !== null" :title="t('connectors.confirmStopTitle')" @close="confirmingStop = null">
      <p class="con__meta">{{ t('connectors.confirmStopBody') }}</p>
      <div class="con__choices">
        <VtButton variant="ghost" @click="confirmingStop = null">{{ t('connectors.cancel') }}</VtButton>
        <VtButton
          variant="subtle"
          :loading="busy !== null"
          :disabled="busy !== null"
          @click="confirmingStop && write('gateway', confirmingStop, `/admin/connectors/gateways/${confirmingStop}/stop`)"
        >
          {{ t('connectors.stopNewCharges') }}
        </VtButton>
      </div>
    </VtModal>
  </AdminLayout>
</template>

<style scoped>
.con__done {
  margin: 0 0 var(--vt-space-4);
  color: var(--vt-color-success);
}

.con__choices {
  display: flex;
  gap: var(--vt-space-2);
  justify-content: flex-end;
}

.con__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  min-width: var(--vt-space-32);
}

.con__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-fs-h2);
  font-weight: var(--vt-weight-semibold);
}

.con__panel {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin-block-end: var(--vt-space-4);
  padding: var(--vt-space-4);
}

.con__heading {
  margin: 0;
  font-size: var(--vt-fs-body);
  font-weight: var(--vt-weight-semibold);
}

.con__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  margin: 0;
  padding: 0;
  list-style: none;
}

.con__item {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: center;
}

.con__cell {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.con__name {
  font-weight: var(--vt-weight-semibold);
}

.con__code {
  font-family: var(--vt-font-mono);
}

.con__state {
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
  font-weight: var(--vt-weight-semibold);
}

.con__state[data-on='true'] {
  color: var(--vt-color-warning);
}

.con__warn {
  color: var(--vt-color-warning);
  font-size: var(--vt-fs-body-sm);
}

.con__meta {
  margin: 0;
  color: var(--vt-text-subtle);
  font-size: var(--vt-fs-body-sm);
}

@media (max-width: 48rem) {
  .con__item {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
