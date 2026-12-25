// The shell's realtime client (M7.2), driven with a fake socket and fake timers:
// no network, no DOM. Runs with `node --test --experimental-strip-types` (`make js-test`).
import { test } from 'node:test'
import assert from 'node:assert/strict'

import { connectRealtime, reconnectDelay, RECONNECT_MAX_MS, SignRefused, type SocketLike } from '../../resources/js/admin/Composables/realtimeSocket.ts'

class FakeSocket implements SocketLike {
    sent: unknown[] = []
    closed = false
    onopen: (() => void) | null = null
    onmessage: ((event: { data: unknown }) => void) | null = null
    onclose: (() => void) | null = null
    onerror: (() => void) | null = null
    readonly url: string
    constructor(url: string) {
        this.url = url
    }
    send(data: string): void {
        this.sent.push(JSON.parse(data))
    }
    close(): void {
        this.closed = true
        this.onclose?.()
    }
    receive(frame: Record<string, unknown>): void {
        this.onmessage?.({ data: JSON.stringify(frame) })
    }
}

const CHANNEL = 'private-ventpay.admin.tenant.test'

function harness(sign: (socketId: string, channel: string) => Promise<string | null> = async () => 'key:signature') {
    const sockets: FakeSocket[] = []
    const timers: { run: () => void; ms: number; cleared: boolean }[] = []
    const events: [string, unknown][] = []
    const states: boolean[] = []

    const link = connectRealtime({
        url: 'wss://pay.example/app',
        key: 'app-key',
        channel: CHANNEL,
        sign,
        onEvent: (event, data) => events.push([event, data]),
        onState: (connected) => states.push(connected),
        createSocket: (url) => {
            const socket = new FakeSocket(url)
            sockets.push(socket)
            return socket
        },
        setTimer: (run, ms) => {
            const timer = { run, ms, cleared: false }
            timers.push(timer)
            return timer
        },
        clearTimer: (handle) => {
            ;(handle as { cleared: boolean }).cleared = true
        },
        random: () => 0,
    })

    return { link, sockets, timers, events, states }
}

const established = (socketId = '1.2') => ({ event: 'pusher:connection_established', data: JSON.stringify({ socket_id: socketId }) })
const flush = () => new Promise((resolve) => setImmediate(resolve))

test('connects to the app key and asks the server to sign the one channel', async () => {
    const asked: [string, string][] = []
    const { sockets } = harness(async (socketId, channel) => {
        asked.push([socketId, channel])
        return 'key:signature'
    })

    assert.equal(sockets[0].url, 'wss://pay.example/app/app-key?protocol=7&client=ventpay-admin&version=1.0.0')

    sockets[0].receive(established('9.8'))
    await flush()

    assert.deepEqual(asked, [['9.8', CHANNEL]])
    assert.deepEqual(sockets[0].sent, [{ event: 'pusher:subscribe', data: { auth: 'key:signature', channel: CHANNEL } }])
})

test('is connected once the subscription succeeded, and hands on events of its channel only', async () => {
    const { sockets, events, states } = harness()
    sockets[0].receive(established())
    await flush()

    sockets[0].receive({ event: 'pusher_internal:subscription_succeeded', channel: CHANNEL, data: '{}' })
    sockets[0].receive({ event: 'notification.raised', channel: CHANNEL, data: JSON.stringify({ id: 'n1', kind: 'payment.outcome_unknown', at: 'x' }) })
    sockets[0].receive({ event: 'notification.raised', channel: 'private-ventpay.admin.other.test', data: JSON.stringify({ id: 'foreign' }) })
    sockets[0].receive({ event: 'pusher:error', channel: CHANNEL, data: '{}' })
    sockets[0].onmessage?.({ data: 'not json' })

    assert.deepEqual(states, [true])
    assert.deepEqual(events, [['notification.raised', { id: 'n1', kind: 'payment.outcome_unknown', at: 'x' }]])
})

test('answers the server ping', () => {
    const { sockets } = harness()
    sockets[0].receive({ event: 'pusher:ping', data: '{}' })

    assert.deepEqual(sockets[0].sent, [{ event: 'pusher:pong', data: {} }])
})

test('a refusal (SignRefused: 403, 404, signed out) closes the socket and does not retry', async () => {
    const { sockets, timers } = harness(async () => {
        throw new SignRefused()
    })
    sockets[0].receive(established())
    await flush()

    assert.equal(sockets[0].closed, true)
    assert.equal(timers.length, 0)
    assert.equal(sockets.length, 1)
})

test('anything else that goes wrong while signing (419, 429, 5xx, network, an empty answer) backs off and retries', async () => {
    for (const failure of [
        async (): Promise<string | null> => {
            throw new Error('network down')
        },
        async (): Promise<string | null> => null,
    ]) {
        const { sockets, timers } = harness(failure)
        sockets[0].receive(established())
        await flush()

        assert.equal(sockets[0].closed, true)
        assert.equal(timers.length, 1)
        timers[0].run()
        assert.equal(sockets.length, 2)
    }
})

test('a success after several failures starts the backoff over at the minimum', async () => {
    let healthy = false
    const { sockets, timers } = harness(async () => {
        if (!healthy) throw new Error('503')
        return 'key:signature'
    })

    for (let i = 0; i < 3; i += 1) {
        sockets[i].receive(established())
        await flush()
        timers[i].run()
    }
    assert.deepEqual(timers.map((t) => t.ms), [500, 1000, 2000])

    healthy = true
    sockets[3].receive(established())
    await flush()
    sockets[3].receive({ event: 'pusher_internal:subscription_succeeded', channel: CHANNEL, data: '{}' })
    sockets[3].close()

    assert.equal(timers[3].ms, 500)
})

test('reconnects with a growing, capped delay, and starts over after a success', async () => {
    const { sockets, timers, states } = harness()

    sockets[0].receive(established())
    await flush()
    sockets[0].receive({ event: 'pusher_internal:subscription_succeeded', channel: CHANNEL, data: '{}' })
    sockets[0].close()

    assert.deepEqual(states, [true, false])
    assert.equal(timers.length, 1)
    timers[0].run()
    assert.equal(sockets.length, 2)

    sockets[1].close()
    sockets[1].onclose?.()
    timers[1].run()
    sockets[2].close()

    assert.ok(timers[2].ms > timers[1].ms)
})

test('close() stops everything and never reconnects', () => {
    const { link, sockets, timers } = harness()
    sockets[0].close()
    link.close()

    assert.equal(timers[0].cleared, true)

    link.close()
    assert.equal(sockets.length, 1)
})

test('the reconnect delay is exponential, capped and jittered', () => {
    assert.equal(reconnectDelay(0, () => 0), 500)
    assert.equal(reconnectDelay(0, () => 1), 1000)
    assert.equal(reconnectDelay(3, () => 1), 8000)
    assert.equal(reconnectDelay(50, () => 1), RECONNECT_MAX_MS)
    assert.ok(reconnectDelay(50, () => 0) >= RECONNECT_MAX_MS / 2)
})
