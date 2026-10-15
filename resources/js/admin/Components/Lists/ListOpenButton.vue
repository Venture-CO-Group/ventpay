<script setup lang="ts">
// The row's way into its drawer. A real button, so the keyboard reaches it and
// a screen reader hears what it opens; the row's own link still goes to the
// full page.
import { VtButton } from '@venture-co-group/ui'
import { useI18n } from 'vue-i18n'

defineProps<{ name?: string | null }>()
defineEmits<{ open: [] }>()

const { t } = useI18n()
</script>

<template>
  <VtButton
    variant="ghost"
    size="sm"
    type="button"
    :aria-label="name ? `${t('lists.open')}: ${name}` : t('lists.open')"
    @click="$emit('open')"
  >
    {{ t('lists.open') }}
  </VtButton>
</template>
