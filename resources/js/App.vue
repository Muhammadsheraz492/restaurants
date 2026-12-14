<script setup>
// Root component. The router renders either a standalone auth screen or an
// area layout (which itself contains the chrome + <router-view>).
import { Toaster } from "vue-sonner";
import ConfirmHost from "@/components/ConfirmHost.vue";
</script>

<template>
    <router-view />
    <ConfirmHost />
    <Toaster
        position="top-right"
        theme="light"
        rich-colors
        close-button
        :duration="4000"
        :visible-toasts="5"
        :gap="8"
        :toast-options="{ unstyled: true }"
    />
</template>
