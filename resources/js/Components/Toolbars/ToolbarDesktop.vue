<script setup>
import { nextTick } from 'vue'
import MultiSelectDropdown from '@/Components/Forms/MultiSelectDropdown.vue'
import PlanningProductSearch from '@/Components/Inventory/Reports/PlanningProductSearch.vue'
import { useToolbarConfig } from './useToolbarConfig'
import { getToolbarActionClasses } from './toolbarClasses'
import { sanitizeToolbarFilterWithCursor, sanitizeToolbarSearchWithCursor } from './toolbarInputSanitizer'

const props = defineProps({
    backButton: {
        type: Boolean,
        default: false,
    },

    backLabel: {
        type: String,
        default: 'Volver',
    },
    icon: String,
    title: String,
    subtitle: String,
    search: String,
    searchPlaceholder: String,
    showSearch: Boolean,
    compactFilters: {
        type: Boolean,
        default: false,
    },
    searchClass: {
        type: String,
        default: '',
    },
    recordsPerPageClass: {
        type: String,
        default: '',
    },
    filters: Array,
    actions: Array,
    tabs: {
        type: Array,
        default: () => [],
    },
    activeTab: {
        type: String,
        default: '',
    },
    recordsPerPage: Number,
    recordsPerPageOptions: Array,
    showRecordsPerPage: Boolean,
    totalRecords: Number,
    filteredRecords: Number,
    showCounter: Boolean,
    selectSearchOnEnter: Boolean,
})

const emit = defineEmits([
    'back',
    'update:search',
    'update:filter',
    'update:records-per-page',
    'update:active-tab',
    'action',
])

const {
    visibleFilters,
    visibleActions,
    hasActions,
    hasSearch,
    hasRecordsPerPage,
    getOptionLabel,
    getOptionValue,
} = useToolbarConfig(props)

function filterWrapperClasses(filter) {
    if (filter.type === 'button-group') {
        return 'min-w-full flex-[1_1_100%]'
    }

    if (props.compactFilters && filter.compactClass) {
        return filter.compactClass
    }

    return props.compactFilters
        ? 'min-w-[150px] max-w-[220px] flex-[1_1_180px]'
        : 'min-w-[220px] max-w-[320px] flex-[1_1_240px]'
}

function optionToneClasses(option, active) {
    if (!active) {
        return 'border-secondary bg-background text-text hover:bg-secondary'
    }

    const tones = {
        red: 'border-primary bg-secondary text-primary ring-2 ring-primary',
        amber: 'border-accent bg-secondary text-accent ring-2 ring-accent',
        blue: 'border-primary bg-secondary text-primary ring-2 ring-primary',
        rose: 'border-primary bg-secondary text-primary ring-2 ring-primary',
        slate: 'border-secondary bg-secondary text-text ring-2 ring-secondary',
    }

    return tones[option?.tone] ?? tones.slate
}

function handleSearchInput(event) {
    const result = sanitizeToolbarSearchWithCursor(
        event.target.value,
        event.target.selectionStart ?? 0,
        event.target.selectionEnd ?? 0,
    )

    event.target.value = result.value
    nextTick(() => event.target.setSelectionRange?.(result.selectionStart, result.selectionEnd))
    return result.value
}

function handleSearchKeydown(event) {
    if (event.key !== 'Enter' || !props.selectSearchOnEnter) return

    nextTick(() => event.target.select?.())
}

function handleTextFilterInput(event, filter) {
    const result = sanitizeToolbarFilterWithCursor(
        event.target.value,
        filter,
        event.target.selectionStart ?? 0,
        event.target.selectionEnd ?? 0,
    )

    event.target.value = result.value
    nextTick(() => event.target.setSelectionRange?.(result.selectionStart, result.selectionEnd))
    return result.value
}

function updateMultiFilter(filter, value) {
    emit('update:filter', {
        key: filter.key,
        value,
    })
}
</script>

<template>
    <section
        class="hidden rounded-2xl border border-secondary bg-background shadow-sm md:block"
        :class="compactFilters ? 'space-y-2 p-3' : 'space-y-4 p-5'"
    >
        <div class="hidden md:block space-y-3">
            <div v-if="backButton">
                <button type="button"
                    class="inline-flex items-center gap-2 rounded-xl border border-secondary bg-background px-4 py-2 text-sm font-black text-text shadow-sm transition hover:bg-secondary"
                    @click="$emit('back')">
                    <span class="material-symbols-outlined text-[19px]">
                        arrow_back
                    </span>

                    {{ backLabel }}
                </button>
            </div>
        </div>
        <div
            class="flex flex-col xl:flex-row xl:justify-between"
            :class="compactFilters ? 'gap-2 xl:items-center' : 'gap-4 xl:items-start'"
        >
            <div class="flex min-w-0 items-center" :class="compactFilters ? 'gap-2' : 'items-start gap-4'">
                <div
                    v-if="icon"
                    class="grid shrink-0 place-items-center bg-secondary text-primary"
                    :class="compactFilters ? 'h-9 w-9 rounded-xl' : 'h-14 w-14 rounded-2xl'"
                >
                    <span class="material-symbols-outlined" :class="compactFilters ? 'text-[20px]' : 'text-[28px]'">
                        {{ icon }}
                    </span>
                </div>

                <div class="min-w-0">
                    <h2 v-if="title" class="font-black text-text" :class="compactFilters ? 'text-base' : 'text-xl'">
                        {{ title }}
                    </h2>

                    <p v-if="subtitle" class="text-text opacity-70" :class="compactFilters ? 'text-xs' : 'mt-1 text-sm'">
                        {{ subtitle }}
                    </p>
                </div>
            </div>

            <div v-if="hasActions || $slots.actions" class="flex min-w-0 flex-wrap items-center justify-start gap-2 xl:shrink-0 xl:justify-end">
                <slot name="actions">
                <button v-for="action in visibleActions" :key="action.id" type="button"
                    class="h-10 px-4 rounded-xl text-sm font-bold transition flex items-center gap-2 whitespace-nowrap"
                    :class="[
                        getToolbarActionClasses(action.variant),
                        action.disabled ? 'cursor-not-allowed opacity-60' : ''
                    ]"
                    :disabled="action.disabled"
                    @click="$emit('action', action.id)">
                    <span v-if="action.icon" class="material-symbols-outlined text-[18px]">
                        {{ action.icon }}
                    </span>

                    {{ action.label }}

                    <span
                        v-if="action.badge"
                        class="inline-flex min-w-5 items-center justify-center rounded-full bg-primary px-1.5 py-0.5 text-[11px] font-black text-white"
                    >
                        {{ action.badge }}
                    </span>
                </button>
                </slot>
            </div>
        </div>

        <div v-if="tabs.length" class="overflow-x-auto">
            <div class="flex min-w-max gap-2">
                <button v-for="tab in tabs" :key="tab.key" type="button"
                    class="flex items-center gap-2 rounded-xl px-4 py-2 text-sm font-bold transition" :class="activeTab === tab.key
                        ? 'bg-primary text-white'
                        : 'text-text opacity-70 hover:bg-secondary hover:text-text hover:opacity-100'"
                    @click="$emit('update:active-tab', tab.key)">
                    <span v-if="tab.icon" class="material-symbols-outlined text-[18px]">
                        {{ tab.icon }}
                    </span>

                    {{ tab.label }}
                </button>
            </div>
        </div>

        <div v-if="hasSearch || hasRecordsPerPage || visibleFilters.length"
            class="flex flex-wrap items-end" :class="compactFilters ? 'gap-2' : 'gap-3'">
            <input v-if="hasSearch" data-toolbar-search :value="search" type="text" :placeholder="searchPlaceholder"
                maxlength="120"
                class="w-full rounded-xl border border-secondary bg-background text-sm text-text outline-none focus:border-primary focus:ring-2 focus:ring-primary"
                :class="compactFilters
                    ? ['h-9 px-3', searchClass || 'min-w-[220px] flex-[2_1_300px]']
                    : 'h-11 min-w-[280px] flex-[2_1_360px] px-4'"
                @keydown="handleSearchKeydown"
                @input="$emit('update:search', handleSearchInput($event))" />

            <div v-for="filter in visibleFilters" :key="filter.id || filter.key" :class="filterWrapperClasses(filter)">
                <div v-if="filter.type === 'button-group'">
                    <p v-if="filter.label && !compactFilters" class="mb-2 text-xs font-black uppercase tracking-[0.18em] text-text opacity-50">
                        {{ filter.label }}
                    </p>

                    <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-5">
                        <button v-for="option in filter.options || []" :key="getOptionValue(option, filter)"
                            type="button"
                            class="min-h-[68px] rounded-xl border px-3 py-2 text-left transition"
                            :class="optionToneClasses(option, String(filter.value ?? '') === String(getOptionValue(option, filter) ?? ''))"
                            @click="$emit('update:filter', {
                                key: filter.key,
                                value: getOptionValue(option, filter)
                            })">
                            <span class="flex items-center gap-2 text-sm font-black">
                                <span v-if="option.icon" class="material-symbols-outlined text-[18px]">
                                    {{ option.icon }}
                                </span>

                                {{ getOptionLabel(option, filter) }}
                            </span>

                            <span v-if="option.description" class="mt-1 block text-xs opacity-70">
                                {{ option.description }}
                            </span>
                        </button>
                    </div>
                </div>

                <label v-else class="block">
                    <span v-if="filter.label && !compactFilters" class="mb-2 block text-xs font-black uppercase tracking-[0.18em] text-text opacity-50">
                        {{ filter.label }}
                    </span>

                    <input v-if="filter.type === 'date'" :value="filter.value ?? ''" type="date"
                        class="w-full rounded-xl border border-secondary bg-background px-3 text-sm text-text outline-none focus:border-primary focus:ring-2 focus:ring-primary"
                        :class="compactFilters ? 'h-9' : 'h-11'"
                        :disabled="filter.disabled"
                        :min="filter.min"
                        :max="filter.max"
                        @input="$emit('update:filter', {
                            key: filter.key,
                            value: $event.target.value
                        })" />

                    <input v-else-if="filter.type === 'text'" :value="filter.value ?? ''" type="text"
                        :maxlength="filter.maxLength ?? 120"
                        :placeholder="filter.placeholder || filter.label"
                        class="w-full rounded-xl border border-secondary bg-background px-3 text-sm text-text outline-none focus:border-primary focus:ring-2 focus:ring-primary"
                        :class="compactFilters ? 'h-9' : 'h-11'"
                        :disabled="filter.disabled"
                        @input="$emit('update:filter', {
                            key: filter.key,
                            value: handleTextFilterInput($event, filter)
                        })" />

                    <PlanningProductSearch
                        v-else-if="filter.type === 'product-search'"
                        :model-value="filter.value ?? ''"
                        @update:model-value="updateMultiFilter(filter, $event)"
                    />

                    <MultiSelectDropdown
                        v-else-if="filter.type === 'multiselect'"
                        :model-value="filter.value ?? []"
                        :options="filter.options || []"
                        :label="filter.label"
                        :placeholder="filter.placeholder || filter.label"
                        :option-label="filter.optionLabel || 'label'"
                        :option-value="filter.optionValue || 'value'"
                        :prioritize-selected="filter.prioritizeSelected ?? false"
                        :clear-label="filter.clearLabel || 'Limpiar filtro'"
                        @update:model-value="updateMultiFilter(filter, $event)"
                    />

                    <GlobalSelect v-else :value="filter.value ?? ''"
                        class="w-full rounded-xl border border-secondary bg-background px-3 text-sm text-text outline-none focus:border-primary focus:ring-2 focus:ring-primary"
                        :class="compactFilters ? 'h-9' : 'h-11'"
                        :disabled="filter.disabled"
                        @change="$emit('update:filter', {
                            key: filter.key,
                            value: $event.target.value
                        })">
                        <option
                            :value="filter.emptyValue ?? ''"
                            :disabled="filter.hidePlaceholderOption"
                            :hidden="filter.hidePlaceholderOption"
                        >
                            {{ filter.placeholder || filter.label }}
                        </option>

                        <option v-for="option in filter.options || []" :key="getOptionValue(option, filter)"
                            :value="getOptionValue(option, filter)">
                            {{ getOptionLabel(option, filter) }}
                        </option>
                    </GlobalSelect>
                </label>
            </div>

            <div v-if="hasRecordsPerPage"
                class="flex shrink-0 items-center gap-2 rounded-xl border border-secondary bg-secondary px-3"
                :class="compactFilters
                    ? ['h-9', recordsPerPageClass]
                    : 'h-11'"
            >
                <span class="whitespace-nowrap text-sm text-text opacity-70">
                    Mostrar
                </span>

                <GlobalSelect :value="recordsPerPage" class="bg-transparent text-sm font-semibold text-text outline-none"
                    @change="$emit('update:records-per-page', Number($event.target.value))">
                    <option v-for="option in recordsPerPageOptions" :key="option" :value="option">
                        {{ option }}
                    </option>
                </GlobalSelect>

                <span class="whitespace-nowrap text-sm text-text opacity-70">
                    filas
                </span>
            </div>
        </div>

        <p v-if="showCounter" class="text-xs text-text opacity-50">
            {{ filteredRecords }} de {{ totalRecords }} registros
        </p>
    </section>
</template>
