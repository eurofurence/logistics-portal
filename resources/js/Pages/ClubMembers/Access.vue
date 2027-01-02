<script setup>
import { Link, useForm, usePage } from '@inertiajs/vue3'
import axios from 'axios'
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import PasswordStrength from './PasswordStrength.vue'
import { requestPasskey, supportsPasskeys } from './passkeys'
import PortalField from './PortalField.vue'
import PortalShell from './PortalShell.vue'
import { profileFields, profileValues } from './profileFields'

const props = defineProps({
    mode: { type: String, required: true },
    countries: { type: Object, default: null },
})

const page = usePage()
const ui = computed(() => page.props.ui)
const links = computed(() => page.props.links)
const mode = computed(() => ui.value.access[props.mode])
const needsId = computed(() => props.mode === 'login' || props.mode === 'forgot')
const isChallenge = computed(() => props.mode === 'challenge')
const isRegistration = computed(() => props.mode === 'registration')
const setsPassword = computed(() => isRegistration.value || props.mode === 'activation' || props.mode === 'reset')
const readToken = () => new URLSearchParams(window.location.hash.slice(1)).get('token')
const token = ref(readToken())
const missingToken = computed(() => !needsId.value && !isChallenge.value && !token.value)
const registrationStatus = ref('checking')
let registrationCheck
const passkeyBusy = ref(false)
const passkeyError = ref('')

const form = useForm({
    login_id: '',
    password: '',
    password_confirmation: '',
    token: token.value,
    code: '',
    ...(props.mode === 'forgot' ? { email: '' } : {}),
    ...(isRegistration.value ? profileValues() : {}),
})

const needsResetEmail = computed(() => props.mode === 'forgot' && Boolean(form.errors.email))

watch(() => form.login_id, () => {
    if (props.mode === 'forgot') form.reset('email').clearErrors('email')
})

const invalidToken = computed(() => missingToken.value || form.errors.token || (isRegistration.value && registrationStatus.value === 'invalid'))
const showForm = computed(() => !missingToken.value && (!isRegistration.value || (registrationStatus.value === 'valid' && !form.errors.token)))

async function checkRegistration() {
    registrationCheck?.abort()
    if (!token.value) return

    const request = new AbortController()
    registrationCheck = request
    registrationStatus.value = 'checking'

    try {
        const response = await axios.post(links.value.registrationCheck, { token: token.value }, {
            signal: request.signal,
            timeout: 10000,
        })
        if (!request.signal.aborted) {
            registrationStatus.value = response.status === 204 ? 'valid' : 'unavailable'
        }
    } catch (error) {
        if (!request.signal.aborted) {
            registrationStatus.value = error.response?.status === 422 ? 'invalid' : 'unavailable'
        }
    }
}

function updateRegistrationToken() {
    const nextToken = readToken()
    if (nextToken === token.value) return

    form.cancel()
    form.reset()
    form.clearErrors()
    token.value = nextToken
    form.token = nextToken
    checkRegistration()
}

onMounted(() => {
    if (isRegistration.value) {
        window.addEventListener('hashchange', updateRegistrationToken)
        checkRegistration()
    }
})

onUnmounted(() => {
    window.removeEventListener('hashchange', updateRegistrationToken)
    registrationCheck?.abort()
})

function submit(event) {
    if (!showForm.value) return

    if (isRegistration.value) {
        form.birth_date = new FormData(event.currentTarget).get('birth_date') || null
    }

    const url = props.mode === 'login' ? links.value.authenticate : links.value[props.mode]

    form.post(url, {
        onSuccess: () => {
            if (props.mode === 'forgot') form.reset('email')
        },
        onFinish: () => form.reset('password', 'password_confirmation', 'code'),
    })
}

async function signInWithPasskey() {
    passkeyBusy.value = true
    passkeyError.value = ''
    try {
        const { data: options } = await axios.post(links.value.passkeyOptions)
        const credential = await requestPasskey(options)
        const { data } = await axios.post(links.value.passkeyLogin, { credential })
        window.location.assign(data.redirect)
    } catch (error) {
        if (error.name !== 'NotAllowedError') {
            passkeyError.value = error.response?.data?.errors?.credential?.[0] ?? ui.value.security.passkey_error
        }
    } finally {
        passkeyBusy.value = false
    }
}
</script>

<template>
    <PortalShell :title="mode.title" :wide="isRegistration" :shows-required-fields="showForm && props.mode !== 'email-change'">
        <div class="portal-card">
            <p v-if="mode.description && showForm" class="mb-5 text-sm leading-relaxed text-slate-600 dark:text-slate-400">{{ mode.description }}</p>
            <p v-if="invalidToken" role="alert" class="mb-5 rounded-lg bg-red-50 dark:bg-red-950 p-3 text-sm text-red-800 dark:text-red-200">
                {{ isRegistration ? ui.invalid_registration_link : form.errors.token || ui.invalid_token }}
            </p>
            <template v-else-if="isRegistration">
                <p v-if="registrationStatus === 'checking'" role="status" class="text-sm">{{ ui.checking_registration_link }}</p>
                <div v-else-if="registrationStatus === 'unavailable'" class="space-y-3">
                    <p role="alert" class="text-sm">{{ ui.registration_check_failed }}</p>
                    <button class="portal-link text-sm" type="button" @click="checkRegistration">{{ ui.retry_registration_check }}</button>
                </div>
            </template>
            <form v-if="showForm" class="space-y-4" @submit.prevent="submit">
                <div v-if="isRegistration" class="grid gap-4 sm:grid-cols-2">
                    <PortalField
                        v-for="(config, field) in profileFields" :id="field" :key="field" v-model="form[field]"
                        :label="page.props.fields[field]" :error="form.errors[field]" :options="field === 'country' ? countries : null"
                        :type="field === 'birth_date' ? 'text' : config.type" :autocomplete="config.autocomplete" :required="config.required"
                        :placeholder="field === 'birth_date' ? ui.birth_date_format : null"
                    />
                </div>
                <PortalField
                    v-if="needsId" id="login_id" v-model="form.login_id" :label="ui.login_id"
                    :error="form.errors.login_id" autocomplete="username" required
                />
                <PortalField
                    v-if="needsResetEmail" id="email" v-model="form.email" :label="page.props.fields.email"
                    :error="form.errors.email" type="email" autocomplete="email" required
                />
                <PortalField
                    v-if="props.mode === 'login' || setsPassword" id="password" v-model="form.password"
                    :label="setsPassword ? ui.new_password : ui.password" :error="form.errors.password"
                    type="password" :autocomplete="setsPassword ? 'new-password' : 'current-password'" required
                />
                <PasswordStrength v-if="setsPassword" :password="form.password" />
                <PortalField
                    v-if="setsPassword" id="password_confirmation" v-model="form.password_confirmation"
                    :label="ui.confirm_password" :error="form.errors.password_confirmation"
                    type="password" autocomplete="new-password" required
                />
                <PortalField
                    v-if="isChallenge" id="code" v-model="form.code" :label="ui.security.code"
                    :error="form.errors.code" autocomplete="one-time-code" required
                />
                <button class="portal-button w-full" type="submit" :disabled="form.processing || passkeyBusy">{{ mode.submit }}</button>
            </form>
            <div v-if="props.mode === 'login' && supportsPasskeys" class="mt-4">
                <button type="button" class="portal-link text-sm enabled:cursor-pointer" :disabled="passkeyBusy || form.processing" @click="signInWithPasskey">
                    {{ ui.security.sign_in_passkey }}
                </button>
                <p v-if="passkeyError" role="alert" class="mt-2 text-sm text-red-700 dark:text-red-300">{{ passkeyError }}</p>
            </div>
            <div class="mt-5 text-sm">
                <Link v-if="props.mode === 'login'" class="portal-link" :href="links.forgot">{{ ui.forgot_password }}</Link>
                <Link v-else class="portal-link" :href="links.login">{{ ui.back_to_login }}</Link>
            </div>
        </div>
    </PortalShell>
</template>
