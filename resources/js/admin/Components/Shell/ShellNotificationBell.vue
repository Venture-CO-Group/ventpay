<script setup lang="ts">
// The bell (U3). The words for an alarm kind are ours, in the viewer's
// language; the server sends the kind and a timestamp.
import { VtNotificationCenter, type VtNotification } from '@venture-co-group/ui'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { AdminNotification } from '../../Composables/useNotifications'

const props = defineProps<{ notifications: AdminNotification[] }>()

const emit = defineEmits<{
  open: []
  'mark-read': [id: string]
  'mark-all-read': []
}>()

const { t, te, locale } = useI18n()

function ago(iso: string): string {
  const seconds = Math.round((new Date(iso).getTime() - Date.now()) / 1000)
  if (Math.abs(seconds) < 45) return t('notifications.justNow')

  const formatter = new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' })
  const steps: [Intl.RelativeTimeFormatUnit, number][] = [['minute', 60], ['hour', 3600], ['day', 86400]]
  let unit: Intl.RelativeTimeFormatUnit = 'minute'
  let size = 60

  for (const [candidate, candidateSize] of steps) {
    if (Math.abs(seconds) >= candidateSize) {
      unit = candidate
      size = candidateSize
    }
  }

  return formatter.format(Math.round(seconds / size), unit)
}

const items = computed<VtNotification[]>(() =>
  props.notifications.map((n) => {
    const key = n.kind.replace(/\./g, '_')
    const known = te(`notifications.kind.${key}.title`)

    return {
      id: n.id,
      title: known ? t(`notifications.kind.${key}.title`) : t('notifications.generic'),
      body: known ? t(`notifications.kind.${key}.body`) : t('notifications.genericBody'),
      time: ago(n.at),
      read: n.read,
    }
  }),
)

const labels = computed(() => ({
  bell: t('notifications.bell'),
  title: t('notifications.title'),
  markAllRead: t('notifications.markAllRead'),
  markRead: t('notifications.markRead'),
  empty: t('notifications.empty'),
  unread: t('notifications.unread'),
}))
</script>

<template>
  <VtNotificationCenter
    :notifications="items"
    :labels="labels"
    @open="emit('open')"
    @select="emit('mark-read', $event)"
    @mark-read="emit('mark-read', $event)"
    @mark-all-read="emit('mark-all-read')"
  />
</template>
