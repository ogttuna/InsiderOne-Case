<script setup lang="ts">
import StreamExperiment from '@/experiments/StreamExperiment.vue';

// No router yet (T-09): the only extra screen is the Stage 3 experiment page.
const path = window.location.pathname;
</script>

<template>
    <StreamExperiment v-if="path === '/experiments/stream'" />
    <main v-else class="flex min-h-screen items-center justify-center bg-stone-50 p-6 text-stone-900">
        <div class="max-w-xl space-y-3">
            <h1 class="text-2xl font-semibold">Smart Campaign Composer</h1>
            <p class="text-stone-600">
                Brief → audience &amp; drafts with Claude → validation → human approval → queued delivery → live
                tracking.
            </p>
        </div>
    </main>
</template>
