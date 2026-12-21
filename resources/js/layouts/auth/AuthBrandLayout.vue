<script setup lang="ts">
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { t } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/vue3';
import { ShieldCheck, Wrench } from 'lucide-vue-next';
import { computed } from 'vue';

const page = usePage<SharedData>();
const appName = computed(() => page.props.name);

const chips = computed(() => {
    const auth = (page.props.translations as Record<string, any> | undefined)?.auth;

    return Array.isArray(auth?.chips) ? (auth.chips as string[]) : [];
});
</script>

<template>
    <div class="flex min-h-svh flex-col md:flex-row">
        <!-- Brand panel: tablet and up -->
        <aside
            class="relative hidden flex-col overflow-hidden bg-gradient-to-br from-[#1b1446] via-[#2a2170] to-[#3b2f94] px-8 py-10 text-white md:flex md:w-[42%] lg:w-[44%] lg:px-14 lg:py-12"
        >
            <!-- Decoration -->
            <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                <div
                    class="absolute inset-0 opacity-[0.07] [background-image:linear-gradient(to_right,white_1px,transparent_1px),linear-gradient(to_bottom,white_1px,transparent_1px)] [background-size:48px_48px]"
                />
                <div class="absolute -right-24 top-10 h-96 w-96 rounded-full bg-violet-500/25 blur-3xl" />
                <div class="absolute -bottom-32 -left-20 h-96 w-96 rounded-full bg-indigo-400/20 blur-3xl" />
                <div class="absolute right-16 top-24 flex h-64 w-64 items-center justify-center rounded-full border border-white/10">
                    <div class="flex h-48 w-48 items-center justify-center rounded-full border border-white/10">
                        <div class="flex h-32 w-32 items-center justify-center rounded-full border border-violet-300/20 bg-violet-400/5">
                            <Wrench class="h-16 w-16 text-violet-200/40" :stroke-width="1.25" />
                        </div>
                    </div>
                </div>
            </div>

            <div class="relative z-10">
                <div class="mb-8 flex items-center gap-2.5 lg:mb-10">
                    <AppLogoIcon class="h-10 w-10 shrink-0 rounded-xl shadow-[0_0_20px_rgba(109,92,231,0.5)]" />
                    <div class="leading-tight">
                        <div class="text-lg font-bold tracking-wide">{{ appName }}</div>
                        <div class="-mt-0.5 text-xs font-semibold uppercase tracking-widest text-[#8b5cf6]">{{ t('auth.brand_tagline') }}</div>
                    </div>
                </div>

                <h2 class="text-2xl font-bold leading-snug lg:text-3xl">
                    <span class="block">{{ t('auth.hero_line1') }}</span>
                    <span class="block text-[#8b5cf6]">{{ t('auth.hero_line2') }}</span>
                    <span class="block">{{ t('auth.hero_line3') }}</span>
                </h2>
                <div class="my-4 h-1 w-14 rounded-full bg-[#6d5ce7]" />
                <p class="max-w-md text-sm leading-relaxed text-white/70">{{ t('auth.hero_description') }}</p>
            </div>

            <div class="min-h-8 flex-1" />

            <div class="relative z-10 flex flex-wrap gap-2">
                <span
                    v-for="(chip, i) in chips"
                    :key="chip"
                    class="items-center gap-1.5 rounded-full border border-white/10 bg-white/[0.08] px-3 py-1.5 text-xs text-white/85"
                    :class="i >= 3 ? 'hidden lg:flex' : 'flex'"
                >
                    <ShieldCheck class="h-3 w-3 text-[#8b5cf6]" />
                    {{ chip }}
                </span>
            </div>
        </aside>

        <!-- Brand strip: phones, under the form -->
        <div
            class="order-2 flex flex-col items-center gap-2 bg-gradient-to-br from-[#1b1446] via-[#2a2170] to-[#3b2f94] px-6 py-8 text-white md:hidden"
        >
            <div class="flex items-center gap-2">
                <AppLogoIcon class="h-8 w-8" />
                <span class="text-base font-bold tracking-wide">{{ appName }}</span>
            </div>
            <p class="max-w-xs text-center text-xs text-white/70">{{ t('auth.brand_tagline') }}</p>
        </div>

        <!-- Form panel -->
        <main class="order-1 flex flex-1 flex-col bg-gradient-to-b from-slate-50 to-slate-100 md:order-none">
            <div class="flex flex-1 items-center justify-center px-4 py-8 sm:px-6 md:py-6">
                <slot />
            </div>
            <footer class="pb-6 text-center text-xs text-slate-400">
                {{ t('auth.copyright', { year: new Date().getFullYear() }) }}
            </footer>
        </main>
    </div>
</template>
