<script setup>
import ActionIconButton from '@/Components/Forms/ActionIconButton.vue'
import { usePermissions } from '@/Composables/usePermissions'
import { OPERATIONAL_TIME_ZONE } from '@/utils/operationalDateTime'

const props = defineProps({
    reports: {
        type: Array,
        default: () => [],
    },
    pagination: {
        type: Object,
        default: () => ({}),
    },
})

const emit = defineEmits(['edit', 'delete', 'paginate'])
const { can } = usePermissions()

function formatDate(date) {
    if (!date) return 'Sin fecha'

    const source = /^\d{4}-\d{2}-\d{2}$/.test(String(date))
        ? `${date}T12:00:00Z`
        : date
    const parts = new Intl.DateTimeFormat('es-MX', {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        timeZone: OPERATIONAL_TIME_ZONE,
    }).formatToParts(new Date(source))
    const part = (type) => parts.find((item) => item.type === type)?.value || ''
    const weekday = part('weekday')

    return `${weekday.charAt(0).toUpperCase()}${weekday.slice(1)} ${part('day')} de ${part('month')}`
}

function reportReviewDate(report) {
    return formatDate(report?.updated_at || report?.display_date || report?.created_at)
}
</script>

<template>
    <article class="flex flex-col gap-2 rounded-2xl border border-secondary bg-background px-3 py-2.5 shadow-sm sm:flex-row sm:items-center sm:justify-between">
        <div class="flex min-w-0 items-center gap-3">
            <span class="material-symbols-outlined rounded-xl bg-secondary p-2 text-xl text-primary">
                edit_note
            </span>

            <div class="min-w-0">
                <h2 class="text-sm font-black text-text">
                    {{ reports.length ? 'Borrador compartido' : 'Sin borrador de lista' }}
                </h2>
                <p class="mt-0.5 text-xs text-text opacity-60" v-if="reports.length">
                    Última fecha de revisión: {{ reportReviewDate(reports[0]) }}
                </p>
                <p v-else class="mt-0.5 text-xs text-text opacity-60">
                    Selecciona productos para comenzar a generarlo.
                </p>
            </div>
        </div>

        <div class="flex shrink-0 items-center gap-2">
            <template v-if="reports.length">
                    <ActionIconButton
                        v-if="can('sales.purchase-lists.update')"
                        class="h-8 w-8"
                        icon="edit"
                        title="Editar borrador"
                        variant="amber"
                        @click="emit('edit', reports[0])"
                    />

                    <ActionIconButton
                        v-if="can('sales.purchase-lists.delete')"
                        class="h-8 w-8"
                        icon="delete"
                        title="Eliminar borrador"
                        variant="red"
                        @click="emit('delete', reports[0])"
                    />
            </template>
        </div>

        <div
            v-if="Number(pagination.last_page || 1) > 1"
            class="flex shrink-0 items-center gap-1 sm:border-l sm:border-secondary sm:pl-2"
        >
            <ActionIconButton
                icon="chevron_left"
                title="Página anterior"
                variant="slate"
                :disabled="!pagination.prev_page_url"
                class="disabled:cursor-not-allowed disabled:opacity-40"
                @click="emit('paginate', pagination.prev_page_url)"
            />

            <ActionIconButton
                icon="chevron_right"
                title="Página siguiente"
                variant="slate"
                :disabled="!pagination.next_page_url"
                class="disabled:cursor-not-allowed disabled:opacity-40"
                @click="emit('paginate', pagination.next_page_url)"
            />
        </div>
    </article>
</template>
