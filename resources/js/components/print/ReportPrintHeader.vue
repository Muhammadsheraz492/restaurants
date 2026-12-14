<script setup>
defineProps({
    businessName: { type: String, default: 'Restaurant' },
    logoUrl: { type: String, default: '' },
    branchLabel: { type: String, default: '' },
    reportTitle: { type: String, default: 'Report' },
    description: { type: String, default: '' },
    kicker: { type: String, default: 'Report' },
    filters: { type: Array, default: () => [] },
});
</script>

<!--
    Mirrors resources/views/reports/pdf/base.blade.php. Keep the two in step:
    the downloaded PDF must look exactly like the browser print.
-->
<template>
    <header class="report-print-header">
        <div class="report-print-brand">
            <img v-if="logoUrl" class="report-print-logo" :src="logoUrl" :alt="`${businessName} logo`" />
            <h1>{{ businessName }}</h1>
            <p v-if="branchLabel">{{ branchLabel }}</p>
        </div>

        <div class="report-print-title-row">
            <div>
                <h2>{{ reportTitle }}</h2>
                <p v-if="description">{{ description }}</p>
            </div>
            <span class="report-print-kicker">{{ kicker }}</span>
        </div>

        <div class="report-print-filter-grid">
            <div v-for="filter in filters" :key="filter.label">
                <span>{{ filter.label }}</span>
                <strong>{{ filter.value }}</strong>
            </div>
        </div>
    </header>
</template>

<style src="./report-print.css"></style>
