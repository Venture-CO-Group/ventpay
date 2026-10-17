<script setup lang="ts">
import { Head } from '@inertiajs/vue3'
import { VtCard } from '@venture-co-group/ui'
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

    <h1 class="platform__title">{{ t('platform.title') }}</h1>
    <p class="platform__note">{{ t('platform.scope', { count: tenantCount }) }}</p>

    <div class="platform__grid">
      <VtCard class="platform__tile">
        <p class="platform__label">{{ t('dashboard.monthly') }}</p>
        <p class="platform__figure">{{ monthly.formatted }}</p>
        <p class="platform__meta">{{ t('dashboard.asOf', { moment: asOf }) }}</p>
      </VtCard>

      <VtCard class="platform__tile">
        <p class="platform__label">{{ t('dashboard.annual') }}</p>
        <p class="platform__figure">{{ annual.formatted }}</p>
      </VtCard>
    </div>
  </AdminLayout>
</template>

<style scoped>
.platform__title {
  margin: 0 0 var(--vt-space-2);
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-display-l-size);
  font-weight: var(--vt-weight-semibold);
}

.platform__note {
  margin: 0 0 var(--vt-space-5);
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}

.platform__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, calc(var(--vt-space-8) * 4)), 1fr));
  gap: var(--vt-space-4);
}

.platform__tile {
  padding: var(--vt-space-5);
}

.platform__label {
  margin: 0;
  color: var(--vt-text-secondary);
  font-size: var(--vt-type-caption-size);
  letter-spacing: var(--vt-type-overline-tracking);
  text-transform: uppercase;
}

.platform__figure {
  margin: var(--vt-space-2) 0 0;
  font-family: var(--vt-font-display);
  font-size: var(--vt-type-heading-h2-size);
  font-variant-numeric: tabular-nums;
}

.platform__meta {
  margin: var(--vt-space-2) 0 0;
  color: var(--vt-text-tertiary);
  font-size: var(--vt-type-body-m-size);
}
</style>
