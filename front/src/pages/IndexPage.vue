<template>
  <q-page class="bg-grey-2 q-pa-xs">
    <div class="row">
      <div class="col-6 col-md-2 bg-white">
        <q-input dense outlined v-model="dateIni" label="Fecha inicial" type="datetime-local" required />
      </div>
      <div class="col-6 col-md-2 bg-white">
        <q-input dense outlined v-model="dateFin" label="Fecha final" type="datetime-local" required />
      </div>
      <div class="col-12 col-md-2 bg-white">
        <q-select dense outlined v-model="agencia" label="Agencia" :options="agencias" hint="Agencia de la venta"
                  emit-value map-options option-value="id" option-label="nombre" :disable="this.$store.user.id!=1" />
        <!--        <pre>{{agencias}}</pre>-->
      </div>
      <div class="col-12 col-md-2 bg-white">
        <q-select dense outlined v-model="user" label="Usuario" :options="usersPorAgencia" hint="Usuario de la venta"
                  emit-value map-options option-value="id" option-label="name" />
        <!--        <pre>{{users}}</pre>-->
      </div>
      <div class="col-6 col-md-1 text-center">
        <q-btn icon="refresh" dense size="sm" no-caps @click="salesGet" label="Actualizar" color="primary">
          <q-tooltip>Actualizar</q-tooltip>
        </q-btn>
      </div>
      <div class="col-12 col-md-2 text-center" v-if="salesPendientes.length">
        <q-btn icon="cloud_upload" dense size="sm" no-caps color="orange-8"
               :label="`Enviar pendientes (${salesPendientes.length})`"
               :loading="loadingPendientes" @click="enviarPendientes">
          <template v-slot:loading>
            <q-spinner-dots class="q-mr-xs"/>{{ progresoPendientes.actual }}/{{ progresoPendientes.total }}
          </template>
          <q-tooltip>Enviar a SIAT todas las facturas pendientes de la lista</q-tooltip>
        </q-btn>
      </div>
      <div class="col-12 col-md-1 text-center">
        <q-btn color="black" no-caps flat icon="o_file_download" size="sm">
          <div class="q-page-xs subrayado">  Reportes</div>
          <q-menu>
            <q-list>
              <q-item clickable v-close-popup @click="reportTotal('')">
                <q-item-section>Reporte de ventas</q-item-section>
              </q-item>
              <q-item clickable v-close-popup @click="reportTotal('Ingreso')">
                <q-item-section>Reporte de ingresos</q-item-section>
              </q-item>
              <q-item clickable v-close-popup @click="reportTotal('Egreso')">
                <q-item-section>Reporte de egresos</q-item-section>
              </q-item>
            </q-list>
          </q-menu>
        </q-btn>
      </div>
      <div class="col-12 col-md-2 text-right">
        <q-btn :loading="loading" color="green-4" size="sm" dense rounded no-caps icon="add_circle_outline" label="Nuevo venta" to="/sale">
          <q-tooltip>Crear nueva venta</q-tooltip>
        </q-btn>
        <q-btn :loading="loading" color="red-4" size="sm" dense rounded no-caps icon="remove_circle_outline" label="Nuevo gasto" @click="saleAddGasto" v-if="this.$store.user.id==1">
          <q-tooltip>Crear nuevo gasto</q-tooltip>
        </q-btn>
      </div>
      <div class="col-12 col-md-4 q-pa-xs">
        <q-card class="" flat bordered>
          <q-tooltip anchor="top middle" self="bottom middle">
            Total de ventas
          </q-tooltip>
          <q-card-section class="q-pa-none">
            <q-item>
              <q-item-section avatar>
                <q-btn icon="o_stacked_bar_chart" size="22px" color="grey-7" class="bg-grey-2"  flat />
              </q-item-section>
              <q-item-section>
                <q-item-label class="text-subtitle2 text-grey">Total referencia</q-item-label>
                <q-item-label v-if="isAdmin" class="text-bold text-h6">{{totalGanancias}} Bs</q-item-label>
                <q-item-label v-else class="text-bold text-h6 text-grey-4"><q-icon name="lock" size="18px" class="q-mr-xs"/>Restringido</q-item-label>
              </q-item-section>
            </q-item>
          </q-card-section>
        </q-card>
      </div>
      <div class="col-12 col-md-4 q-pa-xs">
        <q-card class="" flat bordered>
          <q-tooltip anchor="top middle" self="bottom middle">
            Total Ingresos
          </q-tooltip>
          <q-card-section class="q-pa-none">
            <q-item>
              <q-item-section avatar>
                <q-btn icon="o_local_atm" size="22px" color="green-7" class="bg-green-2"  flat />
              </q-item-section>
              <q-item-section>
                <q-item-label class="text-subtitle2 text-grey">Ventas totales</q-item-label>
                <q-item-label v-if="isAdmin" :class="`text-bold text-h6 text-green`">{{totalIngresos}} Bs</q-item-label>
                <q-item-label v-else class="text-bold text-h6 text-grey-4"><q-icon name="lock" size="18px" class="q-mr-xs"/>Restringido</q-item-label>
              </q-item-section>
            </q-item>
          </q-card-section>
        </q-card>
      </div>
      <div class="col-12 col-md-4 q-pa-xs">
        <q-card flat bordered style="border-radius: 12px; border-left: 5px solid #4caf50">
          <q-tooltip anchor="top middle" self="bottom middle">Total Ingresos</q-tooltip>

            <q-separator class="q-my-sm" color="grey-2"/>

            <div class="row q-col-gutter-sm">
              <div class="col-6">
                <div class="bg-green-1 text-green-9 rounded-borders q-pa-xs text-center">
                  <div class="text-caption text-weight-bold">
                    <q-icon name="payments" class="q-mr-xs"/>Efectivo
                  </div>
                  <div v-if="isAdmin" class="text-subtitle2 text-weight-bold">{{totalEfectivo}}</div>
                  <div v-else class="text-subtitle2 text-weight-bold text-grey-4"><q-icon name="lock" size="14px"/></div>
                </div>
              </div>

              <div class="col-6">
                <div class="bg-blue-1 text-blue-9 rounded-borders q-pa-xs text-center">
                  <div class="text-caption text-weight-bold">
                    <q-icon name="qr_code_2" class="q-mr-xs"/>Digital
                  </div>
                  <div v-if="isAdmin" class="text-subtitle2 text-weight-bold">{{totalDigital}}</div>
                  <div v-else class="text-subtitle2 text-weight-bold text-grey-4"><q-icon name="lock" size="14px"/></div>
                </div>
              </div>
            </div>

        </q-card>
      </div>
      <div class="col-12">
        <q-table :columns="columns" :rows="sales" dense :rows-per-page-options="[0]" :filter="filter" :loading="loading" wrap-cells
                 no-data-label="No hay ventas" no-results-label="No hay ventas"
        >
          <template v-slot:top-right>
            <q-input outlined v-model="filter" debounce="300" placeholder="Buscar" dense>
              <template v-slot:append>
                <q-btn flat round dense icon="search" />
              </template>
            </q-input>
          </template>
          <template v-slot:body="props">
            <q-tr :props="props">
              <q-td key="opcion" :props="props" auto-width >
<!--                <pre>{{props.row.modificado}}</pre>-->
                <q-chip v-if="props.row.modificado=='SI'" color="red" size="8px" text-color="white" dense flat label="S"/>
                <q-btn-dropdown dense icon="more_vert" align="right" label="Opciones" no-caps color="pink-9" size="10px" v-if="props.row.estado=='ACTIVO'">
                  <q-item clickable v-close-popup class="text-center">
                    <q-btn dense label="Anular" color="red-4" size="10px" class="full-width"
                           no-caps no-wrap icon="o_highlight_off" @click="saleDelete(props.row.id)">
                      <q-tooltip>Anular venta</q-tooltip>
                    </q-btn>
                  </q-item>
                  <q-item clickable v-close-popup class="text-center">
                    <q-btn dense label="Reimprimir" color="green-4" size="10px" class="full-width"
                           no-caps no-wrap icon="print" @click="reimprimirDocumento(props.row)">
                      <q-tooltip>Reimprimir documento</q-tooltip>
                    </q-btn>
                  </q-item>
                  <q-item clickable v-close-popup class="text-center" v-if="props.row.venta === 'F' && props.row.cuf">
                    <q-btn dense label="Imprimir pequeño" color="teal-6" size="10px" class="full-width"
                           no-caps no-wrap icon="receipt" @click="imprimirFacturaPequena(props.row)">
                      <q-tooltip>Imprimir factura en formato reducido</q-tooltip>
                    </q-btn>
                  </q-item>
                  <q-item clickable v-close-popup class="text-center" v-if="props.row.venta === 'F' && props.row.cuf">
                    <q-btn dense label="Imprimir impuestos" color="blue-6" size="10px" class="full-width"
                           no-caps no-wrap icon="qr_code_2" @click="imprimirImpuestos(props.row)">
                      <q-tooltip>Abrir consulta QR de impuestos</q-tooltip>
                    </q-btn>
                  </q-item>
                  <q-item clickable v-close-popup class="text-center">
                    <q-btn dense label="Modificar" color="orange-4" size="10px" class="full-width"
                           no-caps no-wrap icon="o_edit" @click="modificarNota(props.row)">
                      <q-tooltip>Modificar nota</q-tooltip>
                    </q-btn>
                  </q-item>
                </q-btn-dropdown>

                <div v-else class="row q-gutter-xs items-center">
                  <q-btn dense label="Anulado" color="grey-4" size="10px" no-caps no-wrap icon="o_highlight_off" />
                  <q-btn
                    v-if="props.row.venta === 'F' && props.row.cuf"
                    dense
                    label="Impuestos"
                    color="blue-6"
                    size="10px"
                    no-caps
                    no-wrap
                    icon="qr_code_2"
                    @click="imprimirImpuestos(props.row)"
                  />
                  <q-btn
                    v-if="props.row.venta === 'F' && props.row.cuf"
                    dense
                    label="Revertir"
                    color="orange-7"
                    size="10px"
                    no-caps
                    no-wrap
                    icon="o_undo"
                    @click="saleRevertir(props.row.id)"
                  >
                    <q-tooltip>Revertir anulación en SIAT</q-tooltip>
                  </q-btn>
                </div>
              </q-td>
              <q-td key="concepto" :props="props" class="">
                <div>
                  <q-btn icon="o_local_atm" size="15px" :color="`${props.row.tipoVenta=='Ingreso'?'green':'red'}-7`"
                         :class="`bg-${props.row.tipoVenta=='Ingreso'?'green':'red'}-2`" dense flat
                         style="padding: 0px; margin: 0px; border-radius: 0px;position: absolute;top: 5px;left: 0px;"/>
                  <div style="padding-left: 15px">
                    <div v-if="props.row.online_orders?.length" class="q-mb-xs">
                      <q-badge v-for="order in props.row.online_orders" :key="order.id" style="background:#edf7fa;color:#17647b;border:1px solid #c5e5ee;border-radius:7px;padding:3px 6px;font-size:10px;margin-right:4px">
                        <q-icon :name="order.source === 'app' ? 'smartphone' : 'language'" size="12px" class="q-mr-xs" />
                        {{ order.source === 'app' ? 'App móvil' : 'Página web' }} · {{ order.number }}
                      </q-badge>
                    </div>
                    <div class="text-grey q-ml-xs" style="width: 400px; line-height: 0.9;">
                      <span v-for="(item, i) in props.row.concepto.split(',')" :key="i">
                        <span class="text-weight-bold text-primary" style="font-size: 11px;">
                          {{ item.trim().match(/^\d+/)?.[0] }}x
                        </span>
                        <span style="font-size: 12px;" class="text-grey-8">{{ item.trim().replace(/^\d+/, '') }}</span>
                        <span v-if="i < props.row.concepto.split(',').length - 1" class="text-grey-3"> | </span>
                      </span>
                    </div>
                  </div>
                </div>
              </q-td>
              <q-td key="montoTotal" :props="props">
                <template v-if="isAdmin">
                  <span class="text-grey">{{ Number(props.row.montoTotal || 0).toFixed(2) }} Bs</span>
                  <q-badge v-if="Number(props.row.descuento) > 0" color="orange-8" text-color="white" class="q-ml-xs" style="font-size:10px;">
                    <q-icon name="sell" size="12px" class="q-mr-xs"/>Desc. {{ Number(props.row.descuento).toFixed(2) }} Bs
                  </q-badge>
                </template>
                <template v-else>
                  <span class="text-grey-4">---</span>
                  <q-badge v-if="Number(props.row.descuento) > 0" color="orange-8" text-color="white" class="q-ml-xs" style="font-size:10px;">
                    <q-icon name="sell" size="12px" class="q-mr-xs"/>Desc. {{ Number(props.row.descuento).toFixed(2) }} Bs
                  </q-badge>
                </template>
              </q-td>
              <q-td key="agencia" :props="props" class="text-grey">
                <div class="text-caption" style="width: 100px; white-space: normal; overflow-wrap: break-word;line-height: 0.9;">{{ props.row.agencia?.nombre }}</div>
              </q-td>
              <q-td key="metodoPago" :props="props">
                <q-badge :color="props.row.metodoPago === 'Efectivo' ? 'green' : (props.row.metodoPago === 'Personalizado' ? 'purple' : 'blue')" text-color="white">
                  {{ props.row.metodoPago }}
                </q-badge>
                <div v-if="props.row.metodoPago === 'Personalizado'" class="text-caption text-grey text-bold" style="font-size: 10px; margin-top: 2px;">
                  Ef: {{ parseFloat(props.row.montoEfectivo || 0).toFixed(1) }} / QR: {{ parseFloat(props.row.montoQr || 0).toFixed(1) }}
                </div>
              </q-td>
              <q-td key="proveedorcliente" :props="props">
                <div class="text-grey" v-if="props.row.client">{{ props.row.client.nombreRazonSocial }}</div>
              </q-td>
              <q-td key="fechayhora" :props="props">
                <p>{{ $filters.dateDmYHis(props.row.fechaEmision) }}</p>
              </q-td>
              <q-td key="egresoingreso" :props="props">
                <q-chip v-if="props.row.canal_venta === 'trae'" color="deep-purple" text-color="white" dense>
                  TRAE
                  <q-tooltip>Comisión {{ props.row.comision_trae_porcentaje }} %: Bs {{ Number(props.row.comision_trae_monto || 0).toFixed(2) }}</q-tooltip>
                </q-chip>
                <q-chip :color="`${props.row.tipoVenta=='Ingreso'?'green':'red'}-5`" text-color="white" dense flat :label="props.row.tipoVenta"/>
              </q-td>
              <q-td key="user" :props="props">
                <p>{{ props.row.user?.name }}</p>
              </q-td>
              <q-td key="siat" :props="props" auto-width>
                <template v-if="props.row.venta === 'F'">
                  <q-chip
                    v-if="props.row.siatEnviado"
                    dense flat
                    color="green-2"
                    text-color="green-9"
                    icon="check_circle"
                    label="Enviado"
                    size="10px"
                  />
                  <template v-else-if="props.row.estado !== 'ANULADO'">
                    <q-chip
                      dense flat
                      color="orange-2"
                      text-color="orange-9"
                      icon="cloud_off"
                      label="Pendiente"
                      size="10px"
                    />
                    <q-btn
                      dense flat
                      icon="cloud_upload"
                      color="orange-8"
                      size="10px"
                      no-caps
                      :loading="loadingPaquete[props.row.id]"
                      @click="enviarPaquete(props.row)"
                    >
                      <q-tooltip>Enviar a SIAT por paquete</q-tooltip>
                    </q-btn>
                  </template>
                </template>
              </q-td>
            </q-tr>
          </template>
        </q-table>
      </div>
    </div>
    <q-dialog v-model="dialogSale" position="right" maximized>
      <q-card style="width: 500px; max-width: 80vw;">
        <q-card-section class="row items-center q-pb-none">
          <div class="text-subtitle2 text-bold text-grey">
            Nuevo gasto
          </div>
          <q-space/>
          <q-btn icon="o_highlight_off" flat round dense v-close-popup />
        </q-card-section>
        <q-card-section>
          <q-form @submit="addSale">
            <div class="text-grey">Los campos marcados con asterisco (<span class="text-red">*</span>) son obligatorios</div>
            <q-input dense outlined v-model="sale.montoTotal" label="Monto total*" type="number" step="0.01"
                     :rules="[val => !!val || 'El monto total es requerido']" required hint="Monto total del gasto" />
            <q-input dense outlined v-model="sale.concepto" label="Concepto" hint="Concepto del gasto" />
            <q-select dense outlined v-model="sale.metodoPago" label="Metodo de pago"
                      :options="$metodoPago" hint="Metodo de pago del gasto" />
            <q-select proveedor dense outlined v-model="sale.client_id" label="Proveedor"
                      map-options emit-value option-value="id" option-label="nombreRazonSocial"
                      :options="proveedores" hint="Proveedor del gasto" >
              <template v-slot:after>
                <q-btn flat round dense icon="add_circle_outline" @click="proveedorAdd">
                  <q-tooltip>
                    Crear nuevo proveedor
                  </q-tooltip>
                </q-btn>
              </template>
            </q-select>
            <q-btn :loading="loading" color="green-4" class="full-width" no-caps icon="add_circle_outline" label="Guardar" type="submit" />
          </q-form>
        </q-card-section>
      </q-card>
    </q-dialog>
    <q-dialog v-model="dialogProveedor">
      <q-card>
        <q-card-section class="row items-center q-pb-none">
          <div class="text-subtitle2 text-bold text-grey">
            Nuevo proveedor
          </div>
          <q-space/>
          <q-btn icon="o_highlight_off" flat round dense v-close-popup />
        </q-card-section>
        <q-card-section class="q-mt-none">
          <q-form @submit="addProveedor">
            <div class="text-grey">Los campos marcados con asterisco (<span class="text-red">*</span>) son obligatorios</div>
            <q-input dense outlined v-model="proveedor.nombreRazonSocial" label="Nombre o razon social*" type="text"
                     :rules="[val => !!val || 'El nombre o razon social es requerido']" required hint="Nombre o razon social del proveedor" />
            <q-input dense outlined v-model="proveedor.numeroDocumento" label="Numero de documento*" type="text"
                     :rules="[val => !!val || 'El numero de documento es requerido']" required hint="Numero de documento del proveedor" />
            <q-input dense outlined v-model="proveedor.telefono" label="Telefono" type="text" hint="Telefono del proveedor" />
            <q-btn :loading="loading" color="green-4" class="full-width" no-caps icon="add_circle_outline" label="Guardar" type="submit" />
          </q-form>
        </q-card-section>
      </q-card>
    </q-dialog>
    <q-dialog v-model="saleDialogUpdate">
      <q-card>
        <q-card-section class="row items-center q-pb-none">
          <div class="text-subtitle2 text-bold text-grey">
            Modificar venta
          </div>
          <q-space/>
          <q-btn icon="o_highlight_off" flat round dense v-close-popup />
        </q-card-section>
        <q-card-section>
          <q-form @submit="saleModificar">
            <q-markup-table>
              <thead>
                <tr>
                  <th>Producto</th>
                  <th>Cantidad</th>
                  <th v-if="isAdmin">Precio unitario</th>
                  <th v-if="isAdmin">Subtotal</th>
                </tr>
              </thead>
              <tbody>
<!--              <pre>{{saleUpate.details}}</pre>-->
                <tr v-for="detail in saleUpate.details" :key="detail.id">
                  <td>
                    <div style="width: 200px; white-space: normal; overflow-wrap: break-word;line-height: 0.9;">
                      {{detail.descripcion}}
                    </div>
                  </td>
                  <td>
                    <q-input v-model="detail.cantidad" dense outlined type="number" style="width: 70px;"/>
                  </td>
                  <td v-if="isAdmin">{{detail.precioUnitario}}</td>
                  <td v-if="isAdmin">
                    {{detail.cantidad*detail.precioUnitario}}
                  </td>
                </tr>
              <tr v-if="isAdmin">
                <td colspan="3" class="text-right">Total</td>
                <td>{{montoTotalUpdate}}</td>
              </tr>
              <tr v-else-if="saleUpate.descuento > 0">
                <td colspan="2" class="text-right">
                  <q-badge color="orange-8" text-color="white" style="font-size: 12px; padding: 4px 10px;">
                    <q-icon name="sell" size="14px" class="q-mr-xs"/>Descuento: {{ saleUpate.descuento.toFixed(2) }} Bs
                  </q-badge>
                </td>
              </tr>
              </tbody>
            </q-markup-table>
            <div class="row">
              <div class="col-12">
                <q-btn color="green-4" class="full-width" no-caps icon="add_circle_outline" label="Guardar" type="submit" dense :loading="loading" />
              </div>
            </div>
          </q-form>
        </q-card-section>
      </q-card>
    </q-dialog>
    <div id="myElement" class="hidden"></div>
  </q-page>
</template>

<script>
// import { date } from 'quasar'
import moment from 'moment'
import { Imprimir } from 'src/addons/Imprimir'
import { useCounterStore } from 'stores/example-store'

export default {
  data () {
    return {
      filter: '',
      saleDialogUpdate: false,
      saleUpate: {},
      dateIni: moment().startOf('day').format('YYYY-MM-DDTHH:mm'),
      // Hasta el final del día: si se dejaba la hora actual, las ventas hechas
      // después de abrir la página no aparecían al pulsar "Actualizar".
      dateFin: moment().endOf('day').format('YYYY-MM-DDTHH:mm'),
      loading: false,
      loadingPaquete: {},
      loadingPendientes: false,
      progresoPendientes: { actual: 0, total: 0 },
      dialogSale: false,
      sale: {},
      sales: [],
      dialogProveedor: false,
      columns: [
        { name: 'opcion', label: 'Opcion', align: 'left', field: 'opcion' },
        { name: 'concepto', label: 'Concepto', align: 'left', field: 'concepto', sortable: true },
        { name: 'montoTotal', label: 'Monto total', align: 'left', field: (row) => Number(row.montoTotal || 0).toFixed(2), sortable: true },
        { name: 'agencia', label: 'Agencia', align: 'left', field: 'agencia', sortable: true },
        { name: 'metodoPago', label: 'Metodo de pago', align: 'left', field: 'metodoPago', sortable: true },
        { name: 'proveedorcliente', label: 'Proveedor / cliente', align: 'left', field: 'proveedor / cliente', sortable: true },
        { name: 'fechayhora', label: 'Fecha y hora', align: 'left', field: 'fechayhora', sortable: true },
        { name: 'egresoingreso', label: 'Egreso / ingreso', align: 'left', field: 'egreso / ingreso', sortable: true },
        { name: 'user', label: 'Usuario', align: 'left', field: (row) => row.user.name, sortable: true },
        { name: 'siat', label: 'SIAT', align: 'center', field: 'siatEnviado' }
      ],
      proveedores: [],
      proveedor: { nombreRazonSocial: '', numeroDocumento: '', telefono: '', clienteProveedor: 'Proveedor' },
      agencias: [],
      users: [],
      agencia: '',
      user: ''
    }
  },
  watch: {
    agencia () {
      if (this.user !== '' && !this.usersPorAgencia.some(user => String(user.id) === String(this.user))) {
        this.user = ''
      }
    }
  },
  created () {
    this.proveedores = [{ id: 0, nombreRazonSocial: 'Busca o selecciona un proveedor' }]
    const agencia = localStorage.getItem('agencia_id')
    this.agencia = parseInt(agencia)
    this.salesGet()
    this.catalogosGet()
  },
  methods: {
    saleModificar () {
      this.loading = true
      this.$axios.put('sales/' + this.saleUpate.id, this.saleUpate).then(res => {
        this.loading = false
        this.saleDialogUpdate = false
        this.salesGet()
        this.$alert.success('Venta modificada correctamente')
      }).catch(err => {
        this.loading = false
        this.$alert.error(err.response.data.message)
      })
    },
    // Proveedores, agencias y usuarios en una sola petición, cacheada en el
    // store: al volver a esta página ya no se pide nada.
    async catalogosGet () {
      await this.$store.fetchCatalogos(this.$axios, ['providers', 'agencias', 'users'])

      this.proveedores = [
        { id: 0, nombreRazonSocial: 'Busca o selecciona un proveedor' },
        ...this.$store.providers
      ]
      this.agencias = [{ id: '', nombre: 'TODO' }, ...this.$store.agencias]
      this.users = this.$store.users
    },
    reportTotal (title) {
      this.loading = true
      this.$axios.get(`reportTotal${title}/${this.dateIni}/${this.dateFin}`).then(res => {
        this.loading = false
        this.$alert.success('Reporte descargado correctamente')
        this.$imprimir.reportTotal(res.data, title)
      }).catch(err => {
        this.loading = false
        this.$alert.error(err.response.data.message)
      })
    },
    reimprimirDocumento (sale) {
      const printAction = sale.venta === 'F' ? Imprimir.factura(sale) : Imprimir.nota(sale)
      printAction.then(r => {
        // console.log(r)
      })
    },
    imprimirFacturaPequena (sale) {
      Imprimir.facturaPequena(sale).catch(() => {
        this.$alert.error('No se pudo imprimir la factura')
      })
    },
    imprimirImpuestos (sale) {
      const env = useCounterStore().env || {}
      const baseUrl = (env.url2 || '').replace(/\/$/, '')
      const nit = env.nit

      if (!baseUrl || !nit || !sale.cuf || !sale.numeroFactura) {
        this.$alert.error('Faltan datos para abrir la impresión de impuestos')
        return
      }

      const url = `${baseUrl}/consulta/QR?nit=${nit}&cuf=${sale.cuf}&numero=${sale.numeroFactura}&t=2`
      window.open(url, '_blank')
    },
    modificarNota (sale) {
      this.saleDialogUpdate = true
      this.saleUpate = sale
    },
    saleDelete (id) {
      this.$q.dialog({
        title: 'Anular venta',
        message: '¿Estas seguro de anular esta venta?',
        cancel: true,
        persistent: true
      }).onOk(() => {
        this.loading = true
        this.$axios.get(`salesAnular/${id}`).then(res => {
          this.loading = false
          this.salesGet()
          this.$alert.success('Venta anulada correctamente')
        }).catch(err => {
          this.loading = false
          this.$alert.error(err.response.data.message)
        })
      }).onCancel(() => {
      }).onDismiss(() => {
      })
    },
    enviarPaquete (sale) {
      this.$q.dialog({
        title: 'Enviar a SIAT por paquete',
        message: `¿Enviar la factura N° ${sale.numeroFactura} a SIAT?`,
        cancel: true,
        persistent: true
      }).onOk(() => {
        this.$set ? this.$set(this.loadingPaquete, sale.id, true) : (this.loadingPaquete[sale.id] = true)
        this.$axios.post(`salesEnviarPaquete/${sale.id}`).then(() => {
          this.loadingPaquete[sale.id] = false
          this.salesGet()
          this.$alert.success('Factura enviada y validada en SIAT correctamente')
        }).catch(err => {
          this.loadingPaquete[sale.id] = false
          this.$alert.error(err.response?.data?.message || 'Error al enviar paquete')
        })
      })
    },
    enviarPendientes () {
      const pendientes = this.salesPendientes

      if (!pendientes.length) {
        this.$alert.error('No hay facturas pendientes para enviar')
        return
      }

      this.$q.dialog({
        title: 'Enviar pendientes a SIAT',
        message: `¿Enviar ${pendientes.length} factura(s) pendiente(s) a SIAT? Puede tardar varios segundos por factura.`,
        cancel: true,
        persistent: true
      }).onOk(async () => {
        this.loadingPendientes = true
        this.progresoPendientes = { actual: 0, total: pendientes.length }

        let enviadas = 0
        const errores = []

        // Secuencial: cada envío registra un evento y hace polling en SIAT,
        // enviarlas en paralelo provoca rechazos por CUFD/evento.
        for (const sale of pendientes) {
          this.loadingPaquete[sale.id] = true
          try {
            await this.$axios.post(`salesEnviarPaquete/${sale.id}`)
            enviadas++
          } catch (err) {
            errores.push(`N° ${sale.numeroFactura}: ${err.response?.data?.message || 'Error al enviar paquete'}`)
          }
          this.loadingPaquete[sale.id] = false
          this.progresoPendientes.actual++
        }

        this.loadingPendientes = false
        this.salesGet()

        if (errores.length) {
          this.$q.dialog({
            title: `Enviadas ${enviadas} de ${pendientes.length}`,
            message: `No se pudieron enviar ${errores.length}:<br>${errores.join('<br>')}`,
            html: true
          })
        } else {
          this.$alert.success(`${enviadas} factura(s) enviada(s) y validada(s) en SIAT correctamente`)
        }
      })
    },
    saleRevertir (id) {
      this.$q.dialog({
        title: 'Revertir anulación',
        message: '¿Estás seguro de revertir la anulación de esta venta en SIAT?',
        cancel: true,
        persistent: true
      }).onOk(() => {
        this.loading = true
        this.$axios.get(`salesRevertir/${id}`).then(res => {
          this.loading = false
          this.salesGet()
          this.$alert.success('Anulación revertida correctamente')
        }).catch(err => {
          this.loading = false
          this.$alert.error(err.response.data.message)
        })
      })
    },
    // Recarga la lista de proveedores tras crear uno nuevo.
    async proveedorGet () {
      this.$store.invalidarCatalogos('providers')
      await this.$store.fetchCatalogos(this.$axios, ['providers'])
      this.proveedores = [
        { id: 0, nombreRazonSocial: 'Busca o selecciona un proveedor' },
        ...this.$store.providers
      ]
    },
    addProveedor () {
      this.loading = true
      this.$axios.post('clients', this.proveedor).then(res => {
        this.loading = false
        this.dialogProveedor = false
        this.proveedorGet()
        this.proveedor = { nombreRazonSocial: '', numeroDocumento: '', telefono: '', clienteProveedor: 'Proveedor' }
        this.$alert.success('Proveedor agregado correctamente')
      }).catch(err => {
        this.loading = false
        this.$alert.error(err.response.data.message)
      })
    },
    proveedorAdd () {
      this.dialogProveedor = true
      this.proveedor = { nombreRazonSocial: '', numeroDocumento: '', telefono: '', clienteProveedor: 'Proveedor' }
    },
    salesGet () {
      this.loading = true
      this.$axios.get(`betweenDates/${this.dateIni}/${this.dateFin}`, {
        params: {
          agencia: this.agencia,
          user: this.user
        }
      }).then(res => {
        this.loading = false
        this.sales = res.data
      })
    },
    addSale () {
      this.loading = true
      this.$axios.post('salesGasto', this.sale).then(res => {
        this.loading = false
        this.dialogSale = false
        this.salesGet()
        this.$alert.success('Gasto agregado correctamente')
        this.$imprimir.nota(res.data)
      })
      //     .catch(err => {
      //   this.loading = false
      //   this.$alert.error(err.response.data.message)
      // })
    },
    saleAddGasto () {
      this.sale = { client_id: 0, montoTotal: '', concepto: '', metodoPago: 'Efectivo' }
      this.dialogSale = true
    }
  },
  computed: {
    usersPorAgencia () {
      if (this.agencia === '' || this.agencia == null || Number.isNaN(Number(this.agencia))) return this.users
      return this.users.filter(user => String(user.agencia_id) === String(this.agencia))
    },
    // Facturas de la lista que aún no llegaron a SIAT: las mismas que muestran
    // el chip "Pendiente" en la columna SIAT.
    salesPendientes () {
      return this.sales.filter(sale => sale.venta === 'F' && !sale.siatEnviado && sale.estado !== 'ANULADO')
    },
    montoTotalUpdate () {
      let total = 0
      this.saleUpate.details.forEach(detail => {
        total += detail.cantidad * detail.precioUnitario
      })
      return total.toFixed(2)
    },
    totalIngresos () {
      const monto = this.sales
        .filter(sale => sale.tipoVenta === 'Ingreso' && sale.estado === 'ACTIVO')
        .reduce((a, b) => a + (parseFloat(b.montoTotal)), 0)
      return Math.round(monto * 100) / 100
    },
    totalEgresos () {
      const monto = this.sales.filter(sale => sale.tipoVenta === 'Egreso' && sale.estado === 'ACTIVO').reduce((a, b) => parseFloat(a) + parseFloat(b.montoTotal), 0)
      return Math.round(monto * 100) / 100
    },
    totalGanancias () {
      const monto = this.totalIngresos - this.totalEgresos
      return Math.round(monto * 100) / 100
    },
    totalEfectivo () {
      const monto = this.sales
        .filter(sale => sale.tipoVenta === 'Ingreso' && sale.estado === 'ACTIVO')
        .reduce((a, b) => {
          if (b.metodoPago === 'Efectivo') {
            return a + parseFloat(b.montoTotal || 0)
          } else if (b.metodoPago === 'Personalizado') {
            return a + parseFloat(b.montoEfectivo || 0)
          }
          return a
        }, 0)
      return Math.round(monto * 100) / 100
    },

    // 2. Suma todo lo que NO sea "Efectivo" (QR, Tarjeta, etc.)
    totalDigital () {
      const monto = this.sales
        .filter(sale => sale.tipoVenta === 'Ingreso' && sale.estado === 'ACTIVO')
        .reduce((a, b) => {
          if (b.metodoPago !== 'Efectivo' && b.metodoPago !== 'Personalizado') {
            return a + parseFloat(b.montoTotal || 0)
          } else if (b.metodoPago === 'Personalizado') {
            return a + parseFloat(b.montoQr || 0)
          }
          return a
        }, 0)
      return Math.round(monto * 100) / 100
    },
    isAdmin () {
      return String(this.$store.user?.id) === '1'
    }
  }
}
</script>
<style lang="scss">
.super-small.q-field--dense {
  .q-field__control-container,
  .q-field__native {
    padding-top: 10px !important;
  }

  .q-field__control {
    height: 32px !important;
    min-height: 32px !important;
  }

  .q-field__marginal {
    height: 32px !important;
  }

  .q-field__label {
    top: 6px !important;
  }
}
</style>
