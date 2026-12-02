<script setup lang="ts">
import { RouterView } from 'vue-router';
</script>

<template>
    <!-- Keyed by path, so opening another campaign starts with a fresh screen state. -->
    <RouterView :key="$route.fullPath" />
</template>
