import assert from 'node:assert/strict';
import test from 'node:test';

test('starts member passkey registration with a bounded device request and propagates cancellation', async (t) => {
    const originalNavigator = Object.getOwnPropertyDescriptor(globalThis, 'navigator');
    const originalWindow = Object.getOwnPropertyDescriptor(globalThis, 'window');
    Object.defineProperty(globalThis, 'window', {
        configurable: true,
        value: { isSecureContext: true, PublicKeyCredential: class {} },
    });
    const cancellation = new DOMException('Cancelled', 'NotAllowedError');
    let createCalls = 0;
    Object.defineProperty(globalThis, 'navigator', {
        configurable: true,
        value: {
            credentials: {
                async create({ publicKey, signal }) {
                    createCalls++;
                    assert.equal(publicKey.timeout, 60_000);
                    assert.ok(signal instanceof AbortSignal);
                    throw cancellation;
                },
            },
        },
    });
    t.after(() => {
        for (const [property, descriptor] of [['navigator', originalNavigator], ['window', originalWindow]]) {
            if (descriptor) {
                Object.defineProperty(globalThis, property, descriptor);
            } else {
                delete globalThis[property];
            }
        }
    });

    const { requestPasskey } = await import('../../resources/js/Pages/ClubMembers/passkeys.js');

    await assert.rejects(requestPasskey({
        challenge: 'AQ',
        user: { id: 'Ag' },
        timeout: 60_000,
    }, true), cancellation);
    assert.equal(createCalls, 1);
});
