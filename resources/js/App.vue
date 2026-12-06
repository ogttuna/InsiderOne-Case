<script setup lang="ts">
import { RouterLink, RouterView, useRoute } from 'vue-router';
import AppIcon, { type IconName } from '@/components/AppIcon.vue';
import { claudeMode, claudeModeText } from '@/lib/claudeMode';

const route = useRoute();
const mode = claudeMode(document.querySelector<HTMLMetaElement>('meta[name="claude-mode"]'));
const modeText = claudeModeText(mode);

const NAV: { to: string; label: string; icon: IconName; testid: string; active: (path: string) => boolean }[] = [
    { to: '/', label: 'Yeni kampanya', icon: 'compose', testid: 'nav-home', active: (path) => path === '/' },
    {
        to: '/campaigns',
        label: 'Kampanyalar',
        icon: 'list',
        testid: 'nav-campaigns',
        active: (path) => path.startsWith('/campaigns'),
    },
    {
        to: '/system',
        label: 'Sistem durumu',
        icon: 'pulse',
        testid: 'nav-system',
        active: (path) => path.startsWith('/system'),
    },
];
</script>

<template>
    <!-- One menu: a bar across the top on small screens, a column on the left from lg up. -->
    <div class="min-h-screen lg:grid lg:grid-cols-[15rem_minmax(0,1fr)]">
        <!-- The column keeps its colour down a long page; the menu itself stays in view. -->
        <div class="contents lg:block lg:bg-ink">
            <header
                class="sticky top-0 z-20 bg-ink text-white lg:flex lg:h-screen lg:flex-col lg:border-r lg:border-white/5"
            >
                <div class="flex items-center gap-3 px-4 py-3 lg:px-5 lg:pt-6 lg:pb-8">
                    <RouterLink
                        to="/"
                        class="flex items-center gap-2.5 rounded-lg focus-visible:outline-2 focus-visible:outline-accent"
                    >
                        <span class="relative grid size-8 place-items-center rounded-lg bg-accent" aria-hidden="true">
                            <AppIcon name="send" class="size-4 text-white" />
                        </span>
                        <span class="leading-tight">
                            <span class="block text-sm font-semibold">Campaign Composer</span>
                            <span class="hidden text-xs text-white/55 lg:block">Brief'ten gönderime</span>
                        </span>
                    </RouterLink>
                </div>
                <nav aria-label="Ana menü" class="px-2 pb-2 lg:flex-1 lg:px-3 lg:pb-0">
                    <ul class="grid grid-cols-3 gap-1 lg:flex lg:flex-col">
                        <li v-for="item in NAV" :key="item.to">
                            <RouterLink
                                :to="item.to"
                                :data-testid="item.testid"
                                :aria-current="item.active(route.path) ? 'page' : undefined"
                                class="flex flex-col items-center gap-1 rounded-lg px-2 py-1.5 text-xs whitespace-nowrap text-white/70 transition-colors hover:bg-white/8 hover:text-white focus-visible:outline-2 focus-visible:outline-accent sm:flex-row sm:justify-center sm:gap-2 sm:text-sm lg:justify-start lg:gap-2.5 lg:px-3 lg:py-2"
                                :class="{ 'bg-white/10 font-medium text-white': item.active(route.path) }"
                            >
                                <AppIcon
                                    :name="item.icon"
                                    :class="item.active(route.path) ? 'text-teal-300' : 'text-white/50'"
                                />
                                {{ item.label }}
                            </RouterLink>
                        </li>
                    </ul>
                </nav>
                <p
                    class="hidden border-t border-white/10 px-5 py-4 text-xs text-white/60 lg:block"
                    :title="modeText.detail"
                >
                    <span class="flex items-center gap-2 font-medium text-white/85">
                        <span
                            class="size-2 rounded-full"
                            :class="mode.mode === 'real' && mode.ready ? 'bg-teal-300' : 'bg-amber-300'"
                            aria-hidden="true"
                        ></span>
                        {{ mode.mode === 'fake' ? 'Mock Claude' : modeText.label }}
                    </span>
                    <span class="mt-1 block">{{ mode.mode === 'fake' ? 'Yerel sahte servis' : mode.model }}</span>
                </p>
            </header>
        </div>
        <!-- Keyed by path, so opening another campaign starts with a fresh screen state. -->
        <RouterView :key="$route.fullPath" />
    </div>
</template>
