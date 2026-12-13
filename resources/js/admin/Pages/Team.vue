<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtButton, VtCard, VtEmptyState, VtField, VtInput, VtModal, VtPageHeader, VtSelect, VtTable, type VtBadgeTone, type VtColumn } from '@venture-co-group/ui'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Member = { id: string; name: string | null; email: string | null; role: string; status: string; canManage: boolean }
type Action = 'invite' | 'role' | 'deactivate' | 'reactivate'

// The ventPay operator team, in ventSSO (service member API, HUMAN-QUEUE #126).
// The list is read from ventSSO on every view; nothing here is a copy, and a
// change goes to ventSSO with the reason picked below (a closed list — never
// free text) and the signed-in administrator named as the person behind it.
// Owners are people's: ventSSO refuses every write on them, so none is offered.
const props = defineProps<{
  configured: boolean
  unavailable: boolean
  roles: string[]
  reasons: { code: string }[]
  members: Member[]
  written?: 'invited' | 'role_changed' | 'deactivated' | 'reactivated' | null
  // After a deactivation or a demotion: ventPay cannot end the person's current admin session.
  notice?: 'session_lingers' | null
  sessionHours: number
}>()

const { t } = useI18n()
const page = usePage()

type Bag = Partial<Record<'team' | 'email' | 'role' | 'reason', string>>
const bag = computed(() => ((page.props.errors ?? {}) as Record<string, Bag>).team ?? {})
const refusal = computed(() => (bag.value.team ? t(`team.errors.${bag.value.team}`) : null))

// The actions cell is no field of a member: the row carries an empty one so the column has a key.
type TableRow = Member & { actions: string }
const rows = computed<TableRow[]>(() => props.members.map((m) => ({ ...m, actions: '' })))
const columns = computed<VtColumn<TableRow>[]>(() => [
  { key: 'name', label: t('team.name') },
  { key: 'email', label: t('team.email') },
  { key: 'role', label: t('team.role') },
  { key: 'status', label: t('team.status') },
  { key: 'actions', label: t('team.actions') },
])

const statusTone = (status: string): VtBadgeTone => (status === 'active' ? 'success' : status === 'suspended' ? 'danger' : 'neutral')

// One dialog for all four actions. One Idempotency-Key per intention, renewed
// only after a write went through, so a double click or a retry is one write.
const open = ref(false)
const action = ref<Action>('invite')
const target = ref<Member | null>(null)
const email = ref('')
const role = ref(props.roles[props.roles.length - 1] ?? 'member')
const reason = ref(props.reasons[0]?.code ?? '')
const busy = ref(false)
let key = crypto.randomUUID()

const roleOptions = computed(() => props.roles.map((code) => ({ value: code, label: t(`team.roles.${code}`) })))
const reasonOptions = computed(() => props.reasons.map((r) => ({ value: r.code, label: t(`team.reasons.${r.code}`) })))

const begin = (next: Action, member: Member | null = null): void => {
  action.value = next
  target.value = member
  email.value = ''
  // A role change proposes the OTHER role; an invitation starts at member.
  role.value = next === 'role' && member ? (props.roles.find((r) => r !== member.role) ?? 'member') : (props.roles[props.roles.length - 1] ?? 'member')
  open.value = true
}

const send = (): void => {
  const path =
    action.value === 'invite'
      ? '/admin/team/invitations'
      : `/admin/team/members/${target.value?.id ?? ''}/${action.value === 'role' ? 'role' : action.value}`
  const body: Record<string, string> = { reason: reason.value }
  if (action.value === 'invite') body.email = email.value.trim()
  if (action.value === 'invite' || action.value === 'role') body.role = role.value
  busy.value = true
  // ONE request, ONE key. An ANSWERED request (success or errors) is finished — ventSSO may have stored its answer
  // under the key (even a refusal), so the next intention gets a new key. A request that got no answer (a lost
  // connection) keeps the key: the retry is a replay, and ventSSO returns the first result instead of writing twice.
  // The server's own `unavailable` (ventSSO unreachable or timed out, ventPay answers 302 with errors.team) is NOT an
  // answer either: ventSSO may have applied the write, so the retry must reuse the key — the audit row depends on it
  // (proved server-side by TeamScreenTest "elveszett válasz után ugyanazzal a form-kulccsal…").
  let answered = false
  const settled = (code: string | undefined): boolean => code !== 'unavailable'
  router.post(path, body, {
    headers: { 'Idempotency-Key': key },
    errorBag: 'team',
    preserveScroll: true,
    onSuccess: () => {
      answered = settled(bag.value.team)
      if (Object.keys(bag.value).length === 0) open.value = false
    },
    onError: (errors) => {
      answered = settled((errors as Bag).team)
    },
    onFinish: () => {
      busy.value = false
      if (answered) key = crypto.randomUUID()
    },
  })
}
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.team')" />

    <VtPageHeader :title="t('nav.team')" :description="t('team.intro')">
      <template #actions>
        <VtButton :disabled="!configured || unavailable" @click="begin('invite')">{{ t('team.invite') }}</VtButton>
      </template>
    </VtPageHeader>

    <VtBanner v-if="written" tone="success" role="status">{{ t(`team.done.${written}`) }}</VtBanner>
    <VtBanner v-if="notice" tone="warning" role="status">{{ t(`team.notices.${notice}`, { hours: sessionHours }) }}</VtBanner>
    <VtBanner v-if="!configured" tone="warning" role="status">{{ t('team.notConnected') }}</VtBanner>
    <VtBanner v-else-if="unavailable" tone="warning" role="status">{{ t('team.unavailable') }}</VtBanner>
    <VtBanner v-if="refusal && !open" tone="danger" role="alert">{{ refusal }}</VtBanner>

    <VtCard :aria-label="t('nav.team')">
      <VtEmptyState v-if="!members.length" :title="t('team.empty')" icon="user-check" :heading-level="2" />
      <div v-else class="team__scroll">
        <VtTable :columns="columns" :rows="rows" :caption="t('nav.team')">
          <template #cell="{ column, value, row }">
            <template v-if="column.key === 'role'">{{ t(`team.roles.${row.role}`) }}</template>
            <VtBadge v-else-if="column.key === 'status'" :tone="statusTone(row.status)">{{ t(`team.statuses.${row.status}`) }}</VtBadge>
            <template v-else-if="column.key === 'actions'">
              <span v-if="!row.canManage" class="team__meta">{{ t('team.ownerNote') }}</span>
              <span v-else class="team__actions">
                <VtButton v-if="row.status === 'active'" size="sm" variant="ghost" @click="begin('role', row)">{{ t('team.changeRole') }}</VtButton>
                <VtButton v-if="row.status === 'active'" size="sm" variant="ghost" @click="begin('deactivate', row)">{{ t('team.deactivate') }}</VtButton>
                <VtButton v-if="row.status === 'suspended'" size="sm" variant="ghost" @click="begin('reactivate', row)">{{ t('team.reactivate') }}</VtButton>
              </span>
            </template>
            <template v-else>{{ value ?? t('team.none') }}</template>
          </template>
        </VtTable>
      </div>
    </VtCard>

    <VtModal :open="open" :title="t(`team.dialog.${action}`)" @close="open = false">
      <form class="team__form" @submit.prevent="send">
        <p v-if="target" class="team__meta">{{ target.name ?? target.email }}</p>
        <VtField v-if="action === 'invite'" :label="t('team.email')" :error="bag.email" required>
          <VtInput v-model="email" type="email" autocomplete="off" :invalid="!!bag.email" />
        </VtField>
        <VtField v-if="action === 'invite' || action === 'role'" :label="t('team.role')" :error="bag.role" required>
          <VtSelect v-model="role" :options="roleOptions" />
        </VtField>
        <VtField :label="t('team.reason')" :hint="t('team.reasonHint')" :error="bag.reason" required>
          <VtSelect v-model="reason" :options="reasonOptions" />
        </VtField>
        <VtBanner v-if="refusal" tone="danger" role="alert">{{ refusal }}</VtBanner>
        <div class="team__buttons">
          <VtButton variant="ghost" type="button" @click="open = false">{{ t('team.cancel') }}</VtButton>
          <VtButton type="submit" :loading="busy" :disabled="busy">{{ t(`team.submit.${action}`) }}</VtButton>
        </div>
      </form>
    </VtModal>
  </AdminLayout>
</template>

<style scoped>
.team__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.team__actions,
.team__buttons {
  display: flex;
  gap: var(--vt-space-3);
  align-items: center;
}

.team__buttons {
  justify-content: flex-end;
}

.team__form {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
}

.team__scroll {
  overflow-x: auto;
}
</style>
