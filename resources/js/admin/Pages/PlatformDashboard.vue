<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtKpiCard, VtPageHeader } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'
import AdminLayout from '../Layouts/AdminLayout.vue'

/**
 * Every tenant at once, and the only screen that does that.
 *
 * No tenant's name sits beside any tenant's number — deliberately. The
 * question this answers is how the platform is doing; which tenant contributed
 * what is a different question, and the tenant view answers it one tenant at
 * a time behind a milder role.
 */
defineProps<{
  tenantCount: number
  monthly: { formatted: string; minor: number }
  annual: { formatted: string; minor: number }
  asOf: string
}>()

const { t } = useI18n()
</script>

<template>
  <AdminLayout>
    <Head :title="t('platform.title')" />

    <VtPageHeader :title="t('platform.title')" :description="t('platform.scope', { count: tenantCount })" />

    <section class="platform__grid" :aria-label="t('platform.title')">
      <VtKpiCard :label="t('platform.tenants')" :value="tenantCount" />
      <VtKpiCard :label="t('dashboard.monthly')" :value="monthly.formatted" :delta="t('dashboard.asOf', { moment: asOf })" trend="flat" />
      <VtKpiCard :label="t('dashboard.annual')" :value="annual.formatted" />
    </section>
  </AdminLayout>
</template>

<style scoped>
.platform__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-8) * 7)), 1fr));
  gap: var(--vt-space-4);
}
</style>
