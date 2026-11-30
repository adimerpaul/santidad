<template>
  <q-dialog :model-value="modelValue" maximized transition-show="slide-up" transition-hide="slide-down" @update:model-value="emit('update:modelValue', $event)">
    <q-card class="bot-catalog-card column no-wrap">
      <!-- Encabezado -->
      <q-card-section class="catalog-header row items-center justify-between no-wrap q-py-md q-px-lg">
        <div class="row items-center no-wrap q-gutter-md">
          <q-avatar color="white" text-color="teal-9" icon="smart_toy" size="44px" />
          <div>
            <div class="row items-center q-gutter-sm">
              <h2 class="text-h6 text-weight-bold q-my-none text-white">Catálogo de respuestas del Bot de WhatsApp</h2>
              <q-badge color="amber-3" text-color="brown-10" class="text-weight-bold">
                <q-icon name="lock" size="13px" class="q-mr-xs" /> Solo Administrador
              </q-badge>
            </div>
            <div class="text-caption text-teal-1">
              Habilita por categoría, subcategoría o producto qué ítems puede informar el bot automáticamente (exclusivo para WhatsApp, independiente de otros módulos).
            </div>
          </div>
        </div>
        <div class="row items-center q-gutter-sm">
          <q-btn flat dense no-caps color="white" icon="refresh" label="Actualizar" :loading="loadingOverview || loadingProducts" @click="reloadAll" />
          <q-btn flat round dense color="white" icon="close" aria-label="Cerrar" v-close-popup />
        </div>
      </q-card-section>

      <!-- Mensajes de estado / error -->
      <div v-if="feedback || errorMsg" class="q-px-lg q-pt-sm">
        <q-banner v-if="errorMsg" dense rounded class="bg-red-1 text-red-10" role="alert">
          <template #avatar><q-icon name="error_outline" color="red-9" /></template>
          {{ errorMsg }}
          <template #action><q-btn flat dense no-caps label="Cerrar" @click="errorMsg = ''" /></template>
        </q-banner>
        <q-banner v-else-if="feedback" dense rounded class="bg-teal-1 text-teal-10" role="status">
          <template #avatar><q-icon name="check_circle" color="teal-8" /></template>
          {{ feedback }}
          <template #action><q-btn flat dense no-caps label="Cerrar" @click="feedback = ''" /></template>
        </q-banner>
      </div>

      <!-- Tarjetas explicativas + contadores en vivo -->
      <q-card-section class="q-px-lg q-pt-md q-pb-sm">
        <div class="guide-grid">
          <button
            v-for="opt in classificationMeta"
            :key="opt.value"
            type="button"
            class="guide-card"
            :class="[`tone-${opt.value}`, { selected: tab === 'products' && filters.classification === opt.value }]"
            @click="filterByClassification(opt.value)"
          >
            <div class="row items-center justify-between no-wrap">
              <div class="row items-center no-wrap q-gutter-xs">
                <q-icon :name="opt.icon" size="19px" :color="opt.color" />
                <strong class="guide-title">{{ opt.label }}</strong>
              </div>
              <q-badge :color="opt.badgeBg" :text-color="opt.badgeText" class="text-weight-bold text-body2">
                {{ overview.totals?.[opt.value] ?? 0 }}
              </q-badge>
            </div>
            <div class="guide-code">Código: <code>{{ opt.value }}</code></div>
            <p class="guide-desc">{{ opt.description }}</p>
          </button>
        </div>
      </q-card-section>

      <!-- Pestañas de trabajo -->
      <div class="q-px-lg">
        <q-tabs v-model="tab" dense no-caps align="left" active-color="teal-9" indicator-color="teal-8" class="text-grey-8 catalog-tabs">
          <q-tab name="categories" icon="category" label="1. Habilitar por Categorías y Subcategorías" />
          <q-tab name="products" icon="search" :label="`2. Buscador y Ajuste por Producto (${productsTotal})`" />
        </q-tabs>
        <q-separator />
      </div>

      <!-- Contenido desplazable -->
      <q-card-section class="col scroll q-px-lg q-py-md">
        <!-- PESTAÑA 1: CATEGORÍAS Y SUBCATEGORÍAS -->
        <div v-if="tab === 'categories'">
          <div class="row items-center justify-between q-col-gutter-sm q-mb-md">
            <div class="col-12 col-md-5">
              <q-input v-model.trim="categorySearch" outlined dense clearable placeholder="Filtrar categoría o subcategoría...">
                <template #prepend><q-icon name="filter_list" /></template>
              </q-input>
            </div>
            <div class="col-12 col-md-7 text-caption text-grey-8">
              <q-icon name="verified_user" color="teal-8" size="16px" class="q-mr-xs" />
              Al aplicar <strong>OTC</strong> o <strong>No regulado</strong> a una categoría entera, el sistema protege y omite automáticamente antibióticos, controlados o ítems con receta obligatoria.
            </div>
          </div>

          <q-linear-progress v-if="loadingOverview" indeterminate color="teal-8" class="q-mb-md" />

          <div v-for="cat in filteredCategories" :key="cat.id" class="category-block q-mb-md">
            <q-expansion-item
              default-opened
              header-class="category-header"
              expand-icon-class="text-teal-9"
            >
              <template #header>
                <q-item-section>
                  <div class="row items-center q-gutter-sm">
                    <span class="text-subtitle1 text-weight-bold text-teal-10">{{ cat.name }}</span>
                    <q-badge color="grey-3" text-color="grey-9">{{ cat.counts.total }} activos</q-badge>
                    <q-badge v-if="cat.counts.otc" color="teal-1" text-color="teal-10">OTC: {{ cat.counts.otc }}</q-badge>
                    <q-badge v-if="cat.counts.non_regulated" color="blue-1" text-color="blue-10">No reg.: {{ cat.counts.non_regulated }}</q-badge>
                    <q-badge v-if="cat.counts.prescription" color="amber-2" text-color="brown-10">Receta: {{ cat.counts.prescription }}</q-badge>
                    <q-badge v-if="cat.counts.controlled" color="red-1" text-color="red-10">Controlado: {{ cat.counts.controlled }}</q-badge>
                    <q-badge v-if="cat.counts.pending" color="grey-2" text-color="grey-8">Pendiente: {{ cat.counts.pending }}</q-badge>
                  </div>
                </q-item-section>
                <q-item-section side @click.stop>
                  <div class="row items-center q-gutter-xs wrap justify-end">
                    <q-btn size="sm" unelevated no-caps color="teal-8" label="Categoría a OTC" :disable="busy || !cat.counts.total" @click="confirmBulk('category', cat, 'otc')" />
                    <q-btn size="sm" outline no-caps color="blue-8" label="No regulado" :disable="busy || !cat.counts.total" @click="confirmBulk('category', cat, 'non_regulated')" />
                    <q-btn size="sm" outline no-caps color="amber-9" label="Con receta" :disable="busy || !cat.counts.total" @click="confirmBulk('category', cat, 'prescription')" />
                    <q-btn size="sm" flat no-caps color="grey-7" label="Pendiente" :disable="busy || !cat.counts.total" @click="confirmBulk('category', cat, 'pending')" />
                    <q-btn size="sm" flat dense round icon="open_in_new" color="teal-8" @click="openProductsFor(cat.id, null)">
                      <q-tooltip>Ver productos de {{ cat.name }}</q-tooltip>
                    </q-btn>
                  </div>
                </q-item-section>
              </template>

              <div v-if="cat.subcategories?.length" class="subcategories-table-wrap">
                <q-markup-table flat dense separator="horizontal" class="subcategories-table">
                  <thead>
                    <tr>
                      <th class="text-left">Subcategoría</th>
                      <th class="text-center">Activos</th>
                      <th class="text-center">OTC</th>
                      <th class="text-center">No regulado</th>
                      <th class="text-center">Receta / Ctrl.</th>
                      <th class="text-center">Pendiente</th>
                      <th class="text-right">Acción rápida para toda la subcategoría</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="sub in cat.subcategories" :key="sub.id">
                      <td class="text-left">
                        <div class="row items-center no-wrap q-gutter-xs">
                          <span class="text-weight-medium">{{ sub.name }}</span>
                          <q-badge v-if="sub.restricted_by_policy" color="red-1" text-color="red-10">
                            <q-icon name="gpp_maybe" size="13px" class="q-mr-xs" /> Restringida
                            <q-tooltip>Por seguridad sanitaria (antibióticos, controlados, receta o dispositivos), el bot no habilita respuesta automática en esta subcategoría.</q-tooltip>
                          </q-badge>
                        </div>
                      </td>
                      <td class="text-center text-weight-medium">{{ sub.counts.total }}</td>
                      <td class="text-center">
                        <span :class="sub.counts.otc ? 'text-teal-9 text-weight-bold' : 'text-grey-5'">{{ sub.counts.otc }}</span>
                      </td>
                      <td class="text-center">
                        <span :class="sub.counts.non_regulated ? 'text-blue-9 text-weight-bold' : 'text-grey-5'">{{ sub.counts.non_regulated }}</span>
                      </td>
                      <td class="text-center">
                        <span :class="(sub.counts.prescription + sub.counts.controlled) ? 'text-deep-orange-9 text-weight-bold' : 'text-grey-5'">
                          {{ sub.counts.prescription + sub.counts.controlled }}
                        </span>
                      </td>
                      <td class="text-center">
                        <span :class="sub.counts.pending ? 'text-grey-8' : 'text-grey-4'">{{ sub.counts.pending }}</span>
                      </td>
                      <td class="text-right">
                        <div class="row items-center justify-end no-wrap q-gutter-xs">
                          <q-btn
                            size="xs"
                            unelevated
                            no-caps
                            color="teal-7"
                            label="OTC"
                            :disable="busy || !sub.counts.total || sub.restricted_by_policy"
                            @click="confirmBulk('subcategory', sub, 'otc')"
                          >
                            <q-tooltip>Habilitar toda la subcategoría como OTC (solo precio y disponibilidad)</q-tooltip>
                          </q-btn>
                          <q-btn
                            size="xs"
                            outline
                            no-caps
                            color="blue-8"
                            label="No reg."
                            :disable="busy || !sub.counts.total || sub.restricted_by_policy"
                            @click="confirmBulk('subcategory', sub, 'non_regulated')"
                          >
                            <q-tooltip>Habilitar como No regulado (cuidado personal / uso general)</q-tooltip>
                          </q-btn>
                          <q-btn
                            size="xs"
                            outline
                            no-caps
                            color="amber-9"
                            label="Receta"
                            :disable="busy || !sub.counts.total"
                            @click="confirmBulk('subcategory', sub, 'prescription')"
                          >
                            <q-tooltip>Marcar con receta médica (deriva a Profesional Farmacéutico)</q-tooltip>
                          </q-btn>
                          <q-btn
                            size="xs"
                            outline
                            no-caps
                            color="red-8"
                            label="Controlado"
                            :disable="busy || !sub.counts.total"
                            @click="confirmBulk('subcategory', sub, 'controlled')"
                          >
                            <q-tooltip>Marcar como controlado / restringido</q-tooltip>
                          </q-btn>
                          <q-btn
                            size="xs"
                            flat
                            no-caps
                            color="grey-7"
                            label="Pendiente"
                            :disable="busy || !sub.counts.total"
                            @click="confirmBulk('subcategory', sub, 'pending')"
                          />
                          <q-btn size="xs" flat dense round icon="search" color="teal-8" @click="openProductsFor(cat.id, sub.id)">
                            <q-tooltip>Ver productos de esta subcategoría</q-tooltip>
                          </q-btn>
                        </div>
                      </td>
                    </tr>
                  </tbody>
                </q-markup-table>
              </div>
              <div v-else class="q-pa-sm text-caption text-grey-7">
                Esta categoría no tiene subcategorías registradas. Puedes aplicar la acción directamente desde los botones de arriba o ver sus productos.
              </div>
            </q-expansion-item>
          </div>
        </div>

        <!-- PESTAÑA 2: BUSCADOR Y AJUSTE POR PRODUCTO -->
        <div v-else>
          <div class="row q-col-gutter-sm items-center q-mb-sm">
            <div class="col-12 col-md-4">
              <q-input
                v-model="filters.search"
                debounce="300"
                outlined
                dense
                clearable
                placeholder="Buscar por nombre, marca, compuesto o código..."
                @update:model-value="resetPageAndLoad"
              >
                <template #prepend><q-icon name="search" /></template>
              </q-input>
            </div>
            <div class="col-12 col-sm-4 col-md-3">
              <q-select
                v-model="filters.category_id"
                :options="categorySelectOptions"
                emit-value
                map-options
                clearable
                outlined
                dense
                label="Categoría"
                @update:model-value="onCategoryFilterChange"
              />
            </div>
            <div class="col-12 col-sm-4 col-md-3">
              <q-select
                v-model="filters.subcategory_id"
                :options="subcategorySelectOptions"
                emit-value
                map-options
                clearable
                outlined
                dense
                label="Subcategoría"
                @update:model-value="resetPageAndLoad"
              />
            </div>
            <div class="col-12 col-sm-4 col-md-2">
              <q-select
                v-model="filters.classification"
                :options="classificationFilterOptions"
                emit-value
                map-options
                outlined
                dense
                label="Estado en el Bot"
                @update:model-value="resetPageAndLoad"
              />
            </div>
          </div>

          <!-- Barra de acciones en bloque para resultados o seleccionados -->
          <div class="bulk-bar row items-center justify-between q-pa-sm q-mb-sm">
            <div class="row items-center q-gutter-sm">
              <q-checkbox
                :model-value="allPageSelected"
                :indeterminate="somePageSelected && !allPageSelected"
                dense
                label="Seleccionar página"
                @update:model-value="toggleSelectPage"
              />
              <span class="text-caption text-grey-8">
                 Seleccionados: <strong>{{ selectedIds.length }}</strong> · Total filtrados: <strong>{{ productsTotal }}</strong>
              </span>
            </div>
            <div class="row items-center q-gutter-xs wrap">
              <q-select
                v-model="batchTarget"
                :options="classificationSelectOptions"
                emit-value
                map-options
                outlined
                dense
                style="min-width: 210px"
                label="Clasificación a aplicar"
              />
              <q-btn
                unelevated
                no-caps
                color="teal-8"
                :label="`Aplicar a seleccionados (${selectedIds.length})`"
                :disable="busy || !selectedIds.length"
                @click="applyBulkSelected"
              />
              <q-btn
                outline
                no-caps
                color="teal-9"
                :label="`Aplicar a los ${productsTotal} filtrados`"
                :disable="busy || !productsTotal"
                @click="confirmBulkFiltered"
              />
            </div>
          </div>

          <q-linear-progress v-if="loadingProducts" indeterminate color="teal-8" class="q-mb-xs" />

          <q-markup-table flat bordered dense separator="horizontal" class="products-table">
            <thead>
              <tr>
                <th style="width: 38px"></th>
                <th class="text-left">Producto</th>
                <th class="text-left">Categoría / Subcategoría</th>
                <th class="text-right">Precio ref.</th>
                <th class="text-left">Comportamiento en el Bot de WhatsApp (1 clic para guardar)</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="prod in products" :key="prod.id">
                <td>
                  <q-checkbox v-model="selectedIds" :val="prod.id" dense />
                </td>
                <td class="text-left">
                  <div class="text-weight-bold text-grey-10">{{ prod.nombre }}</div>
                  <div class="text-caption text-grey-7">
                    <span v-if="prod.marca">{{ prod.marca }}</span>
                    <span v-if="prod.nombreComun"> · {{ prod.nombreComun }}</span>
                    <span v-if="prod.registroSanitario"> · Reg.: {{ prod.registroSanitario }}</span>
                  </div>
                </td>
                <td class="text-left">
                  <div class="text-body2">{{ prod.category_name || 'Sin categoría' }}</div>
                  <div v-if="prod.subcategory_name" class="text-caption text-grey-7">{{ prod.subcategory_name }}</div>
                </td>
                <td class="text-right text-weight-medium">
                  {{ prod.precio ? `Bs ${prod.precio}` : '—' }}
                </td>
                <td class="text-left">
                  <div class="row items-center no-wrap q-gutter-xs">
                    <q-btn
                      v-for="opt in classificationMeta"
                      :key="opt.value"
                      size="xs"
                      no-caps
                      :unelevated="prod.whatsapp_classification === opt.value"
                      :outline="prod.whatsapp_classification !== opt.value"
                      :color="prod.whatsapp_classification === opt.value ? opt.color : 'grey-6'"
                      :label="opt.shortLabel"
                      :loading="savingId === prod.id"
                      :disable="busy || savingId === prod.id || (opt.value === 'otc' && !prod.can_be_otc) || (opt.value === 'non_regulated' && !prod.can_be_non_regulated)"
                      @click="changeSingleProduct(prod, opt.value)"
                    >
                      <q-tooltip>
                        <template v-if="opt.value === 'otc' && !prod.can_be_otc">
                          Restringido por política sanitaria (antibiótico, controlado, receta o dispositivo).
                        </template>
                        <template v-else-if="opt.value === 'non_regulated' && !prod.can_be_non_regulated">
                          Tiene registro sanitario o término clínico; si es de venta libre usa OTC.
                        </template>
                        <template v-else>{{ opt.label }}: {{ opt.description }}</template>
                      </q-tooltip>
                    </q-btn>
                  </div>
                </td>
              </tr>
              <tr v-if="!products.length && !loadingProducts">
                <td colspan="5" class="text-center text-grey-7 q-pa-lg">
                  No se encontraron productos activos con esos filtros.
                </td>
              </tr>
            </tbody>
          </q-markup-table>

          <div v-if="productsLastPage > 1" class="row justify-center q-mt-md">
            <q-pagination
              v-model="filters.page"
              :max="productsLastPage"
              :max-pages="7"
              direction-links
              color="teal-8"
              @update:model-value="loadProducts"
            />
          </div>
        </div>
      </q-card-section>
    </q-card>
  </q-dialog>
</template>

<script setup>
import { computed, ref, watch } from 'vue'
import { useQuasar } from 'quasar'

const props = defineProps({
  modelValue: Boolean,
  api: { type: Function, required: true }
})
const emit = defineEmits(['update:modelValue'])
const $q = useQuasar()

const classificationMeta = [
  {
    value: 'otc',
    label: 'OTC · Venta libre',
    shortLabel: 'OTC',
    icon: 'medication',
    color: 'teal-8',
    badgeBg: 'teal-8',
    badgeText: 'white',
    description: 'El bot informa SOLO precio, disponibilidad y dirección de sucursal. Nunca recomienda dosis ni usos médicos.'
  },
  {
    value: 'non_regulated',
    label: 'No regulado · Uso general',
    shortLabel: 'No reg.',
    icon: 'spa',
    color: 'blue-8',
    badgeBg: 'blue-8',
    badgeText: 'white',
    description: 'Para higiene, dermocosmética, cuidado personal, bebé o suplementos. El bot da precio, stock y sucursal.'
  },
  {
    value: 'prescription',
    label: 'Con receta médica',
    shortLabel: 'Receta',
    icon: 'assignment_ind',
    color: 'amber-9',
    badgeBg: 'amber-8',
    badgeText: 'white',
    description: 'El bot no entrega precio ni stock automático; deriva la atención a un Profesional Farmacéutico.'
  },
  {
    value: 'controlled',
    label: 'Controlado / Restringido',
    shortLabel: 'Controlado',
    icon: 'gpp_bad',
    color: 'red-8',
    badgeBg: 'red-8',
    badgeText: 'white',
    description: 'Bloqueado para respuestas automáticas en WhatsApp; pasa de inmediato a revisión especializada.'
  },
  {
    value: 'pending',
    label: 'Pendiente (Sin habilitar)',
    shortLabel: 'Pendiente',
    icon: 'hourglass_empty',
    color: 'grey-7',
    badgeBg: 'grey-4',
    badgeText: 'grey-10',
    description: 'Estado por defecto. El bot responde que aún no está habilitado en modo automático y muestra opciones.'
  }
]

const tab = ref('categories')
const overview = ref({ totals: {}, categories: [] })
const categorySearch = ref('')
const loadingOverview = ref(false)
const loadingProducts = ref(false)
const busy = ref(false)
const savingId = ref(null)
const feedback = ref('')
const errorMsg = ref('')

const products = ref([])
const productsTotal = ref(0)
const productsLastPage = ref(1)
const selectedIds = ref([])
const batchTarget = ref('otc')

const filters = ref({
  search: '',
  category_id: null,
  subcategory_id: null,
  classification: 'all',
  page: 1
})

const filteredCategories = computed(() => {
  const needle = (categorySearch.value || '').toLowerCase().trim()
  if (!needle) return overview.value.categories || []
  return (overview.value.categories || []).map(cat => {
    const catMatches = cat.name.toLowerCase().includes(needle)
    const matchingSubs = (cat.subcategories || []).filter(s => s.name.toLowerCase().includes(needle))
    if (catMatches) return cat
    if (matchingSubs.length) return { ...cat, subcategories: matchingSubs }
    return null
  }).filter(Boolean)
})

const categorySelectOptions = computed(() => [
  ...(overview.value.categories || []).map(c => ({ label: `${c.name} (${c.counts.total})`, value: c.id }))
])

const subcategorySelectOptions = computed(() => {
  const cats = overview.value.categories || []
  const source = filters.value.category_id !== null
    ? cats.filter(c => c.id === filters.value.category_id)
    : cats
  return source.flatMap(c => (c.subcategories || []).map(s => ({
    label: `${s.name} (${s.counts.total})`,
    value: s.id
  })))
})

const classificationFilterOptions = [
  { label: 'Todos los estados', value: 'all' },
  ...classificationMeta.map(m => ({ label: m.label, value: m.value }))
]

const classificationSelectOptions = classificationMeta.map(m => ({
  label: `${m.label}`,
  value: m.value
}))

const allPageSelected = computed(() =>
  products.value.length > 0 && products.value.every(p => selectedIds.value.includes(p.id))
)
const somePageSelected = computed(() =>
  products.value.some(p => selectedIds.value.includes(p.id))
)

function labelFor (val) {
  return classificationMeta.find(m => m.value === val)?.label || val
}

async function loadOverview () {
  loadingOverview.value = true
  try {
    const { data } = await props.api.get('support/bot-catalog/overview')
    overview.value = data
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'No se pudo cargar el resumen de categorías del bot.'
  } finally {
    loadingOverview.value = false
  }
}

async function loadProducts () {
  loadingProducts.value = true
  try {
    const params = {
      page: filters.value.page,
      per_page: 25,
      classification: filters.value.classification
    }
    if (filters.value.search?.trim()) params.search = filters.value.search.trim()
    if (filters.value.category_id !== null && filters.value.category_id !== undefined) params.category_id = filters.value.category_id
    if (filters.value.subcategory_id !== null && filters.value.subcategory_id !== undefined) params.subcategory_id = filters.value.subcategory_id

    const { data } = await props.api.get('support/bot-catalog/products', { params })
    products.value = data.data || []
    productsTotal.value = data.total || 0
    productsLastPage.value = data.last_page || 1
    selectedIds.value = []
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'No se pudo consultar la lista de productos.'
  } finally {
    loadingProducts.value = false
  }
}

async function reloadAll () {
  errorMsg.value = ''
  await Promise.all([loadOverview(), loadProducts()])
}

function resetPageAndLoad () {
  filters.value.page = 1
  loadProducts()
}

function onCategoryFilterChange () {
  filters.value.subcategory_id = null
  resetPageAndLoad()
}

function filterByClassification (classification) {
  filters.value.classification = classification
  filters.value.page = 1
  tab.value = 'products'
  loadProducts()
}

function openProductsFor (categoryId, subcategoryId) {
  filters.value.category_id = categoryId
  filters.value.subcategory_id = subcategoryId
  filters.value.classification = 'all'
  filters.value.page = 1
  tab.value = 'products'
  loadProducts()
}

function toggleSelectPage (checked) {
  if (checked) {
    const ids = new Set([...selectedIds.value, ...products.value.map(p => p.id)])
    selectedIds.value = [...ids]
  } else {
    const pageSet = new Set(products.value.map(p => p.id))
    selectedIds.value = selectedIds.value.filter(id => !pageSet.has(id))
  }
}

async function changeSingleProduct (prod, classification) {
  if (prod.whatsapp_classification === classification) return
  savingId.value = prod.id
  errorMsg.value = ''
  try {
    await props.api.patch(`support/bot-catalog/products/${prod.id}`, { classification })
    prod.whatsapp_classification = classification
    feedback.value = `"${prod.nombre}" quedó configurado como ${labelFor(classification)}.`
    loadOverview()
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'No se pudo actualizar la clasificación del producto.'
  } finally {
    savingId.value = null
  }
}

function confirmBulk (scope, targetItem, classification) {
  const targetLabel = labelFor(classification)
  const kindLabel = scope === 'category' ? 'categoría' : 'subcategoría'
  $q.dialog({
    title: `Actualizar ${kindLabel} para el Bot`,
    message: `¿Deseas configurar los productos activos de "${targetItem.name}" (${targetItem.counts.total} ítems) como "${targetLabel}" en el Bot de WhatsApp?`,
    cancel: { flat: true, noCaps: true, label: 'Cancelar' },
    ok: { unelevated: true, noCaps: true, color: 'teal-8', label: 'Sí, aplicar cambio' },
    persistent: true
  }).onOk(() => {
    executeBulk({
      scope,
      classification,
      ...(scope === 'category' ? { category_id: targetItem.id } : { subcategory_id: targetItem.id })
    }, targetItem.name)
  })
}

function applyBulkSelected () {
  if (!selectedIds.value.length) return
  executeBulk({
    scope: 'ids',
    classification: batchTarget.value,
    product_ids: selectedIds.value
  }, `${selectedIds.value.length} productos seleccionados`)
}

function confirmBulkFiltered () {
  if (!productsTotal.value) return
  const targetLabel = labelFor(batchTarget.value)
  $q.dialog({
    title: 'Aplicar a resultados filtrados',
    message: `¿Deseas configurar los ${productsTotal.value} productos filtrados actualmente como "${targetLabel}" en el Bot de WhatsApp?`,
    cancel: { flat: true, noCaps: true, label: 'Cancelar' },
    ok: { unelevated: true, noCaps: true, color: 'teal-8', label: 'Sí, aplicar a todos' },
    persistent: true
  }).onOk(() => {
    executeBulk({
      scope: 'filtered',
      classification: batchTarget.value,
      search: filters.value.search || null,
      category_id: filters.value.category_id,
      subcategory_id: filters.value.subcategory_id,
      current_classification: filters.value.classification
    }, `${productsTotal.value} productos filtrados`)
  })
}

async function executeBulk (payload, labelContext) {
  busy.value = true
  errorMsg.value = ''
  feedback.value = ''
  try {
    const { data } = await props.api.post('support/bot-catalog/bulk', payload)
    const skippedNote = data.skipped_restricted > 0
      ? ` (${data.skipped_restricted} productos restringidos por seguridad sanitaria se mantuvieron protegidos).`
      : '.'
    feedback.value = `Listo: se actualizaron ${data.updated} productos de ${labelContext} a "${labelFor(data.classification)}"${skippedNote}`
    await reloadAll()
  } catch (err) {
    errorMsg.value = err?.response?.data?.message || 'No se pudo completar la actualización masiva.'
  } finally {
    busy.value = false
  }
}

watch(() => props.modelValue, open => {
  if (open) {
    reloadAll()
  }
})
</script>

<style scoped>
.bot-catalog-card { background: #f8fbfa; }
.catalog-header { background: linear-gradient(135deg, #0f5245 0%, #177965 100%); }
.guide-grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(210px, 1fr));
  gap: 10px;
}
.guide-card {
  text-align: left;
  background: #ffffff;
  border: 1px solid #d5e5e0;
  border-radius: 12px;
  padding: 10px 12px;
  cursor: pointer;
  transition: transform 0.12s ease, box-shadow 0.12s ease, border-color 0.12s ease;
}
.guide-card:hover { transform: translateY(-1px); box-shadow: 0 4px 12px rgba(15, 82, 69, 0.08); }
.guide-card.selected { border: 2px solid #0f766e; background: #f0fdfa; }
.guide-title { font-size: 13px; color: #163a33; }
.guide-code { font-size: 11px; color: #5b7770; margin-top: 2px; }
.guide-desc { font-size: 12px; color: #374f49; margin: 5px 0 0; line-height: 1.35; }
.category-block {
  background: #ffffff;
  border: 1px solid #d5e5e0;
  border-radius: 12px;
  overflow: hidden;
}
.subcategories-table-wrap { border-top: 1px solid #e4efec; }
.subcategories-table th { font-size: 12px; color: #4a6861; background: #f3f9f7; }
.bulk-bar {
  background: #eaf5f2;
  border: 1px solid #cde2dc;
  border-radius: 10px;
}
.products-table { background: #ffffff; border-radius: 10px; }
</style>
