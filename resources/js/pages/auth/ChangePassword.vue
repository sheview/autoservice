<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import AuthBrandLayout from '@/layouts/auth/AuthBrandLayout.vue';
import { t } from '@/lib/i18n';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { Building2, Circle, CircleCheck, Eye, EyeOff, KeyRound, LoaderCircle, Lock, Mail } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * Change the password from the sign-in page, not signed in: the email, the password in use, the
 * new one (checked as it is typed against the same rules the server applies) twice. Back to sign-in
 * with the new one. "Forgot password" is here, for those who no longer know the one in use.
 */
defineProps<{ canResetPassword: boolean }>();

const form = useForm({
    email: '',
    current_password: '',
    password: '',
    password_confirmation: '',
});

const showPassword = ref(false);

// The server's rule (Password::defaults and a digit), shown ticked as it is met.
const rules = computed(() => [
    { key: 'length', ok: form.password.length >= 8 },
    { key: 'upper', ok: /\p{Lu}/u.test(form.password) },
    { key: 'lower', ok: /\p{Ll}/u.test(form.password) },
    { key: 'number', ok: /\p{N}/u.test(form.password) },
    { key: 'symbol', ok: /[\p{Z}\p{S}\p{P}]/u.test(form.password) },
]);
const mismatch = computed(() => form.password_confirmation !== '' && form.password !== form.password_confirmation);
const ready = computed(
    () => form.email !== '' && form.current_password !== '' && rules.value.every((r) => r.ok) && !mismatch.value && form.password_confirmation !== '',
);

const trust = ['secure', 'roles', 'approval', 'audit'];

const submit = () =>
    form.post(route('password.change.store'), {
        onFinish: () => form.reset('current_password', 'password', 'password_confirmation'),
    });

const field =
    'h-12 w-full rounded-xl border border-slate-200 bg-slate-50 pl-10 pr-4 text-sm text-slate-900 placeholder:text-slate-400 focus:border-violet-500 focus:bg-white focus:outline-none focus:ring-4 focus:ring-violet-100';
</script>

<template>
    <AuthBrandLayout>
        <Head :title="t('auth.change_title')" />

        <div class="w-full max-w-md rounded-3xl bg-white p-8 shadow-xl shadow-slate-200/70 ring-1 ring-slate-100 sm:p-10">
            <div class="flex flex-col items-center text-center">
                <div class="flex h-14 w-14 items-center justify-center rounded-2xl bg-violet-50 text-violet-600">
                    <Building2 class="h-7 w-7" />
                </div>
                <h1 class="mt-5 text-2xl font-bold text-slate-900">{{ t('auth.change_title') }}</h1>
                <p class="mt-1 text-sm text-slate-500">{{ t('auth.change_subtitle') }}</p>
            </div>

            <form class="mt-8 space-y-5" @submit.prevent="submit">
                <div>
                    <label for="email" class="mb-1.5 block text-sm font-medium text-slate-700">{{ t('auth.username') }}</label>
                    <div class="relative">
                        <Mail class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                        <input
                            id="email"
                            v-model="form.email"
                            type="email"
                            required
                            autofocus
                            autocomplete="username"
                            placeholder="email@example.com"
                            :class="field"
                        />
                    </div>
                    <InputError :message="form.errors.email" class="mt-1.5" />
                </div>

                <div>
                    <label for="current_password" class="mb-1.5 block text-sm font-medium text-slate-700">{{ t('auth.current_password') }}</label>
                    <div class="relative">
                        <Lock class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                        <input
                            id="current_password"
                            v-model="form.current_password"
                            type="password"
                            required
                            autocomplete="current-password"
                            :placeholder="t('auth.current_placeholder')"
                            :class="field"
                        />
                    </div>
                    <InputError :message="form.errors.current_password" class="mt-1.5" />
                </div>

                <div>
                    <label for="password" class="mb-1.5 block text-sm font-medium text-slate-700">{{ t('auth.new_password') }}</label>
                    <div class="relative">
                        <KeyRound class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                        <input
                            id="password"
                            v-model="form.password"
                            :type="showPassword ? 'text' : 'password'"
                            required
                            autocomplete="new-password"
                            :placeholder="t('auth.new_placeholder')"
                            :class="[field, 'pr-11']"
                        />
                        <button
                            type="button"
                            class="absolute right-2 top-1/2 flex h-8 w-8 -translate-y-1/2 items-center justify-center rounded-lg text-slate-400 hover:text-slate-600"
                            :aria-label="showPassword ? t('auth.hide_password') : t('auth.show_password')"
                            @click="showPassword = !showPassword"
                        >
                            <EyeOff v-if="showPassword" class="h-4 w-4" />
                            <Eye v-else class="h-4 w-4" />
                        </button>
                    </div>
                    <ul class="mt-2 grid grid-cols-1 gap-x-4 gap-y-1 text-xs sm:grid-cols-2">
                        <li
                            v-for="rule in rules"
                            :key="rule.key"
                            class="flex items-center gap-1.5"
                            :class="rule.ok ? 'text-green-600' : 'text-slate-500'"
                        >
                            <CircleCheck v-if="rule.ok" class="h-3.5 w-3.5 shrink-0" />
                            <Circle v-else class="h-3.5 w-3.5 shrink-0" />
                            {{ t(`auth.rules.${rule.key}`) }}
                        </li>
                    </ul>
                    <InputError :message="form.errors.password" class="mt-1.5" />
                </div>

                <div>
                    <label for="password_confirmation" class="mb-1.5 block text-sm font-medium text-slate-700">{{
                        t('auth.confirm_password')
                    }}</label>
                    <div class="relative">
                        <KeyRound class="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                        <input
                            id="password_confirmation"
                            v-model="form.password_confirmation"
                            :type="showPassword ? 'text' : 'password'"
                            required
                            autocomplete="new-password"
                            :placeholder="t('auth.confirm_placeholder')"
                            :class="field"
                        />
                    </div>
                    <InputError :message="mismatch ? t('auth.mismatch') : form.errors.password_confirmation" class="mt-1.5" />
                </div>

                <button
                    type="submit"
                    :disabled="form.processing || !ready"
                    class="flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-gradient-to-r from-violet-600 to-indigo-500 text-sm font-semibold text-white shadow-lg shadow-violet-500/30 transition hover:from-violet-700 hover:to-indigo-600 disabled:cursor-not-allowed disabled:opacity-60"
                >
                    <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                    <KeyRound v-else class="h-4 w-4" />
                    {{ t('auth.change_button') }}
                </button>
            </form>

            <div class="mt-5 flex flex-col items-center gap-3 text-sm">
                <Link v-if="canResetPassword" :href="route('password.request')" class="font-semibold text-violet-600 hover:text-violet-700">
                    {{ t('auth.forgot') }}
                </Link>
                <Link :href="route('login')" class="font-semibold text-slate-600 hover:text-violet-700">{{ t('auth.back_to_login') }}</Link>
            </div>

            <div class="mt-8 grid grid-cols-2 gap-x-4 gap-y-2 border-t border-slate-100 pt-6">
                <div v-for="item in trust" :key="item" class="flex items-center gap-1.5 text-xs text-slate-500">
                    <CircleCheck class="h-3.5 w-3.5 shrink-0 text-violet-500" />
                    {{ t(`auth.change_trust.${item}`) }}
                </div>
            </div>
            <p class="mt-6 text-center text-xs text-slate-400">{{ t('auth.no_account_short') }}</p>
        </div>
    </AuthBrandLayout>
</template>
