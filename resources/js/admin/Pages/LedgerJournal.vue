<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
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

    <Link href="/admin/ledger" class="jr__back">{{ t('ledger.back') }}</Link>
    <h1 class="jr__title">{{ t('ledger.journal') }}</h1>

    <p v-if="!tenant" class="jr__meta">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <!-- Without this a reader cannot tell "that is everything" from "that
           is everything that has settled". -->
      <p v-if="withheld" class="jr__withheld">{{ t('ledger.withheld') }}</p>
      <p v-if="cursorDiscarded" class="jr__withheld">{{ t('ledger.cursorDiscarded') }}</p>
      <p class="jr__meta">{{ t('ledger.order') }}</p>

      <p v-if="!entries.length" class="jr__meta">{{ t('ledger.noEntries') }}</p>

      <ol v-else class="jr__list">
        <li v-for="entry in entries" :key="entry.id">
          <VtGlassPanel class="jr__entry">
            <div class="jr__head">
              <span class="jr__desc">{{ entry.description }}</span>
              <span v-if="entry.manual" class="jr__tag">{{ t('ledger.manual') }}</span>
              <span v-if="entry.reversal" class="jr__tag">{{ t('ledger.reversal') }}</span>
              <time class="jr__meta" :datetime="entry.occurredAt">{{ entry.occurredAt }}</time>
            </div>
            <dl class="jr__lines">
              <div v-for="(line, index) in entry.lines" :key="index" class="jr__line">
                <dt class="jr__code">{{ line.account }}</dt>
                <dd class="jr__amount">{{ line.debit ? t('ledger.debit', { amount: line.debit }) : '' }}</dd>
                <dd class="jr__amount">{{ line.credit ? t('ledger.credit', { amount: line.credit }) : '' }}</dd>
                <dd class="jr__amount jr__meta">{{ t('ledger.hufLine', { amount: line.huf, side: t(`ledger.side.${line.side}`) }) }}</dd>
              </div>
            </dl>
          </VtGlassPanel>
        </li>
      </ol>

      <Link v-if="nextCursor" :href="`/admin/ledger/journal?cursor=${encodeURIComponent(nextCursor)}`" class="jr__more">
        {{ t('ledger.more') }}
      </Link>
    </template>
  </AdminLayout>
</template>

<style scoped>
.jr__back {
  display: inline-block;
  margin-block-end: var(--vt-space-3);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.jr__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.jr__withheld {
  color: var(--vt-status-warning);
}

.jr__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.jr__entry {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-2);
  padding: var(--vt-space-4);
}

.jr__head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--vt-space-3);
  align-items: baseline;
}

.jr__desc {
  font-weight: var(--vt-weight-semibold);
}

.jr__tag {
  color: var(--vt-status-warning);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.jr__lines {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  margin: 0;
}

.jr__line {
  display: grid;
  grid-template-columns: minmax(0, 1fr) repeat(3, minmax(0, 2fr));
  gap: var(--vt-space-3);
}

.jr__code,
.jr__amount {
  margin: 0;
  font-family: var(--vt-font-mono);
  font-variant-numeric: tabular-nums;
}

.jr__meta {
  margin: 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.jr__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
  color: var(--vt-accent);
}
</style>
