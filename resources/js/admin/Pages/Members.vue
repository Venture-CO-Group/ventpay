<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtBadge, VtButton, VtGlassPanel, VtTable, type VtColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Member = { name: string | null; email: string | null; roles: string[]; roleLabels: string[]; lastSeenAt: string | null }

// UI v2 U9 (ADR 0006): the member list is a MIRROR of who has signed in to this
// tenant, with the roles they had then. The truth is ventSSO's, so this page
// writes nothing: the invite and role controls are disabled with the reason
// (TODO: ventSSO — HUMAN-QUEUE #126). The roles use the D2 labels.
defineProps<{
  tenant: string | null
  source: 'mirror'
  writable: boolean
  members: Member[]
}>()

const { t } = useI18n()

const columns = computed<VtColumn<Member>[]>(() => [
  { key: 'name', label: t('members.name') },
  { key: 'email', label: t('members.email') },
  { key: 'roleLabels', label: t('members.role') },
  { key: 'lastSeenAt', label: t('members.lastSeen'), mono: true },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.members')" />

    <h1 class="mem__title">{{ t('nav.members') }}</h1>
    <p class="mem__meta">
      <VtBadge>{{ t('members.mirror') }}</VtBadge>
      {{ t('members.mirrorNote') }}
    </p>

    <!-- TODO: ventSSO — invite, change role and remove are written in ventSSO
         (HUMAN-QUEUE #126); until its API is open these are disabled. -->
    <div class="mem__actions">
      <VtButton disabled variant="ghost">{{ t('members.invite') }}</VtButton>
      <span class="mem__meta">{{ t('members.writeDisabled') }}</span>
    </div>

    <VtGlassPanel as="section" class="mem__panel" :aria-label="t('nav.members')">
      <p v-if="!members.length" class="mem__meta">{{ t('members.empty') }}</p>
      <div v-else class="mem__scroll">
        <VtTable :columns="columns" :rows="members" :caption="t('nav.members')">
          <template #cell="{ column, value, row }">
            <template v-if="column.key === 'roleLabels'">
              {{ row.roleLabels.map((label) => t(`members.labels.${label}`)).join(', ') }}
            </template>
            <template v-else>{{ value ?? t('members.none') }}</template>
          </template>
        </VtTable>
      </div>
    </VtGlassPanel>
  </AdminLayout>
</template>

<style scoped>
.mem__title {
  margin: 0 0 var(--vt-space-3);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.mem__meta {
  display: flex;
  gap: var(--vt-space-3);
  align-items: center;
  margin: 0 0 var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.mem__actions {
  display: flex;
  gap: var(--vt-space-3);
  align-items: center;
  margin-block-end: var(--vt-space-4);
}

.mem__panel {
  padding: var(--vt-space-4);
}

.mem__scroll {
  overflow-x: auto;
}
</style>
