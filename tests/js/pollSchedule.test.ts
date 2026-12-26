// The bell's poll timing (M7.2 review): the poll slows while the socket is up and
// is back at the short interval the moment it drops — not at the end of the long wait.
import { test } from 'node:test'
import assert from 'node:assert/strict'

import { createPoller, POLL_CONNECTED_MS, POLL_MS } from '../../resources/js/admin/Composables/pollSchedule.ts'

function harness() {
    const timers: { run: () => void; ms: number; cleared: boolean }[] = []
    let live = false
    let runs = 0
    const poller = createPoller({
        run: async () => {
            runs += 1
        },
        isLive: () => live,
        setTimer: (run, ms) => {
            const timer = { run, ms, cleared: false }
            timers.push(timer)
            return timer
        },
        clearTimer: (handle) => {
            ;(handle as { cleared: boolean }).cleared = true
        },
    })

    return { poller, timers, setLive: (value: boolean) => (live = value), runs: () => runs }
}

test('polls every 30 seconds without a socket', () => {
    const { poller, timers } = harness()
    poller.start()

    assert.deepEqual(timers.map((t) => t.ms), [POLL_MS])
})

test('a socket that comes up moves the pending poll to the slow safety-net interval', () => {
    const { poller, timers, setLive } = harness()
    poller.start()
    setLive(true)
    poller.reschedule()

    assert.equal(timers[0].cleared, true)
    assert.equal(timers[1].ms, POLL_CONNECTED_MS)
})

test('a socket that drops returns to the 30 second poll at once, not after the long wait', () => {
    const { poller, timers, setLive } = harness()
    setLive(true)
    poller.start()
    assert.equal(timers[0].ms, POLL_CONNECTED_MS)

    setLive(false)
    poller.reschedule()

    assert.equal(timers[0].cleared, true)
    assert.equal(timers[1].ms, POLL_MS)
})

test('a poll that fires runs once and schedules the next; stop() ends it for good', async () => {
    const { poller, timers, runs } = harness()
    poller.start()
    timers[0].run()
    await new Promise((resolve) => setImmediate(resolve))

    assert.equal(runs(), 1)
    assert.equal(timers.length, 2)

    poller.stop()
    assert.equal(timers[1].cleared, true)
    poller.reschedule()
    assert.equal(timers.length, 2)
})
