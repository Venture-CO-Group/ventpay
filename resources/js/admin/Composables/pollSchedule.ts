// The bell's poll timing, with no Vue and no DOM so `node --test` can drive it.
// Short while there is no socket; a slow safety net while the socket is up; and
// `reschedule()` — called when the socket's state changes — replaces the pending
// timer, so a dropped socket is back at the short interval at once.

export const POLL_MS = 30_000
export const POLL_CONNECTED_MS = 300_000

export type PollerOptions = {
  run: () => Promise<void>
  isLive: () => boolean
  setTimer?: (run: () => void, ms: number) => unknown
  clearTimer?: (handle: unknown) => void
}

export function createPoller(options: PollerOptions): { start: () => void; reschedule: () => void; stop: () => void } {
  const setTimer = options.setTimer ?? ((run: () => void, ms: number): unknown => setTimeout(run, ms))
  const clearTimer = options.clearTimer ?? ((handle: unknown): void => clearTimeout(handle as ReturnType<typeof setTimeout>))

  let timer: unknown = null
  let stopped = false

  function clear(): void {
    if (timer !== null) clearTimer(timer)
    timer = null
  }

  function schedule(): void {
    clear()
    if (stopped) return

    timer = setTimer(() => {
      timer = null
      void options.run().finally(schedule)
    }, options.isLive() ? POLL_CONNECTED_MS : POLL_MS)
  }

  return {
    start: schedule,
    reschedule: schedule,
    stop(): void {
      stopped = true
      clear()
    },
  }
}
