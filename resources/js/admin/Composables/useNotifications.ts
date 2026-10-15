import { onBeforeUnmount, onMounted, ref } from 'vue'
import { adminRequest, SignedOut } from './adminRequest'

// The bell: the list is polled (Reverb is M7), and refreshed the moment the
// panel opens. Polling pauses while the tab is hidden.

export type AdminNotification = { id: string; kind: string; at: string; read: boolean }
type NotificationsResponse = { unread: number; notifications: AdminNotification[] }

export const POLL_MS = 30_000

export function useNotifications(enabled: () => boolean) {
  const notifications = ref<AdminNotification[]>([])
  const unread = ref(0)

  let timer: ReturnType<typeof setInterval> | undefined

  async function guarded<T>(call: () => Promise<T | null>): Promise<T | null> {
    try {
      return await call()
    } catch (error) {
      if (error instanceof SignedOut) window.location.reload()
      return null
    }
  }

  async function refresh(): Promise<void> {
    if (!enabled() || document.hidden) return

    const body = await guarded(() => adminRequest<NotificationsResponse>('GET', '/admin/notifications'))
    if (body === null) return

    notifications.value = body.notifications
    unread.value = body.unread
  }

  async function markRead(id: string): Promise<void> {
    await guarded(() => adminRequest('POST', `/admin/notifications/${encodeURIComponent(id)}/read`, { write: true }))
    await refresh()
  }

  async function markAllRead(): Promise<void> {
    await guarded(() => adminRequest('POST', '/admin/notifications/read-all', { write: true }))
    await refresh()
  }

  onMounted(() => {
    void refresh()
    timer = setInterval(() => void refresh(), POLL_MS)
  })

  onBeforeUnmount(() => {
    if (timer !== undefined) clearInterval(timer)
  })

  return { notifications, unread, refresh, markRead, markAllRead }
}
