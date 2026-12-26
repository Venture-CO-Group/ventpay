<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtButton, VtCard, VtEmptyState, VtField, VtKeyValue, VtModal, VtPageHeader, VtTextarea } from '@venture-co-group/ui'
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import ConnectorSecretForm, { type SecretStatus } from '../Components/Connectors/ConnectorSecretForm.vue'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Gateway = {
  id: string
  provider: string
  // The tenant's chosen gateway for this world (owner decision, 2026-11-01).
  active: boolean
  displayName: string
  livemode: boolean
  // Where the credential comes from: the environment, or a key the owner entered (sealed by the KMS).
  credentialSource: 'env' | 'kms'
  webhookConfigured: boolean
  verifiedAt: string | null
  // Switched off for new charges by the owner (HUMAN-QUEUE #71 b).
  newChargesStoppedAt: string | null
  newChargesStoppedReason: string | null
  // The last connection test: when, and a code the screen translates.
  lastCheckedAt: string | null
  lastCheckOutcome: Outcome | null
  stops: { stoppedAt: string; resumedAt: string | null }[]
}
type Outcome = 'ok' | 'auth_failed' | 'unavailable' | 'not_configured' | 'stale'
type Invoicer = {
  id: string
  provider: string
  displayName: string
  active: boolean
  livemode: boolean
  verifiedAt: string | null
  lastCheckedAt: string | null
  lastCheckOutcome: Outcome | null
}
type Fx = { source: string; latestQuoteDate: string | null; ageDays: number | null; maxStaleDays: number; outcome: Outcome }
type Tested = { kind: 'gateway' | 'invoicer' | 'fx'; id: string; outcome: Outcome }
type Switch = { env: string; on: boolean }

const props = defineProps<{
  tenant: string | null
  // Owner only: finance sees the screen and runs the tests, nothing more.
  canManage: boolean
  gateways: Gateway[]
  invoicers: Invoicer[]
  // Display only: a switch is flipped by a person in the environment, never here.
  switches: Switch[]
  hasActiveInvoicer: boolean
  drivers: { payments: string; invoicing: string }
  // The last owner write, confirmed on the screen (HUMAN-QUEUE #71).
  written: 'gateway_stopped' | 'gateway_resumed' | 'gateway_activated' | 'invoicer_activated' | 'secret_replaced' | 'secret_replaced_untested' | 'secret_removed' | null
  // HUMAN-QUEUE #80 review (PR #100), (4): disables RESUME and ACTIVATE —
  // STOP stays enabled, it is not a guarded write (it only ever stops).
  tenantOffboarded: boolean
  // U8: the bound world, the FX source, the family hosts, the last test's answer.
  world: 'test' | 'live'
  fx: Fx
  family: { ventmail: boolean; ventvault: boolean }
  tested: Tested | null
  // ADR 0014: write-only connector keys. `available` is false while the key ring is not usable.
  secrets: { available: boolean; reason: string | null; accounts: Record<string, SecretStatus> }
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

// The connection test: a harmless read, one Idempotency-Key per click. The
// outcome comes back as a code; no credential is ever on this page.
const testing = ref<string | null>(null)
const runTest = (kind: 'gateway' | 'invoicer' | 'fx', id: string): void => {
  testing.value = id
  router.post(kind === 'fx' ? '/admin/connectors/fx/test' : `/admin/connectors/${kind}s/${id}/test`, {}, {
    headers: { 'Idempotency-Key': newKey() },
    errorBag: `test-${kind}-${id}`,
    preserveScroll: true,
    onFinish: () => {
      testing.value = null
    },
  })
}
const sameWorld = (livemode: boolean): boolean => livemode === (props.world === 'live')
const testRefused = (kind: 'gateway' | 'invoicer' | 'fx', id: string): boolean => !!bags.value[`test-${kind}-${id}`]?.connector
const resultFor = (kind: Tested['kind'], id: string): Outcome | null => (props.tested?.kind === kind && props.tested.id === id ? props.tested.outcome : null)
const outcomeTone = (o: Outcome): 'success' | 'warning' | 'danger' => (o === 'ok' ? 'success' : o === 'stale' || o === 'not_configured' ? 'warning' : 'danger')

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

    <VtPageHeader :title="t('nav.connectors')" :description="t('connectors.lede')" />

    <VtBanner v-if="written" tone="success" role="status" class="con__done">{{ t(`connectors.done.${written}`) }}</VtBanner>

    <!--
      HUMAN-QUEUE #80 review (PR #100), (4): shown from the page's own
      `tenantOffboarded` prop — before either guarded form's own
      `X-Inertia` request ever goes out. `stop` is not guarded and stays
      enabled below.
    -->
    <VtBanner v-if="tenantOffboarded" tone="warning" role="status">{{ t('connectors.tenantOffboarded') }}</VtBanner>

    <VtEmptyState v-if="!tenant" :heading-level="2" icon="building" :title="t('dashboard.pickTenant')" />

    <!-- Figma: the gateway, the invoicer and the FX source side by side. -->
    <div v-else class="con__grid con__grid--three">
      <VtCard :title="t('connectors.gateways')" :heading-level="2" class="con__panel" :aria-label="t('connectors.gateways')">
        <p class="con__meta">{{ t('connectors.credentialsNote') }}</p>
        <p v-if="!gateways.length" class="con__meta">{{ t('connectors.noGateways') }}</p>
        <ul v-else class="con__list">
          <li v-for="g in gateways" :key="g.id" class="con__item">
            <div class="con__head">
              <div class="con__cell">
                <span class="con__name">{{ g.displayName }}</span>
                <span class="con__meta con__code">{{ g.provider }}</span>
              </div>
              <div class="con__badges">
                <VtBadge :tone="g.newChargesStoppedAt ? 'warning' : 'success'">{{ t('connectors.status.label') }}: {{ g.newChargesStoppedAt ? t('connectors.status.stopped') : t('connectors.status.ready') }}</VtBadge>
                <VtBadge v-if="g.active" tone="success">{{ t('connectors.gatewayActive') }}</VtBadge>
                <VtBadge :tone="g.livemode ? 'warning' : 'neutral'">{{ t('connectors.world.label') }}: {{ g.livemode ? t('connectors.world.live') : t('connectors.world.test') }}</VtBadge>
              </div>
            </div>
            <div class="con__facts">
              <VtKeyValue :label="t('connectors.world.label')">
                <span class="con__state" :data-on="g.livemode">{{ g.livemode ? t('connectors.livemode') : t('connectors.testmode') }}</span>
              </VtKeyValue>
              <VtKeyValue :label="t('connectors.credentials')">{{ t(`connectors.source.${g.credentialSource}`) }}</VtKeyValue>
              <VtKeyValue :label="t('connectors.webhook')">
                <VtBadge :tone="g.webhookConfigured ? 'neutral' : 'warning'">{{ g.webhookConfigured ? t('connectors.webhookOk') : t('connectors.webhookNone') }}</VtBadge>
              </VtKeyValue>
              <p v-if="!g.webhookConfigured" class="con__warn">{{ t('connectors.webhookMissing') }}</p>
              <VtKeyValue :label="t('connectors.verified')">{{ g.verifiedAt ? t('connectors.verifiedAt', { date: g.verifiedAt }) : t('connectors.unverified') }}</VtKeyValue>
            </div>
            <div class="con__cell">
              <span :class="g.newChargesStoppedAt ? 'con__warn' : 'con__meta'">
                {{ g.newChargesStoppedAt ? t('connectors.newChargesStopped', { date: g.newChargesStoppedAt }) : t('connectors.newChargesTaken') }}
              </span>
              <span v-if="g.newChargesStoppedReason" class="con__meta">{{ g.newChargesStoppedReason }}</span>
              <span class="con__meta">{{ t('connectors.stopHistory.title') }}</span>
              <ul v-if="g.stops.length" class="con__history">
                <li v-for="(st, n) in g.stops" :key="n" class="con__meta con__code">
                  {{ st.resumedAt ? t('connectors.stopHistory.closed', { from: st.stoppedAt, to: st.resumedAt }) : t('connectors.stopHistory.open', { from: st.stoppedAt }) }}
                </li>
              </ul>
              <span v-else class="con__meta">{{ t('connectors.stopHistory.none') }}</span>
            </div>
            <div class="con__test">
              <span class="con__meta">{{ g.lastCheckedAt ? t('connectors.test.lastChecked', { date: g.lastCheckedAt }) : t('connectors.test.neverTested') }}<template v-if="g.lastCheckOutcome"> — {{ t(`connectors.test.outcome.${g.lastCheckOutcome}`) }}</template></span>
              <VtButton variant="secondary" size="sm" icon="zap" :loading="testing === g.id" :disabled="testing !== null || !sameWorld(g.livemode)" @click="runTest('gateway', g.id)">
                {{ t('connectors.test.action') }}
              </VtButton>
              <span v-if="!sameWorld(g.livemode)" class="con__meta">{{ t('connectors.test.otherWorld') }}</span>
              <p v-if="resultFor('gateway', g.id)" class="con__meta" role="status">{{ t('connectors.test.result', { outcome: t(`connectors.test.outcome.${resultFor('gateway', g.id)}`) }) }}</p>
              <p v-if="testRefused('gateway', g.id)" class="con__warn">{{ t('connectors.test.refused') }}</p>
            </div>
            <ConnectorSecretForm v-if="canManage" kind="gateway" :account-id="g.id" :available="secrets.available" :status="secrets.accounts[g.id] ?? null" :disabled="tenantOffboarded" />
            <form v-if="canManage" class="con__form" @submit.prevent="submitGateway(g)">
              <VtField :label="t('connectors.reason')" :hint="t('connectors.reasonHint')" :error="errorFor('gateway', g.id).reason" required>
                <VtTextarea v-model="reasons[g.id]" :rows="2" :invalid="!!errorFor('gateway', g.id).reason" :disabled="resumeDisabled(g)" />
              </VtField>
              <p v-if="errorFor('gateway', g.id).connector" class="con__warn">{{ t('connectors.refused') }}</p>
              <p v-if="errorFor('gateway', g.id).tenant_offboarded" class="con__warn">{{ t('connectors.tenantOffboarded') }}</p>
              <VtButton type="submit" :variant="g.newChargesStoppedAt ? 'secondary' : 'danger'" :loading="busy === g.id" :disabled="busy !== null || resumeDisabled(g)">
                {{ g.newChargesStoppedAt ? t('connectors.resumeNewCharges') : t('connectors.stopNewCharges') }}
              </VtButton>
              <!-- The tenant's gateway for this world: new charges and new cards go through it. -->
              <VtButton
                v-if="!g.active && sameWorld(g.livemode)"
                type="button"
                variant="secondary"
                :loading="busy === g.id"
                :disabled="busy !== null || tenantOffboarded"
                @click="write('gateway', g.id, `/admin/connectors/gateways/${g.id}/activate`)"
              >
                {{ t('connectors.activateGateway') }}
              </VtButton>
            </form>
          </li>
        </ul>
      </VtCard>

      <VtCard :title="t('connectors.invoicers')" :heading-level="2" class="con__panel" :aria-label="t('connectors.invoicers')">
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
            <div class="con__head">
              <div class="con__cell">
                <span class="con__name">{{ i.displayName }}</span>
                <span class="con__meta con__code">{{ i.provider }}</span>
              </div>
              <!-- The normal state, so no warning colour: the word says it. -->
              <div class="con__badges">
                <VtBadge :tone="i.active ? 'success' : 'neutral'">{{ t('connectors.status.label') }}: {{ i.active ? t('connectors.active') : t('connectors.inactive') }}</VtBadge>
                <VtBadge :tone="i.livemode ? 'warning' : 'neutral'">{{ t('connectors.world.label') }}: {{ i.livemode ? t('connectors.world.live') : t('connectors.world.test') }}</VtBadge>
              </div>
            </div>
            <div class="con__facts">
              <VtKeyValue :label="t('connectors.credentials')">{{ t(`connectors.source.${secrets.accounts[i.id]?.source ?? 'env'}`) }}</VtKeyValue>
              <VtKeyValue :label="t('connectors.verified')">{{ i.verifiedAt ? t('connectors.verifiedAt', { date: i.verifiedAt }) : t('connectors.unverified') }}</VtKeyValue>
            </div>
            <div class="con__test">
              <span class="con__meta">{{ i.lastCheckedAt ? t('connectors.test.lastChecked', { date: i.lastCheckedAt }) : t('connectors.test.neverTested') }}<template v-if="i.lastCheckOutcome"> — {{ t(`connectors.test.outcome.${i.lastCheckOutcome}`) }}</template></span>
              <VtButton variant="secondary" size="sm" icon="zap" :loading="testing === i.id" :disabled="testing !== null || !sameWorld(i.livemode)" @click="runTest('invoicer', i.id)">
                {{ t('connectors.test.action') }}
              </VtButton>
              <span v-if="!sameWorld(i.livemode)" class="con__meta">{{ t('connectors.test.otherWorld') }}</span>
              <p v-if="resultFor('invoicer', i.id)" class="con__meta" role="status">{{ t('connectors.test.result', { outcome: t(`connectors.test.outcome.${resultFor('invoicer', i.id)}`) }) }}</p>
              <p v-if="testRefused('invoicer', i.id)" class="con__warn">{{ t('connectors.test.refused') }}</p>
            </div>
            <ConnectorSecretForm v-if="canManage" kind="invoicer" :account-id="i.id" :available="secrets.available" :status="secrets.accounts[i.id] ?? null" :disabled="tenantOffboarded" />
            <form v-if="canManage && !i.active" class="con__form" @submit.prevent="write('invoicer', i.id, `/admin/connectors/invoicers/${i.id}/activate`)">
              <VtField :label="t('connectors.reason')" :hint="t('connectors.reasonHint')" :error="errorFor('invoicer', i.id).reason" required>
                <VtTextarea v-model="reasons[i.id]" :rows="2" :invalid="!!errorFor('invoicer', i.id).reason" :disabled="tenantOffboarded || (drivers.invoicing !== 'null' && hasActiveInvoicer)" />
              </VtField>
              <p v-if="errorFor('invoicer', i.id).connector === 'invoicer_switch_forbidden'" class="con__warn">{{ t('connectors.invoicerSwitchForbidden') }}</p>
              <p v-else-if="errorFor('invoicer', i.id).connector" class="con__warn">{{ t('connectors.refused') }}</p>
              <p v-if="errorFor('invoicer', i.id).tenant_offboarded" class="con__warn">{{ t('connectors.tenantOffboarded') }}</p>
              <VtButton type="submit" variant="secondary" :loading="busy === i.id" :disabled="busy !== null || tenantOffboarded || (drivers.invoicing !== 'null' && hasActiveInvoicer)">
                {{ t('connectors.activateInvoicer') }}
              </VtButton>
            </form>
          </li>
        </ul>
      </VtCard>

      <VtCard :title="t('connectors.fx.title')" :heading-level="2" class="con__panel" :aria-label="t('connectors.fx.title')">
        <template #badge>
          <VtBadge :tone="outcomeTone(fx.outcome)">{{ t(`connectors.test.outcome.${fx.outcome}`) }}</VtBadge>
        </template>
        <div class="con__facts">
          <VtKeyValue :label="t('connectors.credentials')">{{ t('connectors.source.env') }}</VtKeyValue>
          <VtKeyValue :label="t('connectors.world.label')">{{ t('connectors.world.test') }} / {{ t('connectors.world.live') }}</VtKeyValue>
        </div>
        <p class="con__meta">{{ t('connectors.fx.source', { source: fx.source }) }}</p>
        <p v-if="fx.source === 'null'" class="con__meta">{{ t('connectors.fx.none') }}</p>
        <p v-else-if="!fx.latestQuoteDate" class="con__warn">{{ t('connectors.fx.noQuotation') }}</p>
        <p v-else class="con__meta">{{ t('connectors.fx.latest', { date: fx.latestQuoteDate, age: fx.ageDays ?? 0, max: fx.maxStaleDays }) }}</p>
        <div class="con__test">
          <VtButton variant="secondary" size="sm" icon="refresh" :loading="testing === 'fx'" :disabled="testing !== null" @click="runTest('fx', 'fx')">{{ t('connectors.test.action') }}</VtButton>
        </div>
        <p v-if="resultFor('fx', 'fx')" class="con__meta" role="status">{{ t('connectors.test.result', { outcome: t(`connectors.test.outcome.${resultFor('fx', 'fx')}`) }) }}</p>
      </VtCard>
    </div>

    <!-- Figma: the live switches beside the Venture family hosts. -->
    <div class="con__grid con__grid--split">
      <VtCard :title="t('connectors.switches')" :heading-level="2" class="con__panel" :aria-label="t('connectors.switches')">
        <p class="con__meta">{{ t('connectors.switchesNote') }}</p>
        <!-- Display only: a switch is flipped by a person in the environment, never here. -->
        <div class="con__facts">
          <VtKeyValue v-for="s in switches" :key="s.env" :label="s.env">
            <template #label><span class="con__code">{{ s.env }}</span></template>
            <!-- The word carries the state; the colour only repeats it. -->
            <VtBadge :tone="s.on ? 'warning' : 'neutral'" class="con__state" :data-on="s.on">{{ s.on ? t('connectors.on') : t('connectors.off') }}</VtBadge>
          </VtKeyValue>
        </div>
        <p class="con__meta">{{ t('connectors.drivers', { payments: drivers.payments, invoicing: drivers.invoicing }) }}</p>
      </VtCard>

      <VtCard :title="t('connectors.family.title')" :heading-level="2" class="con__panel" :aria-label="t('connectors.family.title')">
        <p class="con__meta">{{ t('connectors.family.note') }}</p>
        <div class="con__facts">
          <VtKeyValue v-for="host in (['ventmail', 'ventvault'] as const)" :key="host" :label="t(`connectors.family.${host}`)">
            <span class="con__badges">
              <VtBadge :tone="family[host] ? 'success' : 'neutral'">{{ t('connectors.status.label') }}: {{ family[host] ? t('connectors.status.connected') : t('connectors.status.disabled') }}</VtBadge>
              <VtBadge tone="neutral">{{ t('connectors.world.label') }}: {{ world === 'live' ? t('connectors.world.live') : t('connectors.world.test') }}</VtBadge>
            </span>
          </VtKeyValue>
        </div>
        <span class="con__meta">{{ t('connectors.source.env') }}</span>
      </VtCard>
    </div>

    <VtModal v-if="canManage" :open="confirmingStop !== null" :title="t('connectors.confirmStopTitle')" @close="confirmingStop = null">
      <p class="con__meta">{{ t('connectors.confirmStopBody') }}</p>
      <div class="con__choices">
        <VtButton variant="ghost" @click="confirmingStop = null">{{ t('connectors.cancel') }}</VtButton>
        <VtButton
          variant="danger"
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
.con__grid {
  display: grid;
  gap: var(--vt-space-4);
  align-items: start;
}

.con__grid--three {
  grid-template-columns: repeat(3, minmax(0, 1fr));
}

.con__grid--split {
  grid-template-columns: minmax(0, 2fr) minmax(0, 1fr);
}

@media (max-width: 75rem) {
  .con__grid--three,
  .con__grid--split {
    grid-template-columns: minmax(0, 1fr);
  }
}

.con__panel :deep(.vt-card__body) {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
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
  padding-block-start: var(--vt-space-3);
  border-block-start: thin solid var(--vt-border-subtle);
}

.con__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-5);
  margin: 0;
  padding: 0;
  list-style: none;
}

.con__item {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.con__item + .con__item {
  padding-block-start: var(--vt-space-4);
  border-block-start: thin solid var(--vt-border-subtle);
}

.con__head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--vt-space-2);
}

.con__facts {
  display: flex;
  flex-direction: column;
}

.con__cell {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  min-inline-size: 0;
}

.con__test {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
}

.con__name {
  font: var(--vt-type-body-s-medium);
}

.con__code {
  font: var(--vt-type-mono-s);
}

.con__warn {
  color: var(--vt-status-warning);
  font: var(--vt-type-body-s);
}

.con__badges {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-2);
}

.con__history {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}

.con__meta {
  margin: 0;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}
</style>
