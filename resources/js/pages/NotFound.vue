<script setup>
import { useRouter } from 'vue-router';
const router = useRouter();
</script>

<template>
    <div class="flex min-h-full flex-col items-center justify-center gap-4 p-6 text-center">
        <p class="text-5xl font-bold text-primary">404</p>
        <p class="text-muted-foreground">This page could not be found.</p>
        <button class="btn-primary" @click="router.push('/')">Go home</button>
    </div>
</template>
