// The shell's realtime link (M7.2): a minimal client for the Pusher protocol
// that Reverb speaks — connect, get a socket id, have the server sign the
// subscription to ONE private channel, listen. Written out here, in forty
// lines of protocol, because the alternative is two new dependencies for a
// single channel.
//
// No DOM and no framework in this file: the socket, the timers and the signing
// call are handed in, so a plain `node --test` can drive it. It holds no
// credential — the server signs the subscription from the admin session
// (the ventSSO identity) — and it never gives up the polling: the bell keeps
// asking, only less often while this is connected.

export type SocketLike = {
  send(data: string): void
  close(): void
  onopen: (() => void) | null
  onmessage: ((event: { data: unknown }) => void) | null
  onclose: (() => void) | null
  onerror: (() => void) | null
}

export type RealtimeOptions = {
  /** `ws(s)://host/app`, without the key. */
  url: string
  key: string
  /** The private channel, with its `private-` prefix. */
  channel: string
  /**
   * The server signs. Throw `SignRefused` for a PERMANENT no (not signed in, wrong channel, Reverb
   * off: 401, 403, 404). Anything else — a 419, a 429, a 5xx, the network, an empty answer — is
   * a hiccup, and goes to backoff.
   */
  sign: (socketId: string, channel: string) => Promise<string | null>
  onEvent: (event: string, data: unknown) => void
  onState?: (connected: boolean) => void
  createSocket?: (url: string) => SocketLike
  /** Test seams. */
  setTimer?: (run: () => void, ms: number) => unknown
  clearTimer?: (handle: unknown) => void
  random?: () => number
}

/** The server's permanent refusal of a subscription: do not try again. */
export class SignRefused extends Error {}

export const RECONNECT_MIN_MS = 1_000
export const RECONNECT_MAX_MS = 60_000

/** Exponential, capped, and jittered so a restart of Reverb is not a stampede. */
export function reconnectDelay(attempt: number, random: () => number = Math.random): number {
  const ceiling = Math.min(RECONNECT_MAX_MS, RECONNECT_MIN_MS * 2 ** Math.max(0, attempt))

  return Math.round(ceiling / 2 + (random() * ceiling) / 2)
}

function parse(raw: unknown): { event?: string; channel?: string; data?: unknown } | null {
  if (typeof raw !== 'string') return null

  try {
    const message = JSON.parse(raw) as { event?: string; channel?: string; data?: unknown }

    return typeof message === 'object' && message !== null ? message : null
  } catch {
    return null
  }
}

// Pusher sends `data` as a JSON string inside the JSON message.
function payloadOf(data: unknown): unknown {
  if (typeof data !== 'string') return data

  try {
    return JSON.parse(data)
  } catch {
    return null
  }
}

export function connectRealtime(options: RealtimeOptions): { close: () => void } {
  const createSocket = options.createSocket ?? ((url: string): SocketLike => new WebSocket(url) as unknown as SocketLike)
  const setTimer = options.setTimer ?? ((run: () => void, ms: number): unknown => setTimeout(run, ms))
  const clearTimer = options.clearTimer ?? ((handle: unknown): void => clearTimeout(handle as ReturnType<typeof setTimeout>))
  const random = options.random ?? Math.random

  let socket: SocketLike | null = null
  let timer: unknown = null
  let attempt = 0
  let closed = false
  let refused = false
  let connected = false

  function state(next: boolean): void {
    if (connected === next) return
    connected = next
    options.onState?.(next)
  }

  async function subscribe(current: SocketLike, socketId: string): Promise<void> {
    let signature: string | null = null

    try {
      signature = await options.sign(socketId, options.channel)
    } catch (error) {
      // A refusal is an answer, not an outage: no retry storm against a server that said
      // no. The bell goes on polling. Every other failure is a hiccup: the socket closes
      // and the ordinary backoff brings it back.
      if (error instanceof SignRefused) refused = true
      signature = null
    }

    if (closed || socket !== current) return

    if (signature === null) {
      current.close()

      return
    }

    current.send(JSON.stringify({ event: 'pusher:subscribe', data: { auth: signature, channel: options.channel } }))
  }

  function open(): void {
    const current = createSocket(`${options.url}/${options.key}?protocol=7&client=ventpay-admin&version=1.0.0`)
    socket = current

    current.onmessage = (message) => {
      const frame = parse(message.data)
      if (frame === null || typeof frame.event !== 'string') return

      switch (frame.event) {
        case 'pusher:connection_established': {
          const socketId = (payloadOf(frame.data) as { socket_id?: string } | null)?.socket_id
          if (typeof socketId === 'string') void subscribe(current, socketId)
          break
        }
        case 'pusher_internal:subscription_succeeded':
          if (frame.channel === options.channel) {
            attempt = 0
            state(true)
          }
          break
        case 'pusher:ping':
          current.send(JSON.stringify({ event: 'pusher:pong', data: {} }))
          break
        default:
          // Only events of OUR channel, and never the protocol's own.
          if (frame.channel === options.channel && !frame.event.startsWith('pusher')) {
            options.onEvent(frame.event, payloadOf(frame.data))
          }
      }
    }

    current.onclose = () => {
      if (socket !== current) return
      socket = null
      state(false)

      if (closed || refused) return

      timer = setTimer(open, reconnectDelay(attempt, random))
      attempt += 1
    }

    current.onerror = () => current.close()
  }

  open()

  return {
    close(): void {
      closed = true
      if (timer !== null) clearTimer(timer)
      const current = socket
      socket = null
      state(false)
      current?.close()
    },
  }
}
