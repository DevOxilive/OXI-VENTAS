<script setup>
import { computed, ref, useSlots } from 'vue'
import ToolbarMobile from './ToolbarMobile.vue'
import ToolbarDesktop from './ToolbarDesktop.vue'

const RECORDS_PER_PAGE_OPTIONS = [10, 25, 50, 100, 200]
const slots = useSlots()
const hasActionsSlot = computed(() => Boolean(slots.actions))
const toolbarRoot = ref(null)

function focusSearch({ select = false } = {}) {
    if (!toolbarRoot.value || typeof document === 'undefined') return false

    const openDialog = Array.from(document.querySelectorAll(
        '[data-global-modal-panel], [role="dialog"][aria-modal="true"], .swal2-popup:not(.swal2-toast)',
    )).some((element) => element.getClientRects().length)
    if (openDialog) return false

    const input = Array.from(toolbarRoot.value.querySelectorAll('[data-toolbar-search]'))
        .find((element) => !element.disabled && element.getClientRects().length)
    if (!input) return false

    input.focus({ preventScroll: true })
    if (select) input.select()
    return document.activeElement === input
}

defineExpose({ focusSearch })

defineProps({
    icon: {
        type: String,
        default: 'dashboard_customize',
    },
    title: String,
    subtitle: String,

    backButton: {
        type: Boolean,
        default: false,
    },

    backLabel: {
        type: String,
        default: 'Regresar',
    },

    search: {
        type: String,
        default: '',
    },
    searchPlaceholder: {
        type: String,
        default: 'Buscar...',
    },
    showSearch: {
        type: Boolean,
        default: true,
    },
    compactFilters: {
        type: Boolean,
        default: false,
    },

    filters: {
        type: Array,
        default: () => [],
    },
    actions: {
        type: Array,
        default: () => [],
    },

    tabs: {
        type: Array,
        default: () => [],
    },
    activeTab: {
        type: String,
        default: '',
    },

    recordsPerPage: {
        type: Number,
        default: 25,
    },
    showRecordsPerPage: {
        type: Boolean,
        default: false,
    },
    recordsPerPageClass: {
        type: String,
        default: '',
    },

    totalRecords: {
        type: Number,
        default: 0,
    },
    filteredRecords: {
        type: Number,
        default: 0,
    },
    showCounter: {
        type: Boolean,
        default: true,
    },
    selectSearchOnEnter: {
        type: Boolean,
        default: false,
    },
})

defineEmits([
    'back',
    'update:search',
    'update:filter',
    'update:records-per-page',
    'update:active-tab',
    'action',
])
</script>

<template>
    <div ref="toolbarRoot">
        <ToolbarDesktop :icon="icon" :title="title" :subtitle="subtitle" :back-button="backButton" :back-label="backLabel"
            :search="search" :search-placeholder="searchPlaceholder" :show-search="showSearch" :filters="filters"
            :actions="actions" :tabs="tabs" :active-tab="activeTab" :records-per-page="recordsPerPage"
            :compact-filters="compactFilters"
            :records-per-page-class="recordsPerPageClass"
            :select-search-on-enter="selectSearchOnEnter"
            :records-per-page-options="RECORDS_PER_PAGE_OPTIONS" :show-records-per-page="showRecordsPerPage"
            :total-records="totalRecords" :filtered-records="filteredRecords" :show-counter="showCounter"
            @back="$emit('back')" @update:search="$emit('update:search', $event)"
            @update:filter="$emit('update:filter', $event)"
            @update:records-per-page="$emit('update:records-per-page', $event)"
            @update:active-tab="$emit('update:active-tab', $event)" @action="$emit('action', $event)">
            <template v-if="hasActionsSlot" #actions><slot name="actions" /></template>
        </ToolbarDesktop>

        <ToolbarMobile :icon="icon" :title="title" :subtitle="subtitle" :back-button="backButton" :back-label="backLabel"
            :search="search" :search-placeholder="searchPlaceholder" :show-search="showSearch" :filters="filters"
            :actions="actions" :tabs="tabs" :active-tab="activeTab" :records-per-page="recordsPerPage"
            :compact-filters="compactFilters"
            :select-search-on-enter="selectSearchOnEnter"
            :records-per-page-options="RECORDS_PER_PAGE_OPTIONS" :show-records-per-page="showRecordsPerPage"
            :total-records="totalRecords" :filtered-records="filteredRecords" :show-counter="showCounter"
            @back="$emit('back')" @update:search="$emit('update:search', $event)"
            @update:filter="$emit('update:filter', $event)"
            @update:records-per-page="$emit('update:records-per-page', $event)"
            @update:active-tab="$emit('update:active-tab', $event)" @action="$emit('action', $event)">
            <template v-if="hasActionsSlot" #actions><slot name="actions" /></template>
        </ToolbarMobile>
    </div>
</template>
