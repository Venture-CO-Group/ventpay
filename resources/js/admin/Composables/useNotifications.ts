import { onBeforeUnmount, onMounted, ref } from 'vue'
import { adminRequest, RequestFailed, SignedOut } from './adminRequest'
import { createPoller, POLL_CONNECTED_MS, POLL_MS } from './pollSchedule'
import { connectRealtime, SignRefused } from './realtimeSocket'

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

export { POLL_CONNECTED_MS, POLL_MS }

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

  let link: { close: () => void } | undefined
  const poller = createPoller({ run: refresh, isLive: () => live.value })

  async function guarded<T>(call: () => Promise<T | null>): Promise<T | null> {
    try {
      return await call()
    } catch (error) {
      if (error instanceof SignedOut) {
        // The session ended: the socket goes with it, then the shell lands on the sign-in.
        link?.close()
        window.location.reload()
      }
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
      sign: async (socketId, channel) => {
        try {
          const body = await adminRequest<{ auth: string }>('POST', config.authEndpoint, {
            body: { socket_id: socketId, channel_name: channel },
            strict: true,
          })

          return body?.auth ?? null
        } catch (error) {
          // 403 and 404 (not our channel, Reverb off) and a signed-out session are final;
          // a 419, a 429, a 5xx or the network are not — they back off and try again.
          if (error instanceof SignedOut || (error instanceof RequestFailed && (error.status === 403 || error.status === 404))) {
            throw new SignRefused()
          }

          throw error
        }
      },
      onEvent: (event, data) => {
        if (event === 'notification.raised' && isRaised(data)) void raised(data)
      },
      onState: (connected) => {
        live.value = connected
        // The poll's pace follows the socket at once, both ways.
        poller.reschedule()
        // Whatever was raised while the socket was down.
        if (connected) void refresh()
      },
    })
  }

  onMounted(() => {
    void refresh()
    poller.start()
    connect()
  })

  onBeforeUnmount(() => {
    poller.stop()
    link?.close()
  })

  return { notifications, unread, live, refresh, markRead, markAllRead }
}
