<script setup>
import { usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { computed, ref, shallowRef } from 'vue'
import PortalField from './PortalField.vue'
import { requestPasskey, supportsPasskeys } from './passkeys'

const props = defineProps({
    hasAuthenticator: Boolean,
    passkeys: { type: Array, required: true },
    links: { type: Object, required: true },
})

const page = usePage()
const ui = computed(() => page.props.ui)
const labels = computed(() => ui.value.security)
const authenticatorEnabled = ref(props.hasAuthenticator)
const passkeys = ref([...props.passkeys])
const password = ref('')
const authorizationCode = ref('')
const setupCode = ref('')
const passkeyName = ref('')
const passkeyOptions = shallowRef(null)
const registeringPasskey = ref(false)
const setup = ref(null)
const recoveryCodes = ref([])
const busy = ref(false)
const errors = ref({})
const status = ref('')
const credentialConfirmationHint = computed(() => {
    if (!password.value) return labels.value.confirm_password_hint
    if (authenticatorEnabled.value && !authorizationCode.value) return labels.value.confirm_code_hint
    return ''
})

function credentials() {
    return { current_password: password.value, code: authorizationCode.value }
}

function reportCredentialsValidity() {
    const passwordField = document.getElementById('security-password')
    const codeField = document.getElementById('security-code')

    return passwordField?.reportValidity() && (!codeField || codeField.reportValidity())
}

async function run(operation) {
    busy.value = true
    errors.value = {}
    status.value = ''
    try {
        await operation()
    } catch (error) {
        if (error.response?.status === 401) {
            window.location.assign(page.props.links.login)
        } else if (error.name !== 'NotAllowedError') {
            errors.value = error.response?.data?.errors ?? { request: [labels.value.request_error] }
        }
    } finally {
        busy.value = false
        password.value = ''
        authorizationCode.value = ''
        setupCode.value = ''
    }
}

function addPasskey() {
    if (busy.value || (!passkeyOptions.value && !reportCredentialsValidity())) return

    return run(async () => {
        if (!passkeyOptions.value) {
            const { data: options } = await axios.post(props.links.passkeyOptions, credentials(), { timeout: 30_000 })
            passkeyOptions.value = options
            if (navigator.userActivation?.isActive === false) return
        }

        const name = passkeyName.value
        registeringPasskey.value = true
        let credential
        try {
            credential = await requestPasskey(passkeyOptions.value, true)
            passkeyOptions.value = null
        } catch (error) {
            if (error.name !== 'NotAllowedError') passkeyOptions.value = null
            errors.value = { passkey: [labels.value.passkey_registration_failed] }
            return
        } finally {
            registeringPasskey.value = false
        }

        const { data } = await axios.post(props.links.passkeys, { name, credential })
        passkeys.value.push(data)
        passkeyName.value = ''
        status.value = labels.value.passkey_added
    })
}

function removePasskey(passkey) {
    if (busy.value || !reportCredentialsValidity()) return

    return run(async () => {
        const { data } = await axios.delete(`${props.links.passkeys}/${passkey.id}`, { data: credentials() })
        passkeys.value = passkeys.value.filter(({ id }) => id !== passkey.id)
        status.value = data.message
    })
}

function startAuthenticator() {
    if (busy.value || !reportCredentialsValidity()) return

    return run(async () => {
        const { data } = await axios.post(props.links.authenticatorSetup, credentials())
        setup.value = data
    })
}

function enableAuthenticator() {
    return run(async () => {
        const { data } = await axios.post(props.links.authenticator, { code: setupCode.value })
        setup.value = null
        authenticatorEnabled.value = true
        recoveryCodes.value = data.codes
        status.value = labels.value.authenticator_enabled
    })
}

function disableAuthenticator() {
    if (busy.value || !reportCredentialsValidity()) return

    return run(async () => {
        const { data } = await axios.delete(props.links.authenticator, { data: credentials() })
        authenticatorEnabled.value = false
        recoveryCodes.value = []
        status.value = data.message
    })
}
</script>

<template>
    <section class="portal-card space-y-6" aria-labelledby="portal-security">
        <h2 id="portal-security" class="text-xl font-semibold">{{ labels.title }}</h2>

        <p v-if="status" role="status" class="text-sm text-green-700 dark:text-green-300">{{ status }}</p>
        <div v-if="Object.keys(errors).length" role="alert" class="space-y-1 text-sm text-red-700 dark:text-red-300">
            <p v-for="(messages, field) in errors" :key="field">{{ messages[0] }}</p>
        </div>

        <fieldset class="space-y-3" :disabled="busy">
            <legend class="mb-2 text-sm font-semibold">{{ labels.confirm_changes }}</legend>
            <PortalField id="security-password" v-model="password" :label="ui.current_password" type="password" autocomplete="current-password" required />
            <PortalField
                v-if="authenticatorEnabled" id="security-code" v-model="authorizationCode"
                :label="labels.code" autocomplete="one-time-code" required
            />
        </fieldset>

        <div class="space-y-3 border-t border-slate-200 pt-5 dark:border-slate-700">
            <h3 class="font-semibold">{{ labels.passkeys }}</h3>
            <ul v-if="passkeys.length" class="divide-y divide-slate-200 dark:divide-slate-700">
                <li v-for="passkey in passkeys" :key="passkey.id" class="flex items-center justify-between gap-3 py-2 text-sm">
                    <span class="min-w-0 break-all">{{ passkey.name }}</span>
                    <button
                        type="button" class="portal-link shrink-0 enabled:cursor-pointer" :disabled="busy"
                        :aria-label="`${labels.remove_passkey} ${passkey.name}`"
                        :aria-describedby="credentialConfirmationHint ? 'passkey-removal-hint' : undefined"
                        @click="removePasskey(passkey)"
                    >{{ labels.remove_passkey }}</button>
                </li>
            </ul>
            <p v-if="passkeys.length && credentialConfirmationHint" id="passkey-removal-hint" class="text-sm text-slate-600 dark:text-slate-400">
                {{ credentialConfirmationHint }}
            </p>
            <form v-if="supportsPasskeys" class="space-y-3" @submit.prevent="addPasskey">
                <PortalField id="passkey-name" v-model="passkeyName" :label="labels.passkey_name" maxlength="100" required />
                <button class="portal-button" type="submit" :disabled="busy">
                    {{ passkeyOptions ? labels.open_passkey_prompt : labels.add_passkey }}
                </button>
                <p v-if="registeringPasskey" role="status" class="text-sm">{{ labels.passkey_registration_busy }}</p>
            </form>
            <p v-else class="text-sm text-slate-600 dark:text-slate-400">{{ labels.passkeys_unavailable }}</p>
        </div>

        <div class="space-y-3 border-t border-slate-200 pt-5 dark:border-slate-700">
            <h3 class="font-semibold">{{ labels.authenticator }}</h3>
            <form v-if="setup" class="space-y-3" @submit.prevent="enableAuthenticator">
                <p class="text-sm text-slate-600 dark:text-slate-400">{{ labels.scan }}</p>
                <img :src="setup.qr" :alt="labels.qr" width="200" height="200" class="rounded bg-white">
                <p class="break-all font-mono text-sm">{{ setup.secret }}</p>
                <PortalField id="setup-code" v-model="setupCode" :label="labels.setup_code" autocomplete="one-time-code" required />
                <div class="flex items-center gap-4">
                    <button class="portal-button" type="submit" :disabled="busy">{{ labels.enable_authenticator }}</button>
                    <button class="portal-link text-sm" type="button" :disabled="busy" @click="setup = null">{{ labels.cancel_setup }}</button>
                </div>
            </form>
            <button
                v-else-if="authenticatorEnabled" type="button" class="portal-link text-sm"
                :disabled="busy"
                :aria-describedby="credentialConfirmationHint ? 'authenticator-confirmation-hint' : undefined"
                @click="disableAuthenticator"
            >{{ labels.disable_authenticator }}</button>
            <button
                v-else type="button" class="portal-button" :disabled="busy"
                :aria-describedby="credentialConfirmationHint ? 'authenticator-confirmation-hint' : undefined"
                @click="startAuthenticator"
            >
                {{ labels.setup_authenticator }}
            </button>
            <p v-if="!setup && credentialConfirmationHint" id="authenticator-confirmation-hint" class="text-sm text-slate-600 dark:text-slate-400">
                {{ credentialConfirmationHint }}
            </p>
            <div v-if="recoveryCodes.length" class="space-y-2 rounded-lg bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100">
                <h4 class="font-semibold">{{ labels.recovery_codes }}</h4>
                <p>{{ labels.save_recovery_codes }}</p>
                <ul class="grid gap-1 font-mono sm:grid-cols-2">
                    <li v-for="code in recoveryCodes" :key="code">{{ code }}</li>
                </ul>
            </div>
        </div>
    </section>
</template>
