import { onBeforeUnmount, onMounted, ref } from 'vue'
import { adminRequest, SignedOut } from './adminRequest'
import { connectRealtime } from './realtimeSocket'

// The bell. The list is the truth and is POLLED; with Reverb on (M7.2) a socket
// adds an instant nudge on top: the bell refreshes the moment an alarm is
// raised, and the toast queue shows it. Without Reverb — or when the socket
// drops, is refused, or never opens — nothing changes but the delay: the poll
// goes on, every 30 seconds, and a lost nudge costs one poll. While the socket
// is up the poll slows to a safety net. Polling pauses while the tab is hidden.

export type AdminNotification = { id: string; kind: string; at: string; read: boolean }
type NotificationsResponse = { unread: number; notifications: AdminNotification[] }

/** What the server tells the shell about its socket (`shell.realtime`); null while Reverb is off. */
export type RealtimeConfig = { key: string; url: string; channel: string; authEndpoint: string }

/** What a broadcast carries: an id, the alarm's kind and a time. Words come from the screen's own catalogue. */
export type RaisedNotification = { id: string; kind: string; at: string }

export const POLL_MS = 30_000
export const POLL_CONNECTED_MS = 300_000

type Options = {
  realtime?: () => RealtimeConfig | null
  /** Called once per notification that arrived by socket and is new to the list. */
  onRaised?: (notification: RaisedNotification) => void
}

function isRaised(data: unknown): data is RaisedNotification {
  if (typeof data !== 'object' || data === null) return false
  const candidate = data as Record<string, unknown>

  return typeof candidate.id === 'string' && typeof candidate.kind === 'string' && typeof candidate.at === 'string'
}

export function useNotifications(enabled: () => boolean, options: Options = {}) {
  const notifications = ref<AdminNotification[]>([])
  const unread = ref(0)
  const live = ref(false)

  let timer: ReturnType<typeof setTimeout> | undefined
  let link: { close: () => void } | undefined
  let stopped = false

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

  function schedule(): void {
    if (stopped) return
    timer = setTimeout(() => {
      void refresh().finally(schedule)
    }, live.value ? POLL_CONNECTED_MS : POLL_MS)
  }

  async function raised(notification: RaisedNotification): Promise<void> {
    const known = notifications.value.some((n) => n.id === notification.id)
    await refresh()

    // Already on the list: the poll got there first, and it was announced then.
    if (!known) options.onRaised?.(notification)
  }

  function connect(): void {
    const config = options.realtime?.() ?? null
    if (config === null || !enabled()) return

    link = connectRealtime({
      url: config.url,
      key: config.key,
      channel: config.channel,
      // The server signs from the admin session; null is its refusal.
      sign: async (socketId, channel) =>
        (await adminRequest<{ auth: string }>('POST', config.authEndpoint, { body: { socket_id: socketId, channel_name: channel } }))?.auth ?? null,
      onEvent: (event, data) => {
        if (event === 'notification.raised' && isRaised(data)) void raised(data)
      },
      onState: (connected) => {
        live.value = connected
        // Whatever was raised while the socket was down.
        if (connected) void refresh()
      },
    })
  }

  onMounted(() => {
    void refresh()
    schedule()
    connect()
  })

  onBeforeUnmount(() => {
    stopped = true
    if (timer !== undefined) clearTimeout(timer)
    link?.close()
  })

  return { notifications, unread, live, refresh, markRead, markAllRead }
}
