// The words of the document page's "revoke public link" button (M7.7): which toast a
// redirect's flash or a refusal's status earns. No Vue, no DOM — `node --test` drives it.
import { test } from 'node:test'
import assert from 'node:assert/strict'

import { newRevokeKey, outcomeOfFlash, outcomeOfRefusal } from '../../resources/js/admin/Composables/publicLinkRevoke.ts'

test('a revoke that withdrew a link is a success; one with nothing live is a neutral note, not an error', () => {
    assert.deepEqual(outcomeOfFlash(1), { variant: 'success', key: 'done' })
    assert.deepEqual(outcomeOfFlash(3), { variant: 'success', key: 'done' })
    // Idempotent end state: nothing live to withdraw is the same end state.
    assert.deepEqual(outcomeOfFlash(0), { variant: 'info', key: 'nothing' })
})

test('no flash means no toast: a plain visit announces nothing', () => {
    assert.equal(outcomeOfFlash(null), null)
    assert.equal(outcomeOfFlash(undefined), null)
})

test('every refusal gets words, and an unknown status the generic ones', () => {
    assert.deepEqual(outcomeOfRefusal(403), { variant: 'danger', key: 'forbidden' })
    assert.deepEqual(outcomeOfRefusal(404), { variant: 'danger', key: 'missing' })
    assert.deepEqual(outcomeOfRefusal(401), { variant: 'danger', key: 'signedOut' })
    assert.deepEqual(outcomeOfRefusal(419), { variant: 'danger', key: 'signedOut' })
    assert.deepEqual(outcomeOfRefusal(409), { variant: 'danger', key: 'busy' })
    assert.deepEqual(outcomeOfRefusal(500), { variant: 'danger', key: 'failed' })
    assert.deepEqual(outcomeOfRefusal(0), { variant: 'danger', key: 'failed' })
})

test('the idempotency key is a fresh uuid per intention', () => {
    const a = newRevokeKey()
    const b = newRevokeKey()

    assert.match(a, /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/)
    assert.notEqual(a, b)
})
