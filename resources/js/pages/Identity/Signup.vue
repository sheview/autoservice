<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import InputError from '@/components/InputError.vue';
import TurnstileWidget from '@/components/TurnstileWidget.vue';
import AuthBrandLayout from '@/layouts/auth/AuthBrandLayout.vue';
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { CircleAlert, CircleCheck, Clock, LoaderCircle } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * Asking for an account of a company: the e-mail, the code sent to it, and only then whether there
 * is an account already. The form is shown to people who have none in this company.
 */
const props = defineProps<{
    company: string | null;
    step: 'company' | 'email' | 'code' | 'account' | 'not_found';
    email: string | null;
    account: {
        state: 'active' | 'blocked' | 'pending' | 'other_company' | 'none';
        login_email: string | null;
        name: string | null;
        requested_at: string | null;
    } | null;
    captcha: string | null;
}>();

const page = usePage<SharedData>();
const errors = computed(() => page.props.errors as Record<string, string>);
// The page's own address (/signup or /t/{code}/signup): every step is sent under it.
const base = () => window.location.pathname.replace(/\/+$/, '');

const companyCode = ref('');
const openCompany = () => router.visit(route('identity.signup.path.show', { code: companyCode.value.trim() }));

const emailForm = useForm({ email: '', 'cf-turnstile-response': '' });
// The widget's token is good for one try: a new widget after each.
const captchaKey = ref(0);
const sendCode = () =>
    emailForm.post(`${base()}/code`, {
        onError: () => {
            emailForm['cf-turnstile-response'] = '';
            captchaKey.value++;
        },
    });

const codeForm = useForm({ pin: '' });
const verify = () => codeForm.post(`${base()}/verify`, { onFinish: () => codeForm.reset() });
const restart = () => router.post(`${base()}/restart`);

const canAsk = computed(() => props.account?.state === 'none' || props.account?.state === 'other_company');
const form = useForm({ name: props.account?.name ?? '', phone: '', position: '', consent: false });
const submit = () => form.post(base());

const input =
    'h-12 w-full rounded-xl border border-slate-200 bg-white px-4 text-sm text-slate-900 placeholder:text-slate-400 focus:border-[#6d5ce7] focus:outline-none focus:ring-4 focus:ring-[#6d5ce7]/15';
const label = 'mb-1.5 block text-xs font-semibold text-slate-600';
const button =
    'flex h-12 w-full items-center justify-center gap-2 rounded-xl bg-gradient-to-r from-[#6d5ce7] to-[#8b5cf6] text-sm font-semibold text-white shadow-lg shadow-violet-500/30 transition hover:brightness-110 disabled:cursor-not-allowed disabled:opacity-60';
const plain =
    'flex h-12 w-full items-center justify-center rounded-xl border border-slate-200 bg-white text-sm font-medium text-slate-700 transition hover:bg-slate-50';
</script>

<template>
    <AuthBrandLayout>
        <Head :title="t('signup.title')" />

        <div class="w-full max-w-md rounded-[22px] border border-slate-200/70 bg-white p-7 shadow-[0_20px_60px_-15px_rgba(15,23,42,0.25)] sm:p-8">
            <div class="flex flex-col items-center text-center">
                <AppLogoIcon class="h-16 w-16 rounded-2xl" />
                <h1 class="mt-4 text-2xl font-bold text-slate-800">{{ t('signup.title') }}</h1>
                <p v-if="company" class="mt-1.5 text-sm text-slate-500">{{ t('signup.for_company', { company }) }}</p>
            </div>

            <div class="mt-6">
                <p v-if="step === 'not_found'" class="rounded-lg bg-slate-50 px-4 py-3 text-center text-sm text-slate-600">
                    {{ t('signup.not_found') }}
                </p>

                <form v-else-if="step === 'company'" class="space-y-5" @submit.prevent="openCompany">
                    <div>
                        <label for="company_code" :class="label">{{ t('signup.company_code') }}</label>
                        <input
                            id="company_code"
                            v-model="companyCode"
                            :class="input"
                            required
                            inputmode="numeric"
                            pattern="\s*[0-9]{1,10}\s*"
                            autofocus
                        />
                        <p class="mt-1.5 text-xs text-slate-500">{{ t('signup.company_hint') }}</p>
                    </div>
                    <button type="submit" :class="button">{{ t('signup.continue') }}</button>
                </form>

                <form v-else-if="step === 'email'" class="space-y-5" @submit.prevent="sendCode">
                    <div>
                        <label for="email" :class="label">{{ t('auth.email') }}</label>
                        <input
                            id="email"
                            v-model="emailForm.email"
                            :class="input"
                            type="email"
                            required
                            maxlength="255"
                            autofocus
                            autocomplete="email"
                            placeholder="email@example.com"
                        />
                        <p class="mt-1.5 text-xs text-slate-500">{{ t('signup.email_hint') }}</p>
                        <InputError :message="errors.email" class="mt-1.5" />
                    </div>
                    <TurnstileWidget v-if="captcha" :key="captchaKey" v-model="emailForm['cf-turnstile-response']" :site-key="captcha" />
                    <InputError :message="errors.captcha" />
                    <button type="submit" :disabled="emailForm.processing" :class="button">
                        <LoaderCircle v-if="emailForm.processing" class="h-4 w-4 animate-spin" />{{ t('signup.send_code') }}
                    </button>
                </form>

                <form v-else-if="step === 'code'" class="space-y-5" @submit.prevent="verify">
                    <p class="rounded-lg bg-violet-50 px-4 py-3 text-sm text-violet-900">{{ t('signup.code_sent', { email: email ?? '' }) }}</p>
                    <div>
                        <label for="pin" :class="label">{{ t('signup.code') }}</label>
                        <input
                            id="pin"
                            v-model="codeForm.pin"
                            :class="[input, 'text-center font-mono text-xl tracking-[0.4em]']"
                            required
                            inputmode="numeric"
                            maxlength="7"
                            autofocus
                            autocomplete="one-time-code"
                        />
                        <InputError :message="errors.pin" class="mt-1.5" />
                    </div>
                    <button type="submit" :disabled="codeForm.processing" :class="button">
                        <LoaderCircle v-if="codeForm.processing" class="h-4 w-4 animate-spin" />{{ t('signup.verify') }}
                    </button>
                </form>

                <template v-else-if="account">
                    <div v-if="account.state === 'active'" class="space-y-4 text-center">
                        <CircleCheck class="mx-auto h-12 w-12 text-green-600" />
                        <h2 class="text-lg font-semibold text-slate-800">{{ t('signup.active_title') }}</h2>
                        <p class="text-sm text-slate-600">{{ t('signup.active', { email: account.login_email ?? '' }) }}</p>
                        <Link :href="route('login')" :class="button">{{ t('auth.login_button') }}</Link>
                        <Link :href="route('password.request')" :class="plain">{{ t('auth.forgot') }}</Link>
                    </div>

                    <div v-else-if="account.state === 'pending'" class="space-y-3 text-center">
                        <Clock class="mx-auto h-12 w-12 text-amber-500" />
                        <h2 class="text-lg font-semibold text-slate-800">{{ t('signup.pending_title') }}</h2>
                        <p class="text-sm text-slate-600">{{ t('signup.pending', { date: dateTime(account.requested_at) }) }}</p>
                    </div>

                    <div v-else-if="account.state === 'blocked'" class="space-y-3 text-center">
                        <CircleAlert class="mx-auto h-12 w-12 text-red-500" />
                        <h2 class="text-lg font-semibold text-slate-800">{{ t('signup.blocked_title') }}</h2>
                        <p class="text-sm text-slate-600">{{ t('signup.blocked') }}</p>
                    </div>

                    <form v-else-if="canAsk" class="space-y-4" @submit.prevent="submit">
                        <div v-if="account.state === 'other_company'" class="rounded-lg bg-violet-50 px-4 py-3 text-sm text-violet-900">
                            <p class="font-semibold">{{ t('signup.other_title') }}</p>
                            <p class="mt-1">{{ t('signup.other', { company: company ?? '', email: account.login_email ?? '' }) }}</p>
                        </div>
                        <div>
                            <span :class="label">{{ t('auth.email') }}</span>
                            <p class="text-sm font-medium text-slate-800">{{ email }}</p>
                        </div>
                        <div>
                            <label for="name" :class="label">{{ t('signup.name') }}</label>
                            <input id="name" v-model="form.name" :class="input" required maxlength="255" autocomplete="name" />
                            <InputError :message="errors.name" class="mt-1.5" />
                        </div>
                        <div>
                            <label for="phone" :class="label">{{ t('signup.phone') }}</label>
                            <input id="phone" v-model="form.phone" :class="input" type="tel" required maxlength="50" autocomplete="tel" />
                            <InputError :message="errors.phone" class="mt-1.5" />
                        </div>
                        <div>
                            <label for="position" :class="label">{{ t('signup.position') }}</label>
                            <input id="position" v-model="form.position" :class="input" maxlength="255" autocomplete="organization-title" />
                            <InputError :message="errors.position" class="mt-1.5" />
                        </div>
                        <label class="flex items-start gap-3 text-sm text-slate-600">
                            <input v-model="form.consent" type="checkbox" class="mt-0.5 h-5 w-5 shrink-0" required />
                            <span>{{ t('signup.consent', { company: company ?? '' }) }}</span>
                        </label>
                        <InputError :message="errors.consent" />
                        <button type="submit" :disabled="form.processing" :class="button">
                            <LoaderCircle v-if="form.processing" class="h-4 w-4 animate-spin" />
                            {{ account.state === 'other_company' ? t('signup.submit_link') : t('signup.submit') }}
                        </button>
                    </form>
                </template>

                <button
                    v-if="step === 'code' || step === 'account'"
                    type="button"
                    class="mt-4 w-full text-center text-sm font-semibold text-violet-600 hover:text-violet-700"
                    @click="restart"
                >
                    {{ t('signup.restart') }}
                </button>
                <Link :href="route('login')" class="mt-4 block text-center text-sm text-slate-500 hover:text-violet-700">{{
                    t('auth.back_to_login')
                }}</Link>
            </div>
        </div>
    </AuthBrandLayout>
</template>
