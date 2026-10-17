<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtAvatar, VtCard, VtDataTable, VtEmptyState, VtPageHeader, type VtDataColumn } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'
import ListDrawer from '../Components/Lists/ListDrawer.vue'
import ListOpenButton from '../Components/Lists/ListOpenButton.vue'
import ListToolbar from '../Components/Lists/ListToolbar.vue'
import type { ListExtras } from '../Composables/lists'
import { listHref, useListNavigation } from '../Composables/useListNavigation'

// The four fields the controller sends, and a test pins them. Anything the
// screen does not render does not travel.
type Row = {
  id: string
  name: string
  email: string | null
  createdAt: string
}

const props = defineProps<
  {
    tenant: string | null
    customers: Row[]
    nextCursor?: string | null
  } & ListExtras
>()

const navigation = useListNavigation('/admin/customers', 'customers')

const { t } = useI18n()

// Unified UI v2 (Figma "Pay · Customers"): the customers as a DataTable. Only the
// columns the controller sends — no lifetime value or balance is invented here.
const columns = computed<VtDataColumn<Row>[]>(() => [
  { key: 'name', label: t('customers.colCustomer') },
  { key: 'createdAt', label: t('customers.colCreated') },
])
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.customers')" />

    <VtPageHeader :title="t('nav.customers')" :description="t('customers.lede')" />

    <VtEmptyState v-if="!tenant" :title="t('dashboard.pickTenant')" icon="users" :heading-level="2" />

    <template v-else>
      <ListToolbar
        kind="customers"
        path="/admin/customers"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <VtEmptyState v-if="!customers.length" :title="t('customers.none')" icon="users" :heading-level="2" />

      <VtCard v-else flush>
        <VtDataTable :columns="columns" :rows="customers" row-key="id" role="region" :aria-label="t('nav.customers')">
          <template #cell="{ row, column, value }">
            <div v-if="column.key === 'name'" class="cust__who">
              <VtAvatar :name="row.name" size="sm" />
              <span class="cust__names">
                <Link :href="`/admin/customers/${row.id}`" class="cust__name">{{ row.name }}</Link>
                <!-- Absent, not blank: a customer with no address on file is a
                     fact support needs to see, not an empty cell. -->
                <span class="cust__meta">{{ row.email ?? t('customers.noEmail') }}</span>
              </span>
              <ListOpenButton :name="row.name" @open="navigation.open(row.id)" />
            </div>
            <span v-else class="cust__meta">{{ value }}</span>
          </template>
        </VtDataTable>
      </VtCard>

      <Link v-if="nextCursor" :href="listHref('/admin/customers', props.filters, { cursor: nextCursor })" class="cust__more">
        {{ t('customers.more') }}
      </Link>

      <ListDrawer kind="customers" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.cust__who {
  display: flex;
  align-items: center;
  gap: var(--vt-space-3);
  min-inline-size: 0;
}

.cust__names {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-inline-size: 0;
}

.cust__name {
  color: var(--vt-text-primary);
  font: var(--vt-type-body-s-medium);
  text-decoration: none;
}

.cust__name:hover {
  color: var(--vt-accent-hover);
}

.cust__meta {
  overflow-wrap: anywhere;
  color: var(--vt-text-secondary);
  font: var(--vt-type-caption);
}

.cust__more {
  align-self: flex-start;
  color: var(--vt-accent);
  font: var(--vt-type-body-s-medium);
}
</style>
