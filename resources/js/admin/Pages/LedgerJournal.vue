<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtBadge, VtBanner, VtButton, VtCard, VtEmptyState, VtPageHeader } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

type Line = { account: string; debit: string | null; credit: string | null; huf: string; side: 'debit' | 'credit' }
type Entry = {
  id: string
  occurredAt: string
  description: string
  manual: boolean
  reversal: boolean
  lines: Line[]
}

defineProps<{
  tenant: string | null
  withheld?: boolean
  cursorDiscarded?: boolean
  entries: Entry[]
  nextCursor?: string | null
}>()

const { t } = useI18n()
</script>

<template>
  <AdminLayout>
    <Head :title="t('ledger.journal')" />

    <Link href="/admin/ledger" class="jr__back">← {{ t('ledger.back') }}</Link>
    <VtPageHeader :title="t('ledger.journal')" :description="t('ledger.order')" />

    <VtEmptyState v-if="!tenant" :heading-level="2" :title="t('dashboard.pickTenant')" icon="building" />

    <template v-else>
      <!-- Without this a reader cannot tell "that is everything" from "that
           is everything that has settled". -->
      <VtBanner v-if="withheld" tone="warning" class="jr__withheld">{{ t('ledger.withheld') }}</VtBanner>
      <VtBanner v-if="cursorDiscarded" tone="warning" class="jr__withheld">{{ t('ledger.cursorDiscarded') }}</VtBanner>

      <VtEmptyState v-if="!entries.length" :heading-level="2" :title="t('ledger.noEntries')" icon="book" />

      <ol v-else class="jr__list">
        <li v-for="entry in entries" :key="entry.id">
          <VtCard class="jr__entry">
            <template #header>
              <div class="jr__head">
                <span class="jr__desc">{{ entry.description }}</span>
                <VtBadge v-if="entry.manual" tone="info" :dot="false" class="jr__tag">{{ t('ledger.manual') }}</VtBadge>
                <VtBadge v-if="entry.reversal" tone="warning" :dot="false" class="jr__tag">{{ t('ledger.reversal') }}</VtBadge>
                <time class="jr__meta jr__time" :datetime="entry.occurredAt">{{ entry.occurredAt }}</time>
              </div>
            </template>
            <dl class="jr__lines">
              <div v-for="(line, index) in entry.lines" :key="index" class="jr__line">
                <dt class="jr__code">{{ line.account }}</dt>
                <dd class="jr__amount">{{ line.debit ? t('ledger.debit', { amount: line.debit }) : '' }}</dd>
                <dd class="jr__amount">{{ line.credit ? t('ledger.credit', { amount: line.credit }) : '' }}</dd>
                <dd class="jr__amount jr__meta">{{ t('ledger.hufLine', { amount: line.huf, side: t(`ledger.side.${line.side}`) }) }}</dd>
              </div>
            </dl>
          </VtCard>
        </li>
      </ol>

      <VtButton v-if="nextCursor" :as="Link" :href="`/admin/ledger/journal?cursor=${encodeURIComponent(nextCursor)}`" variant="secondary" class="jr__more">
        {{ t('ledger.more') }}
      </VtButton>
    </template>
  </AdminLayout>
</template>

<style scoped>
.jr__back {
  align-self: flex-start;
  color: var(--vt-text-secondary);
  font: var(--vt-type-body-s);
  text-decoration: none;
}

.jr__back:hover {
  color: var(--vt-text-primary);
}

.jr__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.jr__head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--vt-space-2);
  width: 100%;
}

.jr__desc {
  font: var(--vt-type-heading-h3);
}

.jr__time {
  margin-inline-start: auto;
}

.jr__meta {
  color: var(--vt-text-tertiary);
  font: var(--vt-type-caption);
}

.jr__lines {
  display: flex;
  flex-direction: column;
  margin: 0;
}

.jr__line {
  display: grid;
  grid-template-columns: minmax(0, 1fr) repeat(3, minmax(0, 1fr));
  align-items: baseline;
  gap: var(--vt-space-3);
  padding-block: var(--vt-space-2);
  border-block-end: thin solid var(--vt-border-subtle);
}

.jr__line:last-child {
  border-block-end: 0;
}

.jr__code {
  font: var(--vt-type-mono-s);
}

.jr__amount {
  margin: 0;
  font: var(--vt-type-mono-s);
  font-variant-numeric: tabular-nums;
  text-align: end;
}

.jr__more {
  align-self: flex-start;
}

@media (max-width: 48rem) {
  .jr__line {
    grid-template-columns: minmax(0, 1fr);
  }

  .jr__amount {
    text-align: start;
  }
}
</style>
