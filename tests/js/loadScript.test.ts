// The hosted onboarding page's script loader (Connect V5a review, SHOULD 2).
// No DOM library in the repo: a fake document with just what the loader
// touches. Runs with `node --test --experimental-strip-types` (`make js-test`).
import { test } from 'node:test'
import assert from 'node:assert/strict'

import { loadScript, takeOnce } from '../../resources/js/onboarding/providers/types.ts'

type Listener = () => void

class FakeScript {
    src = ''
    async = false
    removed = false
    listeners: Record<string, Listener[]> = {}
    readonly doc: FakeDocument
    constructor(doc: FakeDocument) {
        this.doc = doc
    }
    addEventListener(type: string, listener: Listener): void {
        ;(this.listeners[type] ??= []).push(listener)
    }
    fire(type: string): void {
        for (const l of this.listeners[type] ?? []) l()
    }
    remove(): void {
        this.removed = true
        this.doc.scripts = this.doc.scripts.filter((s) => s !== this)
    }
}

class FakeDocument {
    scripts: FakeScript[] = []
    head = { appendChild: (s: FakeScript) => void this.scripts.push(s) }
    createElement(): FakeScript {
        return new FakeScript(this)
    }
    querySelector(): FakeScript | null {
        return this.scripts[0] ?? null
    }
}

const SRC = 'https://loader.example/v1.js'

test('a failed load removes its script, and the next attempt loads afresh', async () => {
    const doc = new FakeDocument()
    const first = loadScript(SRC, () => false, doc as unknown as Document)
    const script = doc.scripts[0]
    script.fire('error')
    await assert.rejects(first)
    assert.equal(script.removed, true)
    assert.equal(doc.scripts.length, 0)

    const second = loadScript(SRC, () => true, doc as unknown as Document)
    assert.equal(doc.scripts.length, 1)
    doc.scripts[0].fire('load')
    await second
})

test('an existing script counts only once its loader is there', async () => {
    const doc = new FakeDocument()
    const stale = new FakeScript(doc)
    doc.scripts.push(stale)

    let loaded = false
    const loading = loadScript(SRC, () => loaded, doc as unknown as Document)
    // Not resolved on the stale element: it is replaced by a fresh one.
    assert.equal(stale.removed, true)
    assert.equal(doc.scripts.length, 1)
    loaded = true
    doc.scripts[0].fire('load')
    await loading

    const fresh = new FakeDocument()
    fresh.scripts.push(new FakeScript(fresh))
    await loadScript(SRC, () => true, fresh as unknown as Document)
    assert.equal(fresh.scripts.length, 1)
})

test('a script that loads without its global is a failure', async () => {
    const doc = new FakeDocument()
    const loading = loadScript(SRC, () => false, doc as unknown as Document)
    doc.scripts[0].fire('load')
    await assert.rejects(loading)
    assert.equal(doc.scripts.length, 0)
})

test('an unused secret is handed out once, and only before it expires', () => {
    const now = 1_000
    const holder = { value: { s: 'secret-1', e: now + 60 } as { s: string; e: number } | null }
    assert.equal(takeOnce(holder, now), 'secret-1')
    assert.equal(takeOnce(holder, now), null)

    const expired = { value: { s: 'secret-2', e: now + 5 } as { s: string; e: number } | null }
    assert.equal(takeOnce(expired, now), null)
    assert.equal(expired.value, null)
})
