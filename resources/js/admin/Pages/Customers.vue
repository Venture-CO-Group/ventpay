<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3'
import { VtGlassPanel } from '@venture-co-group/ui'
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
</script>

<template>
  <AdminLayout>
    <Head :title="t('nav.customers')" />

    <h1 class="cust__title">{{ t('nav.customers') }}</h1>

    <p v-if="!tenant" class="cust__empty">{{ t('dashboard.pickTenant') }}</p>

    <template v-else>
      <ListToolbar
        kind="customers"
        path="/admin/customers"
        :filters="filters"
        :filter-fields="filterFields"
        :views="views"
        :active-view-id="activeViewId"
      />

      <p v-if="!customers.length" class="cust__empty">{{ t('customers.none') }}</p>

      <ul v-else class="cust__list">
        <li v-for="row in customers" :key="row.id">
          <VtGlassPanel class="cust__row">
            <div class="cust__who">
              <Link :href="`/admin/customers/${row.id}`" class="cust__name">{{ row.name }}</Link>
              <ListOpenButton :name="row.name" @open="navigation.open(row.id)" />
            </div>
            <!-- Absent, not blank: a customer with no address on file is a
                 fact support needs to see, not an empty cell. -->
            <span class="cust__meta">{{ row.email ?? t('customers.noEmail') }}</span>
            <span class="cust__meta">{{ t('customers.since', { date: row.createdAt }) }}</span>
          </VtGlassPanel>
        </li>
      </ul>

      <Link v-if="nextCursor" :href="listHref('/admin/customers', props.filters, { cursor: nextCursor })" class="cust__more">
        {{ t('customers.more') }}
      </Link>

      <ListDrawer kind="customers" :open="open" :drawer="drawer" @close="navigation.close()" />
    </template>
  </AdminLayout>
</template>

<style scoped>
.cust__title {
  margin: 0 0 var(--vt-space-5);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.cust__list {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-3);
  margin: 0;
  padding: 0;
  list-style: none;
}

.cust__row {
  display: grid;
  grid-template-columns: minmax(0, 2fr) minmax(0, 2fr) minmax(0, 1fr);
  gap: var(--vt-space-4);
  align-items: center;
  padding: var(--vt-space-4);
}

.cust__who {
  display: flex;
  flex-direction: column;
  gap: var(--vt-space-1);
  align-items: flex-start;
  min-inline-size: 0;
}

.cust__name {
  color: var(--vt-text-primary);
  font-weight: var(--vt-weight-semibold);
  text-decoration: none;
}

.cust__meta {
  min-inline-size: 0;
  overflow-wrap: anywhere;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.cust__empty {
  color: var(--vt-text-tertiary);
}

.cust__more {
  display: inline-block;
  margin-block-start: var(--vt-space-5);
  color: var(--vt-accent);
}

@media (max-width: 48rem) {
  .cust__row {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
