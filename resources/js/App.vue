<script setup lang="ts">
import { RouterLink, RouterView } from 'vue-router';
</script>

<template>
    <div class="min-h-screen bg-stone-50 text-stone-900">
        <header class="sticky top-0 z-10 border-b border-stone-200 bg-white/90 backdrop-blur">
            <nav class="mx-auto flex max-w-6xl items-center gap-1 px-4 py-2.5 text-sm" aria-label="Ana menü">
                <RouterLink to="/" class="mr-auto flex items-center gap-2 font-semibold tracking-tight">
                    <span
                        class="grid size-7 place-items-center rounded-lg bg-stone-900 text-xs font-bold text-white"
                        aria-hidden="true"
                        >SC</span
                    >
                    <span class="hidden sm:inline">Smart Campaign Composer</span>
                </RouterLink>
                <RouterLink
                    to="/"
                    class="rounded-lg px-3 py-1.5 text-stone-600 hover:bg-stone-100 hover:text-stone-900"
                    exact-active-class="bg-stone-100 text-stone-900 font-medium"
                >
                    Yeni kampanya
                </RouterLink>
                <RouterLink
                    to="/system"
                    data-testid="nav-system"
                    class="rounded-lg px-3 py-1.5 text-stone-600 hover:bg-stone-100 hover:text-stone-900"
                    active-class="bg-stone-100 text-stone-900 font-medium"
                >
                    Sistem durumu
                </RouterLink>
            </nav>
        </header>
        <!-- Keyed by path, so opening another campaign starts with a fresh screen state. -->
        <RouterView :key="$route.fullPath" />
    </div>
</template>
