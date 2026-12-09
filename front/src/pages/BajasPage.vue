<template>
  <q-page class="q-pa-md">
    <div class="row items-center q-mb-md">
      <div class="col">
        <div class="text-h5 text-bold text-primary flex items-center">
          <q-icon name="description" class="q-mr-sm" />
          Informes de Bajas
        </div>
        <div class="text-caption text-grey-7">Gestión de informes y productos retirados</div>
      </div>
      <div class="col-auto" v-if="tab !== 'productos'">
        <q-btn
          color="primary"
          :icon="tab === 'inventario' ? 'playlist_add' : 'add'"
          :label="tab === 'inventario' ? 'Crear Control Inventario' : 'Nuevo Informe'"
          @click="tab === 'inventario' ? createControlInventario() : openCreateDialog()"
          no-caps
          unelevated
        />
      </div>
    </div>

    <q-tabs
      v-model="tab"
      dense
      class="text-grey"
      active-color="primary"
      indicator-color="primary"
      align="left"
      narrow-indicator
      @update:model-value="fetchData"
    >
      <q-tab name="informes" label="Informes Mensuales" icon="folder" />
      <q-tab v-if="isCentralOrAdmin" name="devoluciones_central" label="Devoluciones a Central" icon="swap_vertical_circle" />
      <q-tab name="inventario" label="Inventario" icon="assignment" />
      <q-tab name="motivos_sanitarios" label="Bajas Motivos Sanitarios" icon="health_and_safety" />
      <q-tab v-if="isAdmin" name="productos" label="Productos Retirados" icon="inventory" />
    </q-tabs>
    <q-separator />

    <q-card flat bordered class="q-mb-md shadow-1 q-mt-md">
      <q-card-section class="q-py-sm">
        <div class="row q-col-gutter-md items-center">
          <div class="col-12 col-sm-3">
            <q-select
              v-model="filter.agencia_id"
              :options="agencias"
              label="Sucursales"
              outlined
              dense
              emit-value
              map-options
              option-value="id"
              option-label="nombre"
              multiple
              use-chips
              clearable
              @update:model-value="fetchData"
              :disable="isAgenciaFilterDisabled"
            >
              <template v-slot:prepend>
                <q-icon name="apartment" />
              </template>
            </q-select>
          </div>
          <div class="col-6 col-sm-2">
            <q-select
              v-model="filter.mes"
              :options="mesesFiltro"
              label="Mes"
              outlined
              dense
              emit-value
              map-options
              @update:model-value="fetchData"
            >
              <template v-slot:prepend>
                <q-icon name="calendar_month" />
              </template>
            </q-select>
          </div>
          <div class="col-6 col-sm-2">
            <q-input
              v-model.number="filter.anio"
              type="number"
              label="Año"
              outlined
              dense
              @update:model-value="fetchData"
            >
              <template v-slot:prepend>
                <q-icon name="event" />
              </template>
            </q-input>
          </div>

          <div v-if="tab === 'inventario' || tab === 'informes' || tab === 'motivos_sanitarios'" class="col-12 col-sm-3">
            <q-select
              v-model="filter.estado"
              :options="estadosReporteOptions"
              label="Estado"
              outlined
              dense
              emit-value
              map-options
              clearable
              @update:model-value="fetchData"
            >
              <template v-slot:prepend>
                <q-icon name="check_circle" />
              </template>
            </q-select>
          </div>

          <div v-if="isAdmin && tab === 'productos'" class="col-12 col-sm-3 col-md-2">
            <q-select
              v-model="filter.tipo_reporte"
              :options="origenesReporteFiltro"
              label="Origen Informe"
              outlined
              dense
              emit-value
              map-options
              clearable
              @update:model-value="fetchData"
            >
              <template v-slot:prepend>
                <q-icon name="category" />
              </template>
            </q-select>
          </div>

          <div v-if="isAdmin && tab === 'productos'" class="col-12 col-sm-3 col-md-2">
            <q-select
              v-model="filter.tipo"
              :options="tiposBajaFiltro"
              label="Motivo de Baja"
              outlined
              dense
              emit-value
              map-options
              clearable
              @update:model-value="fetchData"
            >
              <template v-slot:prepend>
                <q-icon name="label" />
              </template>
            </q-select>
          </div>

          <div v-if="isAdmin && tab === 'productos'" class="col-12 col-sm-4 col-md-3">
            <q-input
              v-model="filter.search"
              label="Buscar por producto o lote..."
              placeholder="Nombre del producto, lote..."
              outlined
              dense
              clearable
              debounce="400"
              @update:model-value="fetchData"
            >
              <template v-slot:prepend>
                <q-icon name="search" />
              </template>
            </q-input>
          </div>

          <div class="col-auto">
            <q-btn
              flat
              round
              color="grey-7"
              icon="refresh"
              @click="fetchData"
              :loading="loading"
            >
              <q-tooltip>Actualizar lista</q-tooltip>
            </q-btn>
            <q-btn
              v-if="isAdmin && tab === 'productos'"
              flat
              round
              color="green-7"
              icon="file_download"
              @click="exportProductosCSV"
            >
              <q-tooltip>Exportar a Excel (CSV)</q-tooltip>
            </q-btn>
            <q-btn
              v-if="isAdmin && tab === 'productos'"
              flat
              round
              color="red-7"
              icon="picture_as_pdf"
              @click="exportProductosPDF"
            >
              <q-tooltip>Exportar a PDF</q-tooltip>
            </q-btn>
            <q-btn
              v-if="isAdmin && tab === 'productos'"
              unelevated
              no-caps
              color="primary"
              icon="edit_document"
              label="Preparar PDF"
              class="q-ml-sm"
              :disable="loading || !$store.user?.id"
              @click="openPdfEditor"
            >
              <q-tooltip>Revisar todos los resultados del filtro y ajustar el documento antes de descargarlo</q-tooltip>
            </q-btn>
          </div>
        </div>
      </q-card-section>
    </q-card>

    <div class="q-mt-md">
      <!-- Tabla de Devoluciones a Central -->
      <q-table
        v-if="tab === 'devoluciones_central'"
        :rows="devoluciones"
        :columns="columnsDevoluciones"
        row-key="id"
        flat
        bordered
        :loading="loading"
        v-model:pagination="paginationDevoluciones"
        @request="onRequestDevoluciones"
        class="shadow-1"
        :row-class="getDevolucionRowClass"
      >
        <template v-slot:body-cell-sucursal_origen="props">
          <q-td :props="props">
            <div class="text-weight-bold text-indigo-9">
              {{ props.row.report?.agencia?.nombre || 'Almacén' }}
            </div>
            <div class="text-caption text-grey-7">
              Responsable: {{ props.row.report?.user?.name || 'N/A' }}
            </div>
          </q-td>
        </template>

        <template v-slot:body-cell-producto="props">
          <q-td :props="props" style="white-space: normal; min-width: 220px; max-width: 380px; word-break: break-word; line-height: 1.2;">
            <div class="text-bold">{{ props.row.product?.nombre }}</div>
            <div class="text-caption text-grey-8">
              Lote: <span class="text-weight-bold text-indigo-8">{{ props.row.buy?.lote || 'N/A' }}</span>
              | Vence: {{ props.row.buy?.dateExpiry || 'N/A' }}
            </div>
          </q-td>
        </template>

        <template v-slot:body-cell-central_estado="props">
          <q-td :props="props" class="text-center">
            <q-chip
              :color="getCentralStatusColor(props.row.central_estado)"
              :text-color="getCentralStatusTextColor(props.row.central_estado)"
              dense
              size="sm"
              class="text-weight-bold"
            >
              <q-icon :name="getCentralStatusIcon(props.row.central_estado)" size="xs" class="q-mr-xs" />
              {{ props.row.central_estado }}
            </q-chip>
          </q-td>
        </template>

        <template v-slot:body-cell-actions="props">
          <q-td :props="props" class="text-right">
            <div class="row justify-end q-gutter-x-xs no-wrap">
              <!-- RECIBIR (Verde) -->
              <q-btn
                flat round dense
                :color="props.row.central_estado === 'RECIBIDO' ? 'positive' : 'grey-5'"
                :icon="props.row.central_estado === 'RECIBIDO' ? 'check_circle' : 'check_circle_outline'"
                size="sm"
                @click="updateCentralStatusDirect(props.row, 'RECIBIDO')"
              >
                <q-tooltip>Marcar como Recibido</q-tooltip>
              </q-btn>

              <!-- RECHAZAR (Rojo) -->
              <q-btn
                flat round dense
                :color="props.row.central_estado === 'RECHAZADO' ? 'negative' : 'grey-5'"
                :icon="props.row.central_estado === 'RECHAZADO' ? 'block' : 'do_not_disturb'"
                size="sm"
                @click="preparaRechazoCentral(props.row)"
              >
                <q-tooltip>Marcar como Rechazado</q-tooltip>
              </q-btn>

              <!-- EDITAR OBSERVACIÓN (Índigo) -->
              <q-btn
                flat round dense
                :color="props.row.central_observacion ? 'indigo' : 'grey-5'"
                :icon="props.row.central_observacion ? 'rate_review' : 'chat_bubble_outline'"
                size="sm"
                @click="preparaObservacionCentral(props.row)"
              >
                <q-tooltip>Editar Observación / Nota de Central</q-tooltip>
              </q-btn>
            </div>
          </q-td>
        </template>
      </q-table>

      <!-- Tabla de Productos Retirados -->
      <q-table
        v-else-if="isAdmin && tab === 'productos'"
        :rows="productos"
        :columns="columnsProductos"
        row-key="id"
        flat
        bordered
        :loading="loading"
        v-model:pagination="paginationProductos"
        @request="onRequestProductos"
        class="shadow-1"
      >
        <template v-slot:body-cell-origen_reporte="props">
          <q-td :props="props" class="text-center">
            <q-chip
              :color="getTipoReporteColor(props.row.report?.tipo)"
              :text-color="getTipoReporteTextColor(props.row.report?.tipo)"
              :icon="getTipoReporteIcon(props.row.report?.tipo)"
              dense
              size="sm"
              class="text-weight-bold"
            >
              {{ formatTipoReporte(props.row.report?.tipo) }}
            </q-chip>
          </q-td>
        </template>
        <template v-slot:body-cell-cantidad="props">
          <q-td :props="props" class="text-center">
            <span :class="props.row.cantidad > 0 ? 'text-positive text-bold' : 'text-negative text-bold'">
              {{ formatCantidad(props.row) }}
            </span>
          </q-td>
        </template>
        <template v-slot:body-cell-tipo="props">
          <q-td :props="props">
            <q-chip
              :color="getTipoColor(props.row.tipo)"
              :text-color="getTipoTextColor(props.row.tipo)"
              dense
              size="sm"
              class="text-weight-bold"
            >
              {{ props.row.tipo }}
            </q-chip>
          </q-td>
        </template>
        <template v-slot:body-cell-descripcion="props">
          <q-td :props="props">
            <div v-if="props.row.tipo === 'CONTEO FISICO'" class="q-mb-xs">
              <div class="text-caption text-blue-9 text-bold">
                <q-icon name="inventory" /> Sis: {{ props.row.stock_sistema }} | Fís: {{ props.row.conteo_fisico }}
              </div>
            </div>
            <div style="white-space: pre-wrap;">{{ props.row.descripcion }}</div>
          </q-td>
        </template>
        <template v-slot:body-cell-report_id="props">
          <q-td :props="props">
            <router-link :to="'/informesBajas/' + props.row.withdrawal_report_id" class="text-primary text-bold" style="text-decoration: none;">
              #{{ props.row.withdrawal_report_id }}
            </router-link>
          </q-td>
        </template>
      </q-table>

      <!-- Tabla de Reportes Mensuales / Inventario / Sanitarios -->
      <q-table
        v-else
        :rows="reports"
        :columns="columns"
        row-key="id"
        flat
        bordered
        :loading="loading"
        v-model:pagination="pagination"
        @request="onRequestReports"
        class="shadow-1"
        :row-class="getReportRowClass"
      >
        <template v-slot:body-cell-tipo="props">
          <q-td :props="props">
            <q-chip
              :color="getTipoReporteColor(getReportDisplayTipo(props.row))"
              :text-color="getTipoReporteTextColor(getReportDisplayTipo(props.row))"
              :icon="getTipoReporteIcon(getReportDisplayTipo(props.row))"
              dense
              size="sm"
              class="text-weight-bold"
            >
              {{ getReportDisplayTipo(props.row) }}
            </q-chip>
          </q-td>
        </template>

        <template v-slot:body-cell-mes="props">
          <q-td :props="props">
            {{ getMesNombre(props.row.mes) }}
          </q-td>
        </template>

        <template v-slot:body-cell-estado="props">
          <q-td :props="props" class="text-center">
            <div class="column items-center q-gutter-y-xs">
              <q-chip
                :color="props.row.estado === 'ABIERTO' ? 'green-1' : (props.row.estado === 'PENDIENTE' ? 'orange-1' : (props.row.estado === 'OBSERVADO' ? 'red-2' : 'grey-2'))"
                :text-color="props.row.estado === 'ABIERTO' ? 'green-9' : (props.row.estado === 'PENDIENTE' ? 'orange-9' : (props.row.estado === 'OBSERVADO' ? 'red-10' : 'grey-8'))"
                :icon="props.row.estado === 'ABIERTO' ? 'lock_open' : (props.row.estado === 'PENDIENTE' ? 'send' : (props.row.estado === 'OBSERVADO' ? 'warning' : 'lock'))"
                size="sm"
                class="text-weight-bold q-ma-none"
              >
                {{ props.row.estado }}
              </q-chip>
              <div
                v-if="isAdmin && tab === 'informes'"
                class="physical-delivery-pill"
                :class="{ 'physical-delivery-pill--checked': !!props.row.entregado_fisico }"
              >
                <q-checkbox
                  :model-value="!!props.row.entregado_fisico"
                  dense
                  size="xs"
                  color="positive"
                  :disable="!!savingPhysicalDelivery[props.row.id]"
                  label="Entregado en físico"
                  @update:model-value="val => toggleEntregadoFisico(props.row, val)"
                />
                <q-spinner v-if="savingPhysicalDelivery[props.row.id]" color="positive" size="12px" class="q-ml-xs" />
                <q-tooltip v-if="props.row.entregado_fisico && props.row.entregado_fisico_at">
                  Entregado en físico: {{ formatDate(props.row.entregado_fisico_at) }}
                </q-tooltip>
              </div>
            </div>
          </q-td>
        </template>

        <template v-slot:body-cell-items_count="props">
          <q-td :props="props" class="text-center">
            <q-badge color="blue-grey-6" outline>
              {{ props.row.items ? props.row.items.length : 0 }} productos
            </q-badge>
          </q-td>
        </template>

        <template v-slot:body-cell-actions="props">
          <q-td :props="props" class="text-right">
            <q-btn-group flat round>
              <q-btn
                flat
                round
                size="sm"
                color="primary"
                icon="visibility"
                :to="'/informesBajas/' + props.row.id"
              >
                <q-tooltip>Ver detalle / Gestionar</q-tooltip>
              </q-btn>
              <q-btn
                v-if="(props.row.estado === 'ABIERTO' || props.row.estado === 'PENDIENTE') && $store.user?.id === 1"
                flat
                round
                size="sm"
                color="negative"
                icon="delete"
                @click="confirmDelete(props.row)"
              >
                <q-tooltip>Eliminar informe</q-tooltip>
              </q-btn>
            </q-btn-group>
          </q-td>
        </template>
      </q-table>
    </div>

    <WithdrawalPdfEditor v-if="isAdmin" v-model="showPdfEditor" :filters="pdfEditorFilters" :scope="pdfEditorScope" />

    <q-dialog v-model="showCreateDialog" persistent>
      <q-card style="min-width: 380px">
        <q-card-section class="row items-center bg-primary text-white">
          <div class="text-h6">Crear Nuevo Informe</div>
          <q-space />
          <q-btn icon="close" flat round dense v-close-popup />
        </q-card-section>

        <q-card-section class="q-pt-md">
          <q-form @submit="createReport" class="q-gutter-md">
            <q-select
              v-model="newReport.agencia_id"
              :options="agencias"
              label="Sucursal *"
              outlined
              dense
              emit-value
              map-options
              option-value="id"
              option-label="nombre"
              :rules="[val => !!val || 'Requerido']"
              :disable="String($store.user?.id) !== '1'"
            />

            <div class="row q-col-gutter-sm">
              <div class="col-6">
                <q-select
                  v-model="newReport.mes"
                  :options="meses"
                  label="Mes *"
                  outlined
                  dense
                  emit-value
                  map-options
                  :rules="[val => !!val || 'Requerido']"
                />
              </div>
              <div class="col-6">
                <q-input
                  v-model.number="newReport.anio"
                  type="number"
                  label="Año *"
                  outlined
                  dense
                  :rules="[val => !!val || 'Requerido']"
                />
              </div>
            </div>

            <q-input
              v-model="newReport.observaciones"
              label="Observaciones"
              type="textarea"
              outlined
              dense
              rows="2"
            />

            <div class="row justify-end q-mt-md">
              <q-btn label="Cancelar" color="grey" flat v-close-popup />
              <q-btn label="Crear Informe" type="submit" color="primary" unelevated :loading="loading" />
            </div>
          </q-form>
        </q-card-section>
      </q-card>
    </q-dialog>

    <!-- Dialogo de Observación y Recepción de Central -->
    <q-dialog v-model="showCentralObsDialog" persistent>
      <q-card style="min-width: 400px">
        <q-card-section class="row items-center bg-indigo-9 text-white">
          <div class="text-h6">Recepción / Observación Central</div>
          <q-space />
          <q-btn icon="close" flat round dense v-close-popup />
        </q-card-section>
        <q-card-section class="q-pt-md" v-if="centralObsItem">
          <div class="q-mb-sm text-weight-bold text-indigo-9">
            {{ centralObsItem.product?.nombre }} (Lote: {{ centralObsItem.buy?.lote }})
          </div>
          <div class="q-mb-md">
            <div class="text-caption text-grey-7 q-mb-xs">Estado de Recepción</div>
            <q-btn-toggle
              v-model="centralObsForm.central_estado"
              spread
              no-caps
              toggle-color="indigo-9"
              color="grey-3"
              text-color="grey-7"
              :options="[
                { label: 'PENDIENTE', value: 'PENDIENTE' },
                { label: 'RECIBIDO', value: 'RECIBIDO' },
                { label: 'RECHAZADO', value: 'RECHAZADO' }
              ]"
            />
          </div>
          <q-input
            v-model="centralObsForm.central_observacion"
            type="textarea"
            label="Observaciones de Central (ej. Nota de crédito/débito, discrepancias...)"
            outlined
            dense
            rows="4"
            placeholder="Escriba aquí los detalles de la recepción del producto físico..."
            autofocus
          />
        </q-card-section>
        <q-card-actions align="right">
          <q-btn label="Cancelar" color="grey" flat v-close-popup />
          <q-btn label="Guardar" color="indigo-9" unelevated @click="saveCentralObs" :loading="loading" />
        </q-card-actions>
      </q-card>
    </q-dialog>
  </q-page>
</template>

<script>
import { exportFile } from 'quasar'
import { jsPDF } from 'jspdf'
import autoTable from 'jspdf-autotable'
import WithdrawalPdfEditor from 'components/WithdrawalPdfEditor.vue'
import { withdrawalInvoiceNumber } from 'src/utils/withdrawal-pdf'

function getTwoMonthsAgoDate () {
  const d = new Date()
  d.setMonth(d.getMonth() - 2)
  return {
    mes: d.getMonth() + 1,
    anio: d.getFullYear()
  }
}

export default {
  components: { WithdrawalPdfEditor },
  data () {
    const initialTab = localStorage.getItem('bajas_active_tab') || 'informes'
    const twoMonthsAgo = getTwoMonthsAgoDate()
    const isInventario = initialTab === 'inventario'

    const initialMes = isInventario ? (new Date().getMonth() + 1) : twoMonthsAgo.mes
    const initialAnio = isInventario ? new Date().getFullYear() : twoMonthsAgo.anio

    return {
      tab: initialTab,
      loading: false,
      reports: [],
      productos: [],
      agencias: [],
      showPdfEditor: false,
      pdfEditorFilters: {},
      pdfEditorScope: '',
      showCreateDialog: false,
      filter: {
        agencia_id: [],
        mes: initialMes,
        anio: initialAnio,
        tipo: null,
        tipo_reporte: null,
        search: '',
        estado: null
      },
      newReport: {
        agencia_id: null,
        mes: initialMes,
        anio: initialAnio,
        observaciones: '',
        tipo: 'VENCIMIENTO/DEVOLUCION',
        customTipo: ''
      },
      tiposReporteOptions: [
        { label: 'Informe de VENCIMIENTO/DEVOLUCION', value: 'VENCIMIENTO/DEVOLUCION' },
        { label: 'Informe de CONTEO FISICO', value: 'CONTEO FISICO' },
        { label: 'Informe de PRODUCTOS DAÑADOS', value: 'PRODUCTOS DAÑADOS' },
        { label: 'Informe de MOTIVOS SANITARIOS', value: 'MOTIVOS SANITARIOS' },
        { label: 'Otro (Ingresar manualmente)', value: 'OTROS' }
      ],
      savingPhysicalDelivery: {},
      columns: [
        { name: 'id', align: 'left', label: 'ID', field: 'id', sortable: true },
        { name: 'agencia', align: 'left', label: 'Sucursal', field: row => row.agencia ? row.agencia.nombre : 'N/A', sortable: true },
        { name: 'tipo', align: 'left', label: 'Tipo/Título', field: 'tipo', sortable: true },
        { name: 'mes', align: 'left', label: 'Mes', field: 'mes', sortable: true },
        { name: 'anio', align: 'left', label: 'Año', field: 'anio', sortable: true },
        { name: 'fecha_creacion', align: 'left', label: 'Fecha Creación', field: row => this.formatDate(row.created_at), sortable: true },
        { name: 'items_count', align: 'center', label: 'Productos', field: row => row.items ? row.items.length : 0 },
        { name: 'estado', align: 'center', label: 'Estado', field: 'estado', sortable: true },
        { name: 'user', align: 'left', label: 'Creado por', field: row => row.user ? row.user.name : 'N/A' },
        { name: 'actions', align: 'right', label: 'Acciones', field: 'actions' }
      ],
      columnsProductos: [
        { name: 'report_id', align: 'left', label: 'Inf. #', field: 'withdrawal_report_id', sortable: true },
        { name: 'origen_reporte', align: 'center', label: 'Origen Informe', field: row => row.report?.tipo || 'N/A', sortable: true },
        { name: 'agencia', align: 'left', label: 'Agencia', field: row => row.agencia?.nombre || (row.buy?.agencia?.nombre || 'Almacen') },
        { name: 'producto', align: 'left', label: 'Producto', field: row => row.product?.nombre },
        { name: 'lote', align: 'left', label: 'Lote', field: row => row.buy?.lote || 'N/A' },
        { name: 'factura', align: 'left', label: 'N.º factura', field: row => this.getInvoiceNumber(row) },
        { name: 'cantidad', align: 'center', label: 'Cantidad', field: 'cantidad', sortable: true },
        { name: 'precio_fact', align: 'right', label: 'Precio Fact.', field: row => row.product?.precio ? (row.product.precio / 1.3).toFixed(2) : '0.00', sortable: true },
        { name: 'total_perdida', align: 'right', label: 'Total', field: row => row.product?.precio ? (row.cantidad * (row.product.precio / 1.3)).toFixed(2) : '0.00', sortable: true },
        { name: 'tipo', align: 'center', label: 'Motivo', field: 'tipo', sortable: true },
        { name: 'descripcion', align: 'left', label: 'Descripción', field: 'descripcion' },
        { name: 'fecha', align: 'left', label: 'Fecha/Hora', field: row => this.formatDate(row.created_at), sortable: true }
      ],
      pagination: {
        sortBy: 'id',
        descending: true,
        page: 1,
        rowsPerPage: 20,
        rowsNumber: 0
      },
      paginationProductos: {
        sortBy: 'id',
        descending: true,
        page: 1,
        rowsPerPage: 20,
        rowsNumber: 0
      },
      meses: [
        { label: 'Enero', value: 1 }, { label: 'Febrero', value: 2 }, { label: 'Marzo', value: 3 },
        { label: 'Abril', value: 4 }, { label: 'Mayo', value: 5 }, { label: 'Junio', value: 6 },
        { label: 'Julio', value: 7 }, { label: 'Agosto', value: 8 }, { label: 'Septiembre', value: 9 },
        { label: 'Octubre', value: 10 }, { label: 'Noviembre', value: 11 }, { label: 'Diciembre', value: 12 }
      ],
      origenesReporteFiltro: [
        { label: 'Todos los orígenes', value: null },
        { label: '📁 Informes Mensuales', value: 'VENCIMIENTO/DEVOLUCION' },
        { label: '📋 Inventario (Conteo Físico)', value: 'CONTEO FISICO' },
        { label: '🩺 Bajas Motivos Sanitarios', value: 'MOTIVOS SANITARIOS' }
      ],
      tiposBajaFiltro: [
        { label: 'Todos los motivos', value: null },
        { label: 'VENCIMIENTO', value: 'VENCIMIENTO' },
        { label: 'DEVOLUCION A PROVEEDOR', value: 'DEVOLUCION A PROVEEDOR' },
        { label: 'CONTEO FISICO', value: 'CONTEO FISICO' },
        { label: 'PRODUCTO DAÑADO', value: 'PRODUCTO DAÑADO' },
        { label: 'OTRO', value: 'OTRO' }
      ],
      columnsDevoluciones: [
        { name: 'sucursal_origen', align: 'left', label: 'Sucursal Origen', sortable: true },
        { name: 'producto', align: 'left', label: 'Producto / Lote', sortable: true },
        { name: 'cantidad', align: 'center', label: 'Cantidad', field: 'cantidad', sortable: true },
        { name: 'fecha_envio', align: 'left', label: 'Fecha Envío', field: row => this.formatDate(row.created_at), sortable: true },
        { name: 'central_estado', align: 'center', label: 'Estado Recepción', field: 'central_estado', sortable: true },
        { name: 'central_observacion', align: 'left', label: 'Observaciones Central', field: 'central_observacion' },
        { name: 'actions', align: 'right', label: 'Acciones' }
      ],
      paginationDevoluciones: {
        sortBy: 'id',
        descending: true,
        page: 1,
        rowsPerPage: 20,
        rowsNumber: 0
      },
      devoluciones: [],
      showCentralObsDialog: false,
      centralObsItem: null,
      centralObsForm: {
        central_estado: 'PENDIENTE',
        central_observacion: ''
      }
    }
  },
  computed: {
    isAdmin () {
      return String(this.$store.user?.id) === '1'
    },
    estadosReporteOptions () {
      const base = [
        { label: 'Abierto', value: 'ABIERTO' },
        { label: 'Pendiente', value: 'PENDIENTE' },
        { label: 'Observado', value: 'OBSERVADO' },
        { label: 'Revisado', value: 'REVISADO' }
      ]
      if (this.isAdmin && this.tab === 'informes') {
        return [
          ...base,
          { label: 'Entregado en físico', value: 'ENTREGADO_FISICO' },
          { label: 'Sin entregar en físico', value: 'NO_ENTREGADO_FISICO' }
        ]
      }
      return base
    },
    mesesFiltro () {
      return [{ label: 'Todos los meses', value: null }, ...this.meses]
    },
    isCentralOrAdmin () {
      return String(this.$store.user?.id) === '1' || String(this.$store.user?.agencia_id) === '1'
    },
    isAgenciaFilterDisabled () {
      const userId = String(this.$store.user?.id)
      const userAgenciaId = String(this.$store.user?.agencia_id)

      if (userId === '1') return false

      if (userAgenciaId === '1') {
        return this.tab !== 'devoluciones_central'
      }

      return true
    }
  },
  watch: {
    '$store.user': {
      handler (newUser) {
        if (String(newUser?.id) !== '1') {
          this.productos = []
          this.showPdfEditor = false
          if (this.tab === 'productos') this.tab = 'informes'
          if (this.filter?.estado === 'ENTREGADO_FISICO' || this.filter?.estado === 'NO_ENTREGADO_FISICO') {
            this.filter.estado = null
          }
        }
        if (newUser && newUser.id) {
          this.applyUserSessionRules()
        }
      },
      deep: true
    }
  },
  created () {
    this.getAgencias()
    if (this.$store.user && this.$store.user.id) {
      this.applyUserSessionRules()
    }
  },
  methods: {
    getInvoiceNumber: withdrawalInvoiceNumber,
    openPdfEditor () {
      if (this.loading || !this.isAdmin) return
      // Freeze the filter so later changes cannot silently alter an open document.
      this.pdfEditorFilters = JSON.parse(JSON.stringify({
        agencia_id: this.filter.agencia_id,
        mes: this.filter.mes,
        anio: this.filter.anio,
        tipo: this.filter.tipo,
        tipo_reporte: this.filter.tipo_reporte,
        search: this.filter.search
      }))
      const selected = (this.filter.agencia_id || []).map(id => this.agencias.find(agency => String(agency.id) === String(id))?.nombre || 'Sucursal #' + id)
      this.pdfEditorScope = [
        selected.length ? selected.join(', ') : 'Todas las sucursales autorizadas',
        (this.filter.mes ? this.getMesNombre(this.filter.mes) : 'Todos los meses') + ' / ' + this.filter.anio,
        this.filter.tipo_reporte ? this.formatTipoReporte(this.filter.tipo_reporte) : 'Todos los orígenes',
        this.filter.tipo || 'Todos los motivos',
        this.filter.search ? 'Búsqueda: ' + this.filter.search : ''
      ].filter(Boolean).join(' · ')
      this.showPdfEditor = true
    },
    applyUserSessionRules () {
      if (this.$store && this.$store.user && this.$store.user.id) {
        const userId = String(this.$store.user.id)
        const userAgenciaId = String(this.$store.user.agencia_id)

        if (userId !== '1') {
          if (userAgenciaId === '1') {
            if (this.tab === 'devoluciones_central') {
              this.filter.agencia_id = []
            } else {
              this.filter.agencia_id = [1]
            }
          } else {
            this.filter.agencia_id = [this.$store.user.agencia_id]
          }
        } else {
          this.filter.agencia_id = []
        }
        this.fetchData()
      }
    },
    getAgencias () {
      this.$axios.get('agencias').then(res => {
        this.agencias = res.data
        if (this.$store && this.$store.user && this.$store.user.agencia_id) {
          this.newReport.agencia_id = this.$store.user.agencia_id
        }
      }).catch(err => {
        console.error('Error al cargar agencias:', err)
        this.$q.notify({ color: 'negative', message: 'Error al cargar el listado de sucursales' })
      })
    },
    getReportRowClass (row) {
      if (row.estado === 'OBSERVADO') return 'bg-report-observado'
      return ''
    },
    toggleEntregadoFisico (row, nuevoValor) {
      if (!this.isAdmin || this.tab !== 'informes' || !row?.id) return
      if (this.savingPhysicalDelivery[row.id]) return
      const valorBool = !!nuevoValor
      const previoValor = !!row.entregado_fisico
      const previaFecha = row.entregado_fisico_at || null

      row.entregado_fisico = valorBool
      this.savingPhysicalDelivery = { ...this.savingPhysicalDelivery, [row.id]: true }

      this.$axios.patch(`withdrawal-reports/${row.id}/physical-delivery`, {
        entregado_fisico: valorBool
      }).then(res => {
        row.entregado_fisico = !!res.data?.entregado_fisico
        row.entregado_fisico_at = res.data?.entregado_fisico_at || null
        this.$q.notify({
          color: 'positive',
          icon: row.entregado_fisico ? 'inventory' : 'undo',
          message: row.entregado_fisico
            ? `Informe #${row.id} marcado como entregado en físico`
            : `Se quitó la marca de entrega en físico del informe #${row.id}`,
          timeout: 2000
        })
        if (this.filter?.estado === 'ENTREGADO_FISICO' || this.filter?.estado === 'NO_ENTREGADO_FISICO') {
          this.getReports()
        }
      }).catch(err => {
        row.entregado_fisico = previoValor
        row.entregado_fisico_at = previaFecha
        this.$q.notify({
          color: 'negative',
          message: err.response?.data?.message || 'No se pudo actualizar la entrega en físico'
        })
      }).finally(() => {
        const next = { ...this.savingPhysicalDelivery }
        delete next[row.id]
        this.savingPhysicalDelivery = next
      })
    },
    fetchData () {
      if (!this.$store.user?.id) return
      if (!this.isAdmin && this.tab === 'productos') {
        this.tab = 'informes'
        this.productos = []
        this.showPdfEditor = false
      }
      if ((!this.isAdmin || this.tab !== 'informes') && (this.filter?.estado === 'ENTREGADO_FISICO' || this.filter?.estado === 'NO_ENTREGADO_FISICO')) {
        this.filter.estado = null
      }
      this.pagination.page = 1
      this.paginationProductos.page = 1
      this.paginationDevoluciones.page = 1

      localStorage.setItem('bajas_active_tab', this.tab)

      if (this.$store && this.$store.user) {
        const userId = String(this.$store.user.id)
        const userAgenciaId = String(this.$store.user.agencia_id)

        if (userId !== '1') {
          if (userAgenciaId === '1') {
            if (this.tab === 'devoluciones_central') {
              if (this._lastTab !== 'devoluciones_central') {
                this.filter.agencia_id = []
              }
            } else {
              this.filter.agencia_id = [1]
            }
          } else {
            this.filter.agencia_id = [this.$store.user.agencia_id]
          }
        }
      }
      if (this._lastTab !== this.tab) {
        if (this.tab === 'inventario') {
          this.filter.mes = (new Date().getMonth() + 1)
          this.filter.anio = new Date().getFullYear()
        } else if (this.tab === 'informes') {
          const d = getTwoMonthsAgoDate()
          this.filter.mes = d.mes
          this.filter.anio = d.anio
        }
      }
      this._lastTab = this.tab

      if (this.tab === 'devoluciones_central') {
        this.getDevoluciones()
      } else if (this.tab === 'informes' || this.tab === 'inventario' || this.tab === 'motivos_sanitarios') {
        this.getReports()
      } else {
        this.getProductos()
      }
    },
    getReports (props) {
      this.loading = true
      const { page, rowsPerPage, sortBy, descending } = props?.pagination || this.pagination

      let tipoFiltro = null
      if (this.tab === 'informes') {
        tipoFiltro = 'VENCIMIENTO/DEVOLUCION'
      } else if (this.tab === 'inventario') {
        tipoFiltro = 'CONTEO FISICO'
      } else if (this.tab === 'motivos_sanitarios') {
        tipoFiltro = 'MOTIVOS SANITARIOS'
      }

      this.$axios.get('withdrawal-reports', {
        params: {
          page,
          rowsPerPage,
          sortBy,
          descending,
          agencia_id: this.filter.agencia_id,
          mes: this.filter.mes,
          anio: this.filter.anio,
          tipo: tipoFiltro,
          estado: this.filter.estado
        }
      }).then(res => {
        this.reports = res.data.data
        this.pagination.page = res.data.current_page
        this.pagination.rowsPerPage = res.data.per_page
        this.pagination.rowsNumber = res.data.total
        this.pagination.sortBy = sortBy
        this.pagination.descending = descending
      }).catch(err => {
        console.error('Error al cargar informes', err)
      }).finally(() => {
        this.loading = false
      })
    },
    getProductos (props) {
      if (!this.isAdmin) return
      this.loading = true
      const { page, rowsPerPage, sortBy, descending } = props?.pagination || this.paginationProductos

      this.$axios.get('withdrawal-reports/all-items', {
        params: {
          page,
          rowsPerPage,
          sortBy,
          descending,
          agencia_id: this.filter.agencia_id,
          mes: this.filter.mes,
          anio: this.filter.anio,
          tipo: this.filter.tipo,
          tipo_reporte: this.filter.tipo_reporte,
          search: this.filter.search
        }
      }).then(res => {
        if (!this.isAdmin) return
        this.productos = res.data.data
        this.paginationProductos.page = res.data.current_page
        this.paginationProductos.rowsPerPage = res.data.per_page
        this.paginationProductos.rowsNumber = res.data.total
        this.paginationProductos.sortBy = sortBy
        this.paginationProductos.descending = descending
      }).catch(err => {
        console.error('Error al cargar productos', err)
      }).finally(() => {
        this.loading = false
      })
    },
    onRequestReports (props) {
      this.getReports(props)
    },
    onRequestProductos (props) {
      this.getProductos(props)
    },
    getMesNombre (num) {
      if (!num) return 'N/A'
      const m = this.meses.find(m => m.value === num)
      return m ? m.label : num
    },
    formatCantidad (row) {
      if (!row) return ''
      if (row.cantidad > 0) return `+${row.cantidad}`
      if (row.cantidad < 0) return `${row.cantidad}`
      return row.cantidad
    },
    formatDate (dateString) {
      if (!dateString) return 'N/A'
      const date = new Date(dateString)
      return date.toLocaleDateString('es-ES') + ' ' + date.toLocaleTimeString('es-ES', { hour: '2-digit', minute: '2-digit' })
    },
    getTipoColor (tipo) {
      switch (tipo) {
        case 'VENCIMIENTO': return 'red-1'
        case 'PRODUCTO DAÑADO': return 'red-2'
        case 'DEVOLUCION A PROVEEDOR': return 'orange-1'
        case 'CONTEO FISICO': return 'blue-1'
        default: return 'grey-2'
      }
    },
    getTipoTextColor (tipo) {
      switch (tipo) {
        case 'VENCIMIENTO': return 'red-9'
        case 'PRODUCTO DAÑADO': return 'red-8'
        case 'DEVOLUCION A PROVEEDOR': return 'orange-9'
        case 'CONTEO FISICO': return 'blue-9'
        default: return 'grey-9'
      }
    },
    createControlInventario () {
      if (this.loading) return
      this.loading = true
      const userAgenciaId = this.$store?.user?.agencia_id
      const payload = {
        agencia_id: userAgenciaId || 1,
        mes: (new Date().getMonth() + 1),
        anio: new Date().getFullYear(),
        tipo: 'CONTEO FISICO',
        observaciones: 'Control de Inventario automático'
      }

      this.$axios.post('withdrawal-reports', payload)
        .then(res => {
          this.$q.notify({ color: 'positive', message: 'Control de Inventario creado correctamente', icon: 'check' })
          this.fetchData()
          this.$router.push('/informesBajas/' + res.data.id)
        })
        .catch(err => {
          this.$q.notify({ color: 'negative', message: err.response?.data?.message || 'Error al crear control de inventario' })
        })
        .finally(() => {
          this.loading = false
        })
    },
    openCreateDialog () {
      let tipoReporte = 'VENCIMIENTO/DEVOLUCION'
      let dateObj = getTwoMonthsAgoDate()

      if (this.tab === 'inventario') {
        tipoReporte = 'CONTEO FISICO'
        dateObj = {
          mes: (new Date().getMonth() + 1),
          anio: new Date().getFullYear()
        }
      } else if (this.tab === 'motivos_sanitarios') {
        tipoReporte = 'MOTIVOS SANITARIOS'
        dateObj = getTwoMonthsAgoDate()
      } else {
        dateObj = getTwoMonthsAgoDate()
      }

      this.newReport = {
        agencia_id: this.$store?.user?.agencia_id || null,
        mes: dateObj.mes,
        anio: dateObj.anio,
        observaciones: '',
        tipo: tipoReporte,
        customTipo: ''
      }
      this.showCreateDialog = true
    },
    createReport () {
      if (this.loading) return
      this.loading = true
      const payload = { ...this.newReport }
      delete payload.customTipo

      this.$axios.post('withdrawal-reports', payload)
        .then(res => {
          this.$q.notify({ color: 'positive', message: 'Informe creado correctamente', icon: 'check' })
          this.showCreateDialog = false
          this.fetchData()
          this.$router.push('/informesBajas/' + res.data.id)
        })
        .catch(err => {
          this.$q.notify({ color: 'negative', message: err.response?.data?.message || 'Error al crear informe' })
        })
        .finally(() => {
          this.loading = false
        })
    },
    formatTipoReporte (tipo) {
      if (!tipo) return 'N/A'
      if (tipo.includes('VENCIMIENTO') || tipo.includes('VENCIDOS') || tipo.includes('DEVOLUCION')) return 'Informe Mensual'
      if (tipo.includes('CONTEO')) return 'Inventario'
      if (tipo.includes('DAÑADOS') || tipo.includes('DANADO')) return 'Productos Dañados'
      if (tipo.includes('SANITARIOS')) return 'Motivos Sanitarios'
      return tipo
    },
    getTipoReporteColor (tipo) {
      if (!tipo) return 'indigo-1'
      if (tipo.includes('VENCIMIENTO') || tipo.includes('VENCIDOS') || tipo.includes('DEVOLUCION')) return 'red-1'
      if (tipo.includes('CONTEO')) return 'blue-1'
      if (tipo.includes('DAÑADOS')) return 'orange-1'
      if (tipo.includes('SANITARIOS')) return 'teal-1'
      return 'indigo-1'
    },
    getTipoReporteTextColor (tipo) {
      if (!tipo) return 'indigo-9'
      if (tipo.includes('VENCIMIENTO') || tipo.includes('VENCIDOS') || tipo.includes('DEVOLUCION')) return 'red-9'
      if (tipo.includes('CONTEO')) return 'blue-9'
      if (tipo.includes('DAÑADOS')) return 'orange-9'
      if (tipo.includes('SANITARIOS')) return 'teal-9'
      return 'indigo-9'
    },
    getTipoReporteIcon (tipo) {
      if (!tipo) return 'description'
      if (tipo.includes('VENCIMIENTO') || tipo.includes('VENCIDOS') || tipo.includes('DEVOLUCION')) return 'warning'
      if (tipo.includes('CONTEO')) return 'inventory'
      if (tipo.includes('DAÑADOS')) return 'dangerous'
      if (tipo.includes('SANITARIOS')) return 'health_and_safety'
      return 'description'
    },
    getReportDisplayTipo (row) {
      if (!row) return ''
      const isVencimientoDevolucion =
        row.tipo === 'VENCIMIENTO/DEVOLUCION' ||
        row.tipo === 'VENCIMIENTO' ||
        row.tipo === 'DEVOLUCION' ||
        row.tipo === 'VENCIDOS/DEVOLUCIONES'

      if (!isVencimientoDevolucion) {
        return row.tipo
      }

      if (!row.items || row.items.length === 0) {
        return row.tipo === 'VENCIDOS/DEVOLUCIONES' ? 'VENCIMIENTO/DEVOLUCION' : row.tipo
      }

      const motives = new Set(row.items.map(item => item.tipo))

      const hasVencimiento = motives.has('VENCIMIENTO')
      const hasDevolucion = motives.has('DEVOLUCION A PROVEEDOR') || motives.has('DEVOLUCION')

      if (hasVencimiento && hasDevolucion) {
        return 'VENCIMIENTO/DEVOLUCION'
      } else if (hasDevolucion) {
        return 'DEVOLUCION'
      } else if (hasVencimiento) {
        return 'VENCIMIENTO'
      }

      return row.tipo === 'VENCIDOS/DEVOLUCIONES' ? 'VENCIMIENTO/DEVOLUCION' : row.tipo
    },
    confirmDelete (report) {
      this.$q.dialog({
        title: 'Confirmar Eliminación',
        message: `¿Estás seguro de eliminar el informe #${report.id}? Se restaurará el stock de todos los productos incluidos.`,
        cancel: true,
        persistent: true,
        ok: { color: 'negative', label: 'Eliminar', unelevated: true }
      }).onOk(() => {
        this.deleteReport(report.id)
      })
    },
    deleteReport (id) {
      this.loading = true
      this.$axios.delete(`withdrawal-reports/${id}`)
        .then(() => {
          this.$q.notify({ color: 'positive', message: 'Informe eliminado correctamente' })
          this.getReports()
        })
        .catch(err => {
          this.$q.notify({ color: 'negative', message: err.response?.data?.message || 'Error al eliminar informe' })
          this.loading = false
        })
    },
    exportProductosCSV () {
      if (!this.isAdmin) return
      let content = '\ufeffInf. #,Origen,Agencia,Producto,Lote,Factura,Cantidad,Precio Fact.,Total,Motivo,Fecha/Hora\n'
      this.productos.forEach(row => {
        const reportId = row.withdrawal_report_id || ''
        const origen = this.formatTipoReporte(row.report?.tipo)
        const agencia = row.agencia?.nombre || (row.buy?.agencia?.nombre || 'Almacen')
        const producto = row.product?.nombre || ''
        const lote = row.buy?.lote || 'N/A'
        const cantidad = row.cantidad
        const precioFact = row.product?.precio ? (row.product.precio / 1.3).toFixed(2) : '0.00'
        const total = row.product?.precio ? (row.cantidad * (row.product.precio / 1.3)).toFixed(2) : '0.00'
        const tipo = row.tipo || ''
        const fecha = this.formatDate(row.created_at)

        const safeStr = (str) => `"${String(str).replace(/"/g, '""')}"`
        content += `${reportId},${safeStr(origen)},${safeStr(agencia)},${safeStr(producto)},${safeStr(lote)},${safeStr(this.getInvoiceNumber(row))},${cantidad},${precioFact},${total},${tipo},${fecha}\n`
      })

      const status = exportFile('productos_retirados.csv', content, 'text/csv')
      if (status !== true) {
        this.$q.notify({ message: 'El navegador denegó la descarga', color: 'negative', icon: 'warning' })
      }
    },
    exportProductosPDF () {
      if (!this.isAdmin) return
      const doc = jsPDF({ orientation: 'landscape' })
      const pW = doc.internal.pageSize.getWidth()
      const pH = doc.internal.pageSize.getHeight()

      doc.setFillColor(41, 128, 185)
      doc.rect(0, 0, pW, 40, 'F')
      doc.setTextColor(255, 255, 255)
      doc.setFontSize(22)
      doc.setFont('helvetica', 'bold')
      doc.text('REPORTE DE PRODUCTOS RETIRADOS', 14, 25)

      const tableData = this.productos.map(row => {
        const precioFact = row.product?.precio ? (row.product.precio / 1.3).toFixed(2) : '0.00'
        const total = row.product?.precio ? (row.cantidad * (row.product.precio / 1.3)).toFixed(2) : '0.00'
        return [
          row.withdrawal_report_id,
          this.formatTipoReporte(row.report?.tipo),
          row.agencia?.nombre || (row.buy?.agencia?.nombre || 'Almacen'),
          row.product?.nombre,
          row.buy?.lote || 'N/A',
          this.getInvoiceNumber(row),
          { content: this.formatCantidad(row), styles: { fontStyle: 'bold', halign: 'center', textColor: row.cantidad > 0 ? [46, 204, 113] : [231, 76, 60] } },
          precioFact,
          { content: total, styles: { fontStyle: 'bold', halign: 'right', textColor: row.cantidad > 0 ? [46, 204, 113] : [231, 76, 60] } },
          row.tipo,
          this.formatDate(row.created_at)
        ]
      })

      autoTable(doc, {
        startY: 50,
        head: [['INF. #', 'ORIGEN', 'AGENCIA', 'PRODUCTO', 'LOTE', 'FACTURA', 'CANT.', 'PRECIO FACT.', 'TOTAL', 'MOTIVO', 'FECHA/HORA']],
        body: tableData,
        theme: 'grid',
        headStyles: { fillColor: [41, 128, 185], fontSize: 8, fontStyle: 'bold', halign: 'center', lineColor: [255, 255, 255], lineWidth: 0.1 },
        bodyStyles: { fontSize: 7.5, lineColor: [220, 220, 220], lineWidth: 0.1 },
        columnStyles: { 5: { cellWidth: 20 }, 6: { cellWidth: 12 }, 7: { cellWidth: 16 }, 8: { cellWidth: 16 }, 9: { cellWidth: 24 }, 10: { cellWidth: 25 } },
        didDrawPage: (data) => {
          doc.setFontSize(8)
          doc.setTextColor(150)
          doc.text(`Página ${data.pageNumber}`, pW - 20, pH - 10, { align: 'right' })
        }
      })

      doc.save('productos_retirados.pdf')
    },
    getDevoluciones (props) {
      this.loading = true
      const { page, rowsPerPage, sortBy, descending } = props?.pagination || this.paginationDevoluciones

      this.$axios.get('withdrawal-reports/central-returns', {
        params: {
          page,
          rowsPerPage,
          sortBy,
          descending,
          agencia_id: this.filter.agencia_id,
          mes: this.filter.mes,
          anio: this.filter.anio
        }
      }).then(res => {
        this.devoluciones = res.data.data
        this.paginationDevoluciones.page = res.data.current_page
        this.paginationDevoluciones.rowsPerPage = res.data.per_page
        this.paginationDevoluciones.rowsNumber = res.data.total
        this.paginationDevoluciones.sortBy = sortBy
        this.paginationDevoluciones.descending = descending
      }).catch(err => {
        console.error('Error al cargar devoluciones a central', err)
      }).finally(() => {
        this.loading = false
      })
    },
    onRequestDevoluciones (props) {
      this.getDevoluciones(props)
    },
    getDevolucionRowClass (row) {
      switch (row.central_estado) {
        case 'RECIBIDO': return 'bg-aceptado'
        case 'RECHAZADO': return 'bg-rechazado'
        default: return ''
      }
    },
    getCentralStatusColor (status) {
      switch (status) {
        case 'RECIBIDO': return 'positive'
        case 'RECHAZADO': return 'negative'
        default: return 'grey-7'
      }
    },
    getCentralStatusTextColor (status) {
      return 'white'
    },
    getCentralStatusIcon (status) {
      switch (status) {
        case 'RECIBIDO': return 'check_circle'
        case 'RECHAZADO': return 'block'
        default: return 'hourglass_empty'
      }
    },
    updateCentralStatusDirect (item, status) {
      this.loading = true
      this.$axios.put(`withdrawal-reports/central-returns/${item.id}`, {
        central_estado: status,
        central_observacion: item.central_observacion
      }).then(() => {
        this.$q.notify({ color: 'positive', message: 'Estado de recepción actualizado con éxito' })
        this.fetchData()
      }).catch(err => {
        console.error(err)
        this.$q.notify({ color: 'negative', message: err.response?.data?.message || 'Error al actualizar recepción' })
      }).finally(() => {
        this.loading = false
      })
    },
    preparaRechazoCentral (item) {
      this.centralObsItem = item
      this.centralObsForm = {
        central_estado: 'RECHAZADO',
        central_observacion: item.central_observacion || ''
      }
      this.showCentralObsDialog = true
    },
    preparaObservacionCentral (item) {
      this.centralObsItem = item
      this.centralObsForm = {
        central_estado: item.central_estado || 'PENDIENTE',
        central_observacion: item.central_observacion || ''
      }
      this.showCentralObsDialog = true
    },
    saveCentralObs () {
      this.loading = true
      this.$axios.put(`withdrawal-reports/central-returns/${this.centralObsItem.id}`, {
        central_estado: this.centralObsForm.central_estado,
        central_observacion: this.centralObsForm.central_observacion
      }).then(() => {
        this.$q.notify({ color: 'positive', message: 'Observación guardada con éxito' })
        this.showCentralObsDialog = false
        this.fetchData()
      }).catch(err => {
        console.error(err)
        this.$q.notify({ color: 'negative', message: err.response?.data?.message || 'Error al guardar observación' })
      }).finally(() => {
        this.loading = false
      })
    }
  }
}
</script>

<style scoped>
.bg-aceptado {
  background-color: #e8f5e9 !important;
}
.bg-rechazado {
  background-color: #ffebee !important;
}
.bg-report-observado {
  background-color: #ffe0b2 !important;
}
.physical-delivery-pill {
  display: inline-flex;
  align-items: center;
  padding: 2px 8px 2px 4px;
  border-radius: 999px;
  border: 1px solid #cbd5e1;
  background-color: #f8fafc;
  color: #475569;
  font-size: 11px;
  font-weight: 600;
  white-space: nowrap;
  transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
}
.physical-delivery-pill--checked {
  border-color: #86efac;
  background-color: #ecfdf5;
  color: #166534;
}
</style>
