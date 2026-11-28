<script setup>
import { computed } from 'vue'
import TableFrame from './TableFrame.vue'
import { usePermissions } from '@/Composables/usePermissions'
import ActionIconButton from '@/Components/Forms/ActionIconButton.vue'
import { formatCellValue, getNestedValue } from './tableFormatters.js'
import { getStatusClasses } from './tableStatusClasses.js'
import { useTableConfig } from './useTableConfig.js'

const props = defineProps({
  items: { type: Array, default: () => [] },
  columns: { type: Array, required: true },
  actions: { type: Array, default: () => [] },
  rowKey: { type: String, default: 'id' },
  noDataMessage: { type: String, default: 'No se encontraron registros' },
  loading: Boolean,
  hoverEffect: { type: Boolean, default: true },
  striped: Boolean,
  selectable: Boolean,
  selectedItems: Object,
  maxHeightClass: { type: String, default: '' },
  scrollable: { type: Boolean, default: true },
  actionsWidth: { type: String, default: 'auto' },
})

const emit = defineEmits([
  'action',
  'row-click',
  'selection-change',
  'update:selectedItems',
])

const { can } = usePermissions()
const { visibleColumns, getCellValue, isActionVisible, totalColumns } = useTableConfig(props)

const canViewActions = computed(() =>
  props.items?.some(row =>
    props.actions?.some(action => isActionVisible(action, row, { can }))
  )
)

const tableRows = computed(() =>
  props.items.map((row, index) => ({
    row,
    index,
    key: row[props.rowKey] || index,
    cells: visibleColumns.value.map((column) => {
      const value = getCellValue(row, column)

      return {
        key: column.key,
        column,
        value,
        subValue: column.subKey ? getNestedValue(row, column.subKey) : null,
        content: renderCellContentFromValue(value, column, row),
      }
    }),
    visibleActions: canViewActions.value
      ? props.actions.filter((action) => isActionVisible(action, row, { can }))
      : [],
  }))
)

// Las tablas con muchas acciones (como Inventario) reservan espacio suficiente
// para mostrarlas completas y las acomodan por renglones, en lugar de ocultarlas.
const resolvedActionsWidth = computed(() => {
  if (props.actionsWidth && props.actionsWidth !== 'auto') return props.actionsWidth

  const maximumActions = Math.max(0, ...tableRows.value.map((row) => row.visibleActions.length))

  if (maximumActions <= 1) return '76px'
  if (maximumActions <= 2) return '120px'
  if (maximumActions <= 4) return '208px'
  return 'clamp(208px, 28vw, 360px)'
})

const actionLayoutClasses = computed(() => {
  const maximumActions = Math.max(0, ...tableRows.value.map((row) => row.visibleActions.length))

  // Con cinco o más acciones, una pantalla amplia conserva una sola fila.
  // En ancho reducido pasa a cuatro botones por fila: siete acciones caben
  // completas en dos renglones sin formar una columna vertical interminable.
  return maximumActions > 4
    ? 'grid grid-cols-4 justify-items-center xl:flex xl:flex-nowrap xl:justify-center'
    : 'flex flex-nowrap justify-center'
})

const allSelected = computed({
  get: () => props.items.length > 0 && props.items.every(item => props.selectedItems?.[item[props.rowKey]]),
  set: (value) => {
    const selected = {}

    if (value) {
      props.items.forEach(item => {
        selected[item[props.rowKey]] = true
      })
    }

    emit('update:selectedItems', selected)
    emit('selection-change', Object.keys(selected).filter(key => selected[key]))
  },
})

function toggleRowSelection(row) {
  const key = row[props.rowKey]
  const selected = { ...props.selectedItems }

  selected[key] = !selected[key]

  emit('update:selectedItems', selected)
  emit('selection-change', Object.keys(selected).filter(k => selected[k]))
}

function isRowSelected(row) {
  return props.selectedItems?.[row[props.rowKey]] || false
}

function handleAction(action, row) {
  emit('action', { action: action.id, row })

  if (action.handler) {
    action.handler(row)
  }
}

function handleRowClick(row) {
  emit('row-click', row)
}

function renderCellContentFromValue(value, column, row) {
  const formatted = formatCellValue(value, column, row)

  if (column.format === 'badge') {
    const statusMap = column.formatOptions?.statusMap || {}
    const color = column.formatOptions?.colorKey
      ? (getNestedValue(row, column.formatOptions.colorKey) || 'slate')
      : (column.formatOptions?.colorMap?.[value] || 'slate')
    const classes = getStatusClasses(value, statusMap, color)

    return {
      type: 'badge',
      label: formatted.label || formatted,
      classes,
    }
  }

  if (column.format === 'image') {
    return {
      type: 'image',
      ...formatted,
    }
  }

  if (column.format === 'swatch') {
    return {
      type: 'swatch',
      ...formatted,
    }
  }

  return {
    type: 'text',
    content: formatted,
  }
}

function columnStyle(column) {
  const width = column.width || column.minWidth

  if (!width) {
    return {
      minWidth: '110px',
    }
  }

  if (String(width).trim().endsWith('%')) {
    return {
      width,
      minWidth: column.minWidth || '120px',
    }
  }

  return {
    width,
    minWidth: width,
  }
}

/**
 * Todas las tablas aprovechan hasta dos renglones por defecto. Un campo solo
 * conserva el corte de una línea cuando su configuración lo pide de forma
 * explícita (por ejemplo, un folio o una clave que deba permanecer compacta).
 */
function cellTextClasses(column) {
  if (column.formatOptions?.truncate) return 'truncate'

  return 'line-clamp-2 whitespace-normal break-words leading-5'
}
</script>

<template>
  <TableFrame class="hidden lg:block" :max-height-class="maxHeightClass" :scrollable="scrollable">
        <thead class="border-b border-secondary bg-secondary text-text">
          <tr>
            <th v-if="selectable" class="sticky top-0 z-20 w-10 min-w-10 bg-secondary px-4 py-3">
              <button
                type="button"
                role="checkbox"
                :aria-checked="allSelected"
                aria-label="Seleccionar todos los registros"
                class="grid h-5 w-5 place-items-center rounded-md border-2 transition duration-200 focus:outline-none focus:ring-2 focus:ring-primary/30"
                :class="allSelected ? 'border-primary bg-primary text-background shadow-sm' : 'border-secondary bg-background text-transparent hover:border-primary'"
                @click="allSelected = !allSelected"
              >
                <svg viewBox="0 0 16 16" class="h-4 w-4" fill="none" aria-hidden="true">
                  <path d="M3.5 8.5 6.5 11.5 12.5 4.75" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.35" />
                </svg>
              </button>
            </th>

            <th v-for="column in visibleColumns" :key="column.key"
              class="sticky top-0 z-20 bg-secondary px-4 py-3 text-left font-semibold"
              :style="columnStyle(column)">
              <span class="block truncate" :title="column.label">{{ column.label }}</span>
            </th>

            <th v-if="canViewActions" class="sticky top-0 z-20 whitespace-nowrap bg-secondary px-3 py-3 text-center font-semibold" :style="{ width: resolvedActionsWidth, minWidth: resolvedActionsWidth }">
              Acciones
            </th>
          </tr>
        </thead>

        <tbody class="divide-y divide-secondary bg-background">
          <tr v-for="tableRow in tableRows" :key="tableRow.key" :class="[
            'transition-colors',
            hoverEffect ? 'hover:bg-primary/10' : '',
            striped && tableRow.index % 2 === 1 ? 'bg-secondary' : '',
            selectable && isRowSelected(tableRow.row) ? 'bg-primary/15' : '',
          ]" @click="handleRowClick(tableRow.row)">
            <td v-if="selectable" class="w-10 min-w-10 px-4 py-3">
              <button
                type="button"
                role="checkbox"
                :aria-checked="isRowSelected(tableRow.row)"
                :aria-label="`Seleccionar ${tableRow.row[rowKey]}`"
                class="grid h-5 w-5 place-items-center rounded-md border-2 transition duration-200 focus:outline-none focus:ring-2 focus:ring-primary/30"
                :class="isRowSelected(tableRow.row) ? 'border-primary bg-primary text-background shadow-sm' : 'border-secondary bg-background text-transparent hover:border-primary'"
                @click.stop="toggleRowSelection(tableRow.row)"
              >
                <svg viewBox="0 0 16 16" class="h-4 w-4" fill="none" aria-hidden="true">
                  <path d="M3.5 8.5 6.5 11.5 12.5 4.75" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2.35" />
                </svg>
              </button>
            </td>

            <td v-for="cell in tableRow.cells" :key="cell.key" class="overflow-hidden px-4 py-3 align-middle"
              :class="cell.column.cellClass || ''"
              :style="columnStyle(cell.column)">
              <slot
                :name="`cell-${cell.column.key}`"
                :row="tableRow.row"
                :value="cell.value"
                :column="cell.column"
              >
              <template v-if="cell.column.format === 'badge'">
                <span :class="[
                  'inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold whitespace-nowrap',
                  cell.content.classes,
                ]">
                  {{ cell.content.label }}
                </span>
              </template>

              <template v-else-if="cell.column.format === 'image'">
                <img v-if="cell.value" :src="cell.value"
                  :alt="cell.column.formatOptions?.alt || 'Imagen'" class="h-8 w-8 rounded object-cover" />

                <span v-else class="text-xs text-text opacity-50">
                  {{ cell.column.formatOptions?.fallback || 'Sin imagen' }}
                </span>
              </template>

              <template v-else-if="cell.column.format === 'swatch'">
                <div class="flex items-center gap-3">
                  <span
                    class="h-4 w-4 shrink-0 rounded-full border border-secondary"
                    :style="{ backgroundColor: cell.content.color }"
                  />

                  <span class="font-medium text-text">
                    {{ cell.content.label }}
                  </span>
                </div>
              </template>

              <template v-else>
                <div v-if="cell.column.formatOptions?.multiline || cell.column.subKey" class="space-y-0.5">
                  <div
                    class="font-medium text-text"
                    :class="cellTextClasses(cell.column)"
                  >
                    {{ cell.value }}
                  </div>

                  <div v-if="cell.column.subKey" class="truncate text-xs text-text opacity-50">
                    <span
                      v-if="cell.column.subKeyBadge && cell.subValue"
                      class="inline-flex items-center rounded-full bg-secondary px-2 py-0.5 text-[10px] font-bold text-primary opacity-100"
                    >
                      {{ cell.subValue }}
                    </span>
                    <template v-else>{{ cell.subValue }}</template>
                  </div>
                </div>

                <span
                  v-else
                  class="block"
                  :title="String(cell.content.content ?? '')"
                  :class="[cellTextClasses(cell.column), cell.column.textClass || 'text-text opacity-80']"
                >
                  {{ cell.content.content }}
                </span>
              </template>
              </slot>
            </td>

            <td v-if="canViewActions" class="px-3 py-3" :style="{ width: resolvedActionsWidth, minWidth: resolvedActionsWidth }">
              <div class="items-center gap-2" :class="actionLayoutClasses">
                <template v-for="action in tableRow.visibleActions" :key="action.id">
                  <ActionIconButton :icon="action.icon"
                    :title="action.label" :variant="action.variant || 'blue'" @click.stop="handleAction(action, tableRow.row)" />
                </template>
              </div>
            </td>
          </tr>

          <tr v-if="items.length === 0 && !loading">
            <td :colspan="totalColumns" class="px-4 py-10 text-center text-text opacity-70">
              {{ noDataMessage }}
            </td>
          </tr>

          <tr v-if="loading">
            <td :colspan="totalColumns" class="px-4 py-10 text-center text-text opacity-70">
              Cargando...
            </td>
          </tr>
        </tbody>
  </TableFrame>
</template>
