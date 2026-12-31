<script setup>
import { usePage } from '@inertiajs/vue3'
import { computed } from 'vue'

const props = defineProps({ password: { type: String, default: '' } })
const page = usePage()
const labels = computed(() => page.props.ui.password_strength)
const policy = computed(() => page.props.passwordPolicy)
const length = computed(() => [...props.password].length)
const byteLength = computed(() => new TextEncoder().encode(props.password).length)
const meetsLength = computed(() => length.value >= policy.value.minLength)
const meetsLimit = computed(() => byteLength.value <= policy.value.maxBytes)
const score = computed(() => {
    if (!props.password) return 0
    if (!meetsLength.value || !meetsLimit.value || new Set(props.password).size < 5) return 1
    if (/^(.+)\1+$/u.test(props.password) || /password|passwort|qwert[yz]|123456/i.test(props.password)) return 1
    if (length.value < 16) return 2
    return length.value < 20 ? 3 : 4
})
</script>

<template>
    <div class="space-y-2 text-sm text-slate-600 dark:text-slate-400">
        <div v-if="score" class="space-y-1">
            <p aria-live="polite" class="font-medium">{{ labels.levels[score - 1] }}</p>
            <div
                class="grid grid-cols-4 gap-1" role="meter" :aria-label="labels.label"
                :aria-valuemin="0" :aria-valuemax="4" :aria-valuenow="score" :aria-valuetext="labels.levels[score - 1]"
            >
                <div
                    v-for="level in 4" :key="level" aria-hidden="true" class="h-2 rounded"
                    :class="level > score ? 'bg-slate-200 dark:bg-slate-700' : [
                        'bg-red-500', 'bg-amber-500', 'bg-teal-500', 'bg-green-600',
                    ][score - 1]"
                />
            </div>
        </div>
        <ul class="list-disc space-y-1 pl-5">
            <li :class="meetsLength ? 'text-green-700 dark:text-green-300' : ''">
                {{ labels.minimum.replace(':min', policy.minLength) }}
            </li>
            <li :class="!meetsLimit ? 'text-red-700 dark:text-red-300' : ''">
                {{ labels.maximum.replace(':max', policy.maxBytes) }}
            </li>
            <li>{{ labels.recommendation }}</li>
        </ul>
    </div>
</template>
