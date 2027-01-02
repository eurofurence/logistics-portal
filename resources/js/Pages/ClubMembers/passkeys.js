export const supportsPasskeys = Boolean(window.isSecureContext && window.PublicKeyCredential && navigator.credentials)

function decode(value) {
    return Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/')), (character) => character.charCodeAt(0))
}

function encode(value) {
    return btoa(Array.from(new Uint8Array(value), (byte) => String.fromCharCode(byte)).join(''))
        .replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

function descriptors(items = []) {
    return items.map((item) => ({ ...item, id: decode(item.id) }))
}

export async function requestPasskey(options, register = false) {
    const publicKey = { ...options, challenge: decode(options.challenge) }
    if (register) {
        publicKey.user = { ...options.user, id: decode(options.user.id) }
        publicKey.excludeCredentials = descriptors(options.excludeCredentials)
    } else {
        publicKey.allowCredentials = descriptors(options.allowCredentials)
    }

    const credential = register
        ? await navigator.credentials.create({
            publicKey,
            signal: globalThis.AbortSignal?.timeout?.(publicKey.timeout ?? 60_000),
        })
        : await navigator.credentials.get({ publicKey })

    const result = {
        id: credential.id,
        rawId: encode(credential.rawId),
        type: credential.type,
        clientExtensionResults: credential.getClientExtensionResults(),
        response: { clientDataJSON: encode(credential.response.clientDataJSON) },
    }
    if (register) {
        result.response.attestationObject = encode(credential.response.attestationObject)
        result.response.transports = credential.response.getTransports?.() ?? []
    } else {
        result.response.authenticatorData = encode(credential.response.authenticatorData)
        result.response.signature = encode(credential.response.signature)
        result.response.userHandle = credential.response.userHandle ? encode(credential.response.userHandle) : null
    }

    return JSON.stringify(result)
}
