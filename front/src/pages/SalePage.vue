<template>
  <q-page class="bg-grey-2 q-pa-xs">
    <q-banner v-if="pendingSale && !saleDialog" rounded class="bg-amber-1 text-brown-9 q-mb-sm">
      {{ saleSubmissionMessage || 'Hay una venta pendiente de confirmación.' }}
      <template #action><q-btn flat no-caps label="Comprobar venta" :loading="ventaEnviando" @click="checkPendingSale" /><q-btn outline no-caps label="Reintentar misma venta" :disable="ventaEnviando" @click="saleInsert" /></template>
    </q-banner>
    <div class="row">
      <div class="col-12 col-md-8">
        <div class="row">
          <div class="col-12 col-md-5 bg-white">
            <q-input outlined v-model="search" label="Buscar producto" dense clearable @update:model-value="buscarProductos" debounce="500"
                     :hint="buscarMuyCorto ? `Escribe al menos ${MIN_CARACTERES_BUSQUEDA} letras` : undefined">
              <template v-slot:prepend>
                <q-icon name="search" class="cursor-pointer" />
              </template>
            </q-input>
          </div>
          <div class="col-12 col-md-7 sale-toolbar-column">
            <div class="sale-toolbar" role="group" aria-label="Acciones de venta">
              <q-btn flat round icon="refresh" class="sale-refresh" aria-label="Actualizar" :loading="loading" @click="actualizarProductos"><q-tooltip>Actualizar productos</q-tooltip></q-btn>
              <q-btn flat no-caps icon="cloud_download" label="Pedido Online" class="sale-online" :disable="canalVenta === 'trae' || cambiandoCanal" :loading="loadingPedidoOnline" @click="cargarPedidoOnline"><q-tooltip>Cargar un pedido por su número</q-tooltip></q-btn>
              <span class="sale-action-divider" aria-hidden="true" />
              <div class="trae-actions" role="group" aria-label="Canal TRAE">
                <q-btn flat no-caps icon="delivery_dining" label="Venta TRAE" :aria-label="canalVenta === 'trae' ? 'Venta TRAE activa' : 'Venta TRAE'" class="sale-trae-toggle" :class="{ 'is-active': canalVenta === 'trae' }" :aria-pressed="canalVenta === 'trae'"
                       :loading="cambiandoCanal" :disable="loading || saleDialog || loadingPedidoOnline" @click="cambiarCanalVenta" />
                <SaleComboPicker ref="comboPicker" :agencia-id="agencia_id" :disabled="loading || cambiandoCanal || saleDialog || loadingPedidoOnline" @select="handleComboSelection" />
              </div>
            </div>
          </div>
          <div class="col-12 col-md-3 q-pa-xs">
            <q-select class="bg-white" emit-value map-options dense outlined
                      v-model="category" option-value="id" option-label="name" :options="categories"
                      @update:model-value="buscarProductos"
            >
            </q-select>
          </div>
          <div class="col-12 col-md-3 q-pa-xs">
            <q-select class="bg-white" emit-value map-options dense outlined
                      v-model="subcategoria" option-value="id" option-label="name" :options="subcategories"
                      @update:model-value="buscarProductos"
                      label="Subcategoria"
            >
            </q-select>
          </div>
          <div class="col-12 col-md-3 q-pa-xs">
            <q-select class="bg-white" label="Ordenar" dense outlined v-model="order"
                      :options="orders" map-options emit-value
                      option-value="value" option-label="label"
                      @update:model-value="buscarProductos"
            />
          </div>
          <div class="col-12 col-md-3 q-pa-xs">
            <q-select class="bg-white" label="Agencia" dense outlined v-model="agencia_id"
                      :options="agencias" map-options emit-value
                      option-value="id" option-label="nombre"
                      @update:model-value="agenciaSeleccionada"
                      :disable="!($store.user.id=='1')"
            />
          </div>
          <div class="col-12 flex flex-center items-center q-gutter-sm">
            <q-pagination
              v-model="current_page"
              :max="last_page"
              :max-pages="6"
              boundary-numbers
              @update:model-value="productsGet()"
            />
            <q-select class="bg-white" style="min-width: 110px" label="Por página" dense outlined
                      v-model="per_page" :options="perPageOptions"
                      @update:model-value="cambiarPorPagina"
            />
          </div>
          <div class="col-12">
            <q-card>
              <q-card-section class="q-pa-none">
                <div class="row cursor-pointer" v-if="products.length>0">
                  <div class="col-4 col-md-2" v-for="p in products" :key="p.id">
                  <q-card @click="clickAddSale(p)" class="q-pa-xs" flat bordered
                          :class="getProductCardClass(p)">
                    <q-img
                        :src="p.imagen.includes('http') ? p.imagen : `${$url}../images/${p.imagen}`"
                        width="100%"
                        height="160px"
                        fit="contain"
                        class="bg-white q-pa-sm"
                        style="transition: all 0.2s ease;"
                        :style="$store.productosVenta.find(item => item.id === p.id) ? 'border: 3px solid #21ba45;' : ''"
                      >
                        <q-badge color="red" floating style="padding: 5px 8px; margin: 0px; z-index: 15;" v-if="hasProductSavings(p)">
                          {{p.porcentaje}}%
                        </q-badge>

                        <q-badge
                          color="positive"
                          text-color="white"
                          v-if="$store.productosVenta.find(item => item.id === p.id)"
                          style="position: absolute; top: 24px; right: -4px; padding: 5px 8px; margin: 0px; font-weight: bold; font-size: 12px; z-index: 15;"
                          class="shadow-2"
                        >
                          {{ basketQuantity(p.id) }}
                        </q-badge>

                        <q-badge
                          color="black"
                          text-color="white"
                          v-if="p.cantidadReal <= 0"
                          style="position: absolute; top: -4px; left: -4px; padding: 5px 8px; margin: 0px; font-weight: bold; font-size: 11px; z-index: 15;"
                        >
                          SIN STOCK
                        </q-badge>

                        <div
                          v-if="$store.productosVenta.find(item => item.id === p.id)"
                          class="absolute-full"
                          style="background: rgba(33, 186, 69, 0.10); z-index: 5;"
                        ></div>

                        <div class="absolute-bottom text-center text-subtitle2"
                            style="padding: 4px 0px; line-height: 1.1; background: rgba(0,0,0,0.6); z-index: 10;">
                          {{p.nombre}}
                        </div>
                      </q-img>
                      <q-card-section class="q-pa-none q-ma-none">
                        <div
                          class="product-sale-price-card"
                          :class="{ 'product-sale-price-card--offer': hasProductSavings(p) }"
                        >
                          <div class="product-sale-price-card__heading">
                            <q-icon name="point_of_sale" />
                            <span>Precio de venta</span>
                          </div>
                          <div class="product-sale-price-card__amount">
                            <small>Bs</small>
                            <strong>{{ formatCurrency(p.precioVenta ?? p.precio) }}</strong>
                          </div>
                          <div v-if="hasProductSavings(p)" class="product-sale-price-card__comparison">
                            <span class="product-sale-price-card__metric">
                              <small>Antes</small>
                              <s>Bs {{ formatCurrency(p.precio) }}</s>
                            </span>
                            <span class="product-sale-price-card__metric product-sale-price-card__metric--saving">
                              <small><q-icon name="savings" /> Ahorro</small>
                              <strong>Bs {{ ahorroProducto(p) }}</strong>
                            </span>
                          </div>
                        </div>
                        <div :class="getStockTextClass(p)" class="flex items-center justify-center">
                          <span>{{ p.cantidadReal }} {{ $q.screen.lt.md?'Dis':'Disponible' }}</span>
                          <q-btn
                            flat
                            round
                            dense
                            size="xs"
                            color="primary"
                            icon="zoom_in"
                            class="q-ml-xs"
                            @click.stop.prevent="verImagenCompleta($event, p)"
                          >
                            <q-tooltip>Ver foto / Zoom</q-tooltip>
                          </q-btn>
                        </div>
                        <div v-if="$store.user?.agencia_id == 1 && p.cantidadAlmacen !== undefined"
                          class="text-center text-caption text-lead">
                        Stock Almacén: {{ p.cantidadAlmacen }}
                      </div>
                      </q-card-section>
                    </q-card>
                  </div>
                </div>
                <q-card v-else>
                  <q-card-section>
                    <div class="row">
                      <div class="col-12 flex flex-center">
                        <q-avatar size="150px" font-size="150px" color="white" text-color="grey" icon="view_in_ar" />
                      </div>
                      <div class="col-12">
                        <div class="text-bold text-grey text-center">No encontramos productos para tu búsqueda.</div>
                        <div class="text-bold text-grey text-center">Intenta con otra palabra o agrega productos a tu Inventario.</div>
                      </div>
                    </div>
                  </q-card-section>
                </q-card>
              </q-card-section>
            </q-card>
          </div>
        </div>
      </div>
      <div class="col-12 col-md-4">
        <q-card>
          <q-card-section class="q-pa-none q-ma-none ">
            <q-banner v-if="canalVenta === 'trae'" dense class="bg-deep-purple-1 text-deep-purple-9">
              <template v-slot:avatar><q-icon name="delivery_dining" /></template>
              Venta TRAE · precios vigentes del delivery, sin descuento adicional.
            </q-banner>
            <div v-for="group in comboGroups" :key="group.grupo" class="q-pa-sm bg-purple-1"><div class="row items-center no-wrap"><q-icon name="inventory" color="deep-purple" class="q-mr-sm" /><div class="col"><strong>{{ group.nombre }}</strong><div class="text-caption">Combo interno TRAE · {{ group.cantidad }} unidad(es)</div></div><q-btn flat dense round icon="remove" :disable="cambiandoCanal || saleDialog" @click="ajustarCombo(group, -1)" /><q-btn flat dense round icon="add" :disable="cambiandoCanal || saleDialog" @click="ajustarCombo(group, 1)" /><q-btn flat dense round icon="delete_outline" :disable="cambiandoCanal || saleDialog" @click="quitarCombo(group.grupo)" /></div></div><div v-if="onlineTickets.length" class="online-ticket-list">
              <div v-for="ticket in onlineTickets" :key="ticket.number" class="online-ticket">
                <q-icon :name="ticket.source === 'app' ? 'smartphone' : 'language'" size="22px" />
                <div><strong>{{ ticket.source === 'app' ? 'PEDIDO · APLICACIÓN MÓVIL' : 'PEDIDO · PÁGINA WEB' }}</strong><span>{{ ticket.number }}</span></div>
              </div>
            </div>
            <div class="row">
              <div class="col-6 text-h6 q-pt-xs q-pl-lg">
                Canasta
                ({{ $store.productosVenta.length }})
              </div>
              <div class="col-6 text-right"><q-btn class="text-subtitle1 text-blue-10 text-bold" style="text-decoration: underline;" label="Vaciar canasta" @click="vaciarCanasta" no-caps flat outline/></div>
            </div>
          </q-card-section>
          <q-separator></q-separator>
          <q-card-section class="q-pa-none q-ma-none" >
            <div v-if="$store.productosVenta.length==0" class="flex flex-center q-pa-lg">
              <q-icon name="o_shopping_basket" color="grey" size="100px"/>
              <div class="q-pa-lg text-grey text-center noSelect">
                Aún no tienes productos en tu canasta. Haz clic sobre un producto para agregarlo.
              </div>
            </div>
            <q-scroll-area v-else style="height: 400px;">
              <q-table dense flat bordered hide-bottom hide-header :rows="$store.productosVenta" :row-key="comboLineKey" :columns="columnsProductosVenta" :rows-per-page-options="[0]">
                <template v-slot:body="props">
                  <q-tr :props="props">
                    <q-td key="borrar" :props="props" style="padding: 0px;margin: 0px" auto-width>
                      <q-btn flat dense @click="deleteProductosVenta(props.row,props.pageIndex)" icon="delete" color="red" size="10px" class="q-pa-none q-ma-none" />
                    </q-td>
                    <q-td key="nombre" :props="props">
                      <div>
                        <q-img :src="props.row.imagen.includes('http')?props.row.imagen:`${$url}../images/${props.row.imagen}`"
                               width="40px" height="40px"
                               style="padding: 0px; margin: 0px; border-radius: 0px;position: absolute;crop: auto;object-fit: cover;"
                        />
                        <div style="padding-left: 42px">
                          <div class="text-caption" style="max-width: 120px; white-space: normal; overflow-wrap: break-word;line-height: 0.9;">
                            {{props.row.nombre}}
                          </div>
                          <div v-if="props.row.combo_grupo" class="text-caption text-deep-purple">{{ props.row.combo_nombre }}</div><div class="text-grey">Stock Real: {{props.row.cantidadReal}}
                            (
                            <span style="font-size: 10px">{{props.row.precio ? formatCurrency(props.row.precio) : props.row.precio}} Bs </span>
                            <span style="font-size: 10px" class="text-red text-bold" v-if="hasProductSavings(props.row)">{{formatCurrency(props.row.precioVenta)}} Bs</span>
                            )
                          </div>
                          <div v-if="props.row.combo_grupo && props.row.sustitucion_pendiente" class="text-negative text-caption text-weight-bold q-mt-xs"><q-icon name="error_outline" /> Sin stock suficiente · Sustituir</div>
                          <q-btn v-if="props.row.combo_reemplazable" flat dense no-caps color="negative" icon="swap_horiz" label="Sustituir" :disable="cambiandoCanal || saleDialog || !!pendingSale" @click="replaceCartCombo(props.row)" />
                          <div class="cart-sale-price-label">
                            <q-icon name="sell" />
                            Precio de venta
                          </div>
                          <q-badge v-if="(props.row.promocion_id || canalVenta === 'trae') && Number(props.row.porcentajeEfectivo) > 0" class="cart-discount-badge">
                            <q-icon name="local_offer" size="12px" class="q-mr-xs" />
                            {{ props.row.promocion }} · {{ Number(props.row.porcentajeEfectivo) }}% de descuento
                          </q-badge>
                          <q-input
                            v-model="props.row.precioVenta"
                            class="cart-sale-price-input"
                            step="0.1"
                            type="number"
                            dense
                            outlined
                            readonly
                          >
                            <template v-slot:prepend>
                              <div style="font-size: 10px">Bs.</div>
                            </template>
                          </q-input>
                        </div>
                      </div>
                    </q-td>
                    <q-td key="cantidadVenta" :props="props">
                      <q-input dense outlined bottom-slots min="1"
                               v-model="props.row.cantidadVenta" :readonly="!!props.row.combo_grupo" :disable="cambiandoCanal || saleDialog"
                               @update:model-value="cambioNumero(props.row,props.pageIndex)"
                               :rules="ruleNumber"
                               type="number"
                               input-class="text-center"
                               required>
                        <template v-slot:prepend>
                          <q-btn style="cursor: pointer" dense flat icon="remove_circle_outline" @click="removeCantidad(props.row,props.pageIndex)" :disable="!!props.row.combo_grupo"/>
                        </template>
                        <template v-slot:append>
                          <q-btn style="cursor: pointer" dense flat icon="add_circle_outline" @click="addCantidad(props.row,props.pageIndex)" :disable="!!props.row.combo_grupo"/>
                        </template>
                      </q-input>
                      <div class="text-grey">= Bs {{redondeo(props.row.cantidadVenta*props.row.precioVenta)}}</div>
                    </q-td>
                    <q-td key="lotes" :props="props">
                      <div v-for="(lote, index) in props.row.buys" :key="index" class="q-mb-xs">
                        <q-badge color="blue-10" text-color="white" class="q-mr-xs">{{ lote.lote }}</q-badge>
                        <span class="text-grey-8" style="font-size: 12px;">
                          {{ lote.cantidadVendida }}u | {{ lote.price }} Bs <br>
                          {{ lote.dateExpiry }} <input type="number" min="1" v-model="lote.cantidadAVender" style="width: 50px; text-align: center; padding: 0px; margin: 0px; border-radius: 0px; border: 1px solid #ccc;" class="q-pa-xs" required>
                        </span>
                      </div>
                    </q-td>
                  </q-tr>
                </template>
              </q-table>
            </q-scroll-area>
          </q-card-section>
          <q-card-section>
            <div class="sale-summary-card">
              <div class="sale-summary-total">
                <div class="sale-summary-total__identity">
                  <div class="sale-summary-icon">
                    <q-icon name="payments" size="24px" />
                  </div>
                  <div>
                    <div class="sale-summary-eyebrow">RESUMEN DE VENTA</div>
                    <div class="sale-summary-title">TOTAL A COBRAR</div>
                  </div>
                </div>
                <div class="sale-summary-amount">
                  <span class="sale-summary-currency">Bs</span>
                  <span>{{totalCanasta}}</span>
                </div>
              </div>

              <div class="sale-summary-details">
                <div class="sale-summary-details__title">Detalle del cálculo</div>

                <div class="sale-summary-row">
                  <div class="sale-summary-label">
                    <q-icon name="inventory_2" />
                    <span>Referencias en canasta</span>
                  </div>
                  <div class="sale-summary-value">{{$store.productosVenta.length}}</div>
                </div>

                <div class="sale-summary-row">
                  <div class="sale-summary-label">
                    <q-icon name="sell" />
                    <span>Descuentos del sistema</span>
                    <q-icon name="info_outline" size="15px" class="sale-summary-info">
                      <q-tooltip>Descuentos automáticos aplicados a los productos</q-tooltip>
                    </q-icon>
                  </div>
                  <div class="sale-summary-value sale-summary-value--discount">− Bs {{totalDescuentoSistema}}</div>
                </div>

                <div class="sale-summary-row">
                  <div class="sale-summary-label">
                    <q-icon name="receipt_long" />
                    <span>Monto sin descuentos</span>
                  </div>
                  <div class="sale-summary-value">Bs {{totalSinDescuentos}}</div>
                </div>

              </div>
            </div>

            <q-btn @click="clickSale" class="full-width q-mt-sm sale-confirm-button" no-caps label="Confirmar venta"
                   :color="$store.productosVenta.length==0?'grey':'warning'"
                   :disable="$store.productosVenta.length==0"
                   :loading="loading"/>

            <!-- ✅ Alerta de productos que sobrepasaron stock -->
            <div v-if="productosSobrepasaronStock.length > 0" class="q-mt-sm">
              <q-banner dense class="bg-red-1 text-red-9">
                <template v-slot:avatar>
                  <q-icon name="warning" color="red" />
                </template>
                <div class="text-caption text-bold">Productos que exceden el stock disponible:</div>
                <div v-for="producto in productosSobrepasaronStock" :key="producto.nombre" class="text-caption">
                  • {{ producto.nombre }}: Solicitado {{ producto.cantidadSolicitada }}, Disponible {{ producto.stockDisponible }}
                </div>
                <div class="text-caption text-bold q-mt-xs">Por favor ajuste las cantidades antes de confirmar la venta.</div>
              </q-banner>
            </div>
          </q-card-section>
        </q-card>
      </div>
    </div>
    <q-dialog v-model="saleDialog" persistent>
      <q-card style="width: 850px; max-width: 90vw;">
        <q-card-section class="row items-center q-pb-none">
          <div class="text-h6">Realizar venta</div>
          <q-space />
          <q-btn
            :flat="!clientDisplayVisible"
            :unelevated="clientDisplayVisible"
            no-caps
            dense
            :icon="clientDisplayVisible ? 'cast_connected' : 'cast'"
            :label="$q.screen.gt.sm
              ? (clientDisplayVisible ? 'Mostrando al cliente' : 'Mostrar al cliente')
              : (clientDisplayVisible ? 'En pantalla' : '')"
            :color="clientDisplayVisible ? 'positive' : 'indigo'"
            class="q-mr-sm client-display-button"
            :class="{ 'client-display-button--active': clientDisplayVisible }"
            @click="toggleClientDisplay"
          >
            <q-badge
              v-if="clientDisplayVisible"
              rounded
              floating
              color="light-green-3"
              class="client-display-live-badge"
            />
            <q-tooltip>
              {{ clientDisplayVisible
                ? 'La información está visible para el cliente. Clic para ocultarla.'
                : 'Mostrar la información en la pantalla del cliente.' }}
            </q-tooltip>
          </q-btn>
          <q-btn flat round dense icon="close" :disable="ventaEnviando || !!pendingSale || qrGenerando || qrVerificando || qrCancelando" v-close-popup />
        </q-card-section>
        <q-form @submit.prevent="saleInsert">
          <q-banner v-if="pendingSale" class="bg-blue-1 text-indigo q-ma-md"><q-spinner v-if="ventaEnviando" class="q-mr-sm" />{{ saleSubmissionMessage }}<q-btn v-if="!ventaEnviando" flat no-caps label="Comprobar venta" @click="checkPendingSale" /></q-banner>
          <q-card-section :inert="!!pendingSale || ventaEnviando" :class="{ 'sale-fields-locked': !!pendingSale || ventaEnviando }">
            <div class="row">
              <div class="col-6 col-md-3">
                <q-input outlined dense label="NIT/CARNET" @keyup="searchClient" required v-model="client.numeroDocumento" :loading="loadingClientSearch" />
              </div>
              <div class="col-6 col-md-3">
                <q-input outlined dense label="Complemento" @keyup="searchClientComplemento" v-model="client.complemento" style="text-transform: uppercase" :loading="loadingClientSearch" />
              </div>
              <div class="col-12 col-md-6">
                <q-input outlined dense label="Nombre Razon Social" required v-model="client.nombreRazonSocial" />
              </div>
              <div class="col-12 col-md-6">
                <q-select v-model="document" outlined dense :options="documents" />
              </div>
              <div class="col-12 col-md-6">
                <q-input outlined dense label="Email"  v-model="client.email" type="email" />
              </div>
            </div>
          </q-card-section>
          <q-separator/>
          <q-card-section :inert="!!pendingSale || ventaEnviando" :class="{ 'sale-fields-locked': !!pendingSale || ventaEnviando }">
            <div class="row">
              <div class="col-6 col-md-2">
                <q-input outlined dense label="TOTAL A PAGAR:" readonly v-model="totalFinal" :rules="ruleNumber"/>
              </div>
              <div class="col-6 col-md-2">
                <q-input outlined dense label="EFECTIVO BS." v-model="efectivo" type="number" step="0.1" :rules="ruleNumber"
                         @update:model-value="calcularCambio"/>
              </div>
              <div class="col-6 col-md-2">
                <q-input outlined dense label="Aporte" v-model="aporte" type="number" step="0.01" :rules="ruleNumber"
                          :disable="canalVenta === 'trae' || !!qrId || qrGenerando"
                          @update:model-value="onAporteChange"/>
              </div>

              <!-- Campo de descuento manual -->
              <div class="col-6 col-md-2">
                <q-input
                  outlined
                  dense
                  label="Descuento (Bs.)"
                  v-model="descuento"
                  :disable="canalVenta === 'trae' || !!qrId || qrGenerando"
                  type="number"
                  step="0.01"
                  :rules="ruleNumber"
                  @update:model-value="actualizarDesdeMonto"
                >
                  <template v-slot:append>
                    <q-icon name="attach_money" class="cursor-pointer">
                      <q-tooltip>Descuento adicional en monto fijo</q-tooltip>
                    </q-icon>
                  </template>
                </q-input>
              </div>

              <!-- Campo de descuento porcentual -->
              <div class="col-6 col-md-2">
                <q-input
                  outlined
                  dense
                  label="Descuento (%)"
                  v-model="descuentoPorcentaje"
                  :disable="canalVenta === 'trae' || !!qrId || qrGenerando"
                  type="number"
                  step="0.01"
                  min="0"
                  max="100"
                  :rules="rulePorcentaje"
                  @update:model-value="actualizarDesdePorcentaje"
                >
                  <template v-slot:append>
                    <q-icon name="percent" class="cursor-pointer">
                      <q-tooltip>Descuento adicional en porcentaje</q-tooltip>
                    </q-icon>
                  </template>
                  <template v-slot:hint>
                    <div class="text-caption text-grey">
                      {{ calcularMontoDesdePorcentaje() }} Bs.
                    </div>
                  </template>
                </q-input>
              </div>

              <!-- CAMPO DE CAMBIO CORREGIDO -->
              <div class="col-6 col-md-2">
                <q-input outlined dense label="CAMBIO:" readonly v-model="cambioCalculado"
                         :bg-color="cambioCalculado < 0 ? 'red' : 'green'"
                         label-color="white"/>
              </div>
              <div class="col-6 col-md-2">
                <q-select dense outlined v-model="metodoPago" label="Metodo de pago" :disable="!!qrId || qrGenerando"
                          :options="$metodoPago" hint="Metodo de pago del gasto" />
              </div>
            </div>

            <!-- Campos para método de pago personalizado -->
            <div v-if="metodoPago === 'Personalizado'" class="row q-col-gutter-sm q-mt-sm q-pa-sm bg-purple-1 rounded-borders items-center">
              <div class="col-6 col-md-3">
                <q-input outlined dense label="Monto en Efectivo" v-model.number="montoEfectivoPersonalizado" type="number" step="0.1"
                         :disable="!!qrId || qrGenerando" @update:model-value="onMontoEfectivoChange">
                  <template v-slot:prepend>
                    <q-icon name="payments" color="green" />
                  </template>
                </q-input>
              </div>
              <div class="col-6 col-md-3">
                <q-input outlined dense label="Monto en QR" v-model.number="montoQrPersonalizado" type="number" step="0.1"
                         :disable="!!qrId || qrGenerando" @update:model-value="onMontoQrChange">
                  <template v-slot:prepend>
                    <q-icon name="qr_code" color="blue" />
                  </template>
                </q-input>
              </div>
              <div class="col-12 col-md-6 text-purple text-bold flex items-center">
                <q-icon name="info" class="q-mr-xs" size="20px" />
                Pago Dividido: La suma debe ser exactamente {{ totalFinal }} Bs.
              </div>
            </div>

            <!-- Pago con QR (Baneco) -->
            <div v-if="metodoPago === 'Qr' || (metodoPago === 'Personalizado' && montoQrPersonalizado > 0)"
                 class="row q-col-gutter-sm q-mt-sm q-pa-sm bg-blue-1 rounded-borders items-center">
              <div class="col-12" v-if="!qrId">
                <q-btn
                  class="full-width"
                  color="primary"
                  icon="qr_code_2"
                  no-caps
                  :label="`Generar QR por ${montoParaQr} Bs.`"
                  :loading="qrGenerando"
                  :disable="montoParaQr <= 0"
                  @click="generarQr"
                />
              </div>
              <template v-else>
                <div class="col-12 col-md-4 text-center">
                  <q-icon v-if="qrRevision" :name="qrConfirmado ? 'verified' : 'info'" :color="qrConfirmado ? 'teal-8' : 'orange-9'" size="56px" />
                  <img v-else :src="qrImage" alt="QR de pago" style="max-width: 180px; width: 100%;" />
                </div>
                <div class="col-12 col-md-8">
                  <div role="status" aria-live="polite" class="qr-status">
                    <div class="row items-center text-weight-bold" :class="qrAviso ? 'text-brown-9' : qrConfirmado ? 'text-teal-9' : 'text-blue-9'">
                      <q-icon :name="qrAviso ? 'info' : qrConfirmado ? 'check_circle' : 'schedule'" size="19px" class="q-mr-xs" />
                      {{ qrConfirmado ? 'Pago confirmado' : qrAviso ? 'Revisar pago' : 'Esperando confirmación de pago' }}
                    </div>
                    <div class="text-caption text-blue-grey-9 q-my-xs">
                      Banco Económico · <b>Bs {{ Number(qrMonto).toFixed(2) }}</b> · Ref. …{{ String(qrId).slice(-6) }}
                    </div>
                    <div class="text-caption q-mb-sm">{{ qrAviso || (qrConfirmado ? 'Registrando la venta…' : 'Si el cliente ya pagó, verifica el pago con el banco.') }}</div>
                  </div>
                  <div class="qr-actions">
                    <q-btn unelevated no-caps color="teal-8" icon="fact_check" label="Verificar pago"
                           :loading="qrVerificando" :disable="qrCancelando || ventaEnviando || !!pendingSale || !!qrVentaId"
                           @click="consultarEstadoQr(true)" />
                    <q-btn
                      v-if="qrImage && !qrConfirmado && !qrRevision"
                      :outline="!qrCopiado"
                      :unelevated="qrCopiado"
                      :color="qrCopiado ? 'positive' : 'primary'"
                      :icon="qrCopiado ? 'check_circle' : 'content_copy'"
                      no-caps
                      :label="qrCopiado ? '¡QR copiado!' : 'Copiar QR'"
                      :loading="qrCopiando"
                      :disable="qrCancelando"
                      @click="copiarQrImagen"
                    >
                      <q-tooltip>Copia la tarjeta QR con monto y referencia para pegarla con Ctrl + V en WhatsApp</q-tooltip>
                    </q-btn>
                    <q-btn
                      v-if="!qrConfirmado && !qrRevision"
                      flat color="negative" :disable="qrVerificando || ventaEnviando || qrConsultando"
                      icon="cancel"
                      no-caps
                      label="Cancelar QR"
                      :loading="qrCancelando"
                      @click="cancelarQr()"
                    />
                  </div>
                </div>
              </template>
            </div>

            <!-- Información de descuentos y total final -->
            <div class="row q-mt-sm" v-if="descuento > 0 || Number(totalDescuentoSistema) > 0">
              <div class="col-12">
                <q-banner dense class="bg-blue-1 text-blue-9">
                  <template v-slot:avatar>
                    <q-icon name="discount" color="blue" />
                  </template>
                  <div class="text-caption" v-if="Number(descuento) > 0">
                    <strong>Descuento adicional aplicado:</strong> {{ formatCurrency(descuentoEfectivo) }} Bs.
                    <span v-if="descuentoPorcentaje > 0">({{ descuentoPorcentaje }}% sobre total con descuento)</span>
                    <span v-if="formatCurrency(descuentoEfectivo) !== formatCurrency(descuento)" class="text-grey-8">
                      (ingresado: {{ formatCurrency(descuento) }} Bs., ajustado por redondeo a Bs 0,10)
                    </span>
                  </div>
                  <div class="text-caption">
                    <strong>Total sin descuentos:</strong> {{ totalSinDescuentos }} Bs.<br>
                    <strong>Descuento del sistema:</strong> {{ totalDescuentoSistema }} Bs.<br>
                    <strong>Total con descuento del sistema:</strong> {{ totalConDescuentoSistema }} Bs.<br>
                    <strong>Total a pagar:</strong> {{ totalFinal }} Bs.
                  </div>
                </q-banner>
              </div>
            </div>
          </q-card-section>
          <q-separator/>
          <q-card-section>
            <q-checkbox
              v-model="facturaPequena"
              dense
              class="q-mb-sm"
              :label="facturaPequena ? 'Imprimir factura pequeña' : 'Imprimir factura grande (normal)'"
            />
            <div class="row">
              <div class="col-6">
                <q-btn :type="pendingSale ? 'button' : 'submit'" class="full-width" icon="o_add_circle" :label="pendingSale ? 'Reintentar misma venta' : 'Realizar venta'" :loading="ventaEnviando || loading" @click="pendingSale && saleInsert()"
                       :disable="ventaEnviando || loading || qrGenerando || (!!qrId && !pendingSale)" no-caps color="green"  />
              </div>
              <div class="col-6">
                <q-btn class="full-width" icon="undo" v-close-popup label="Atras" no-caps color="red" :disable="loading || ventaEnviando || !!pendingSale || qrGenerando || qrVerificando || qrCancelando" />
              </div>
            </div>
          </q-card-section>
        </q-form>
      </q-card>
    </q-dialog>
    <div id="myElement" class="hidden"></div>
    <!-- Diálogo para ver imagen completa del producto con Zoom interactivo -->
    <q-dialog v-model="dialogImagenCompleta" @show="resetZoom">
      <q-card style="max-width: 92vw; max-height: 92vh; min-width: 320px; background: rgba(18, 18, 18, 0.95); color: white; border: 1px solid #333;" class="q-pa-sm text-center">
        <q-bar class="bg-transparent text-white q-mb-xs">
          <div class="text-subtitle1 text-bold ellipsis" style="max-width: 45vw;">{{ productoImagenSeleccionado?.nombre }}</div>
          <q-space />

          <!-- Controles de Zoom -->
          <div class="row items-center q-gutter-xs q-mr-sm">
            <q-btn dense flat round icon="zoom_out" color="white" size="sm" @click="zoomOut" :disable="zoomScale <= 0.6">
              <q-tooltip>Alejar (-)</q-tooltip>
            </q-btn>
            <span class="text-caption text-grey-4 text-bold" style="min-width: 40px;">{{ Math.round(zoomScale * 100) }}%</span>
            <q-btn dense flat round icon="zoom_in" color="white" size="sm" @click="zoomIn" :disable="zoomScale >= 4">
              <q-tooltip>Acercar (+)</q-tooltip>
            </q-btn>
            <q-btn dense flat round icon="restart_alt" color="white" size="sm" @click="resetZoom">
              <q-tooltip>Restablecer tamaño original</q-tooltip>
            </q-btn>
          </div>

          <q-btn dense flat icon="close" v-close-popup color="white" round>
            <q-tooltip>Cerrar</q-tooltip>
          </q-btn>
        </q-bar>

        <!-- Contenedor con soporte de Rueda del mouse (Wheel Zoom), Arrastre (Drag) y Doble Clic -->
        <div
          class="img-zoom-container flex flex-center q-pa-xs"
          @wheel.prevent="onWheelZoom"
          @mousedown="startDrag"
          @mousemove="onDrag"
          @mouseup="stopDrag"
          @mouseleave="stopDrag"
          @dblclick="toggleDblClickZoom"
          :style="{ cursor: zoomScale > 1 ? (isDragging ? 'grabbing' : 'grab') : 'zoom-in' }"
          style="overflow: hidden; max-height: 75vh; max-width: 86vw; min-height: 280px; position: relative; user-select: none;"
        >
          <img
            :src="urlImagenCompleta"
            :style="{
              transform: `translate(${panX}px, ${panY}px) scale(${zoomScale})`,
              transition: isDragging ? 'none' : 'transform 0.15s ease-out',
              maxHeight: '70vh',
              maxWidth: '80vw',
              objectFit: 'contain',
              pointerEvents: 'none'
            }"
            class="rounded-borders"
            alt="Producto"
          />
        </div>

        <div class="q-mt-xs text-caption text-grey-5 row justify-between items-center q-px-sm">
          <span>💡 <b>Rueda del mouse</b> o botones para Zoom • <b>Arrastra</b> para mover</span>
          <span class="text-white text-bold">
            Precio: {{ productoImagenSeleccionado?.precio ? formatCurrency(productoImagenSeleccionado.precio) : productoImagenSeleccionado?.precio }} Bs
            <span v-if="hasProductSavings(productoImagenSeleccionado)" class="text-red-4 q-ml-xs">
              ({{ formatCurrency(productoImagenSeleccionado.precioVenta) }} Bs)
            </span>
          </span>
        </div>
      </q-card>
    </q-dialog>

    <!-- Configuración discreta del equipo. Requiere contraseña para modificarla. -->
    <q-btn
      class="terminal-config-trigger"
      flat
      round
      dense
      size="xs"
      icon="settings"
      :aria-label="caja_numero ? `Configurar terminal Caja ${caja_numero}` : 'Configurar terminal'"
      @click="abrirConfigTerminal(false)"
    >
      <q-tooltip>
        {{ caja_numero ? `Terminal configurada: Caja ${caja_numero}` : 'Terminal sin configurar' }}
      </q-tooltip>
    </q-btn>
  </q-page>
</template>

<script>
import SaleComboPicker from 'components/SaleComboPicker.vue'
import { comboLineKey, comboMetadata, createComboGroup } from 'src/utils/internal-combos'
import { readPendingSale, savePendingSale, clearPendingSale } from 'src/utils/sale-submission'
import { Imprimir } from 'src/addons/Imprimir'
import { formatCurrency as formatMoney, formatPayable, roundCurrency, roundPayable, hasProductSavings } from 'src/utils/money'

// Caché de búsquedas de productos: las cajas repiten mucho las mismas búsquedas
// y páginas. Cada venta avisa por socket ('stock_actualizado') qué productos
// vendió y se descartan solo las búsquedas que los contienen; lo demás (compras,
// transferencias) tarda como máximo PRODUCTOS_CACHE_MS en verse. Al cobrar, el
// servidor valida el stock real (verificar-stock-venta) y "Actualizar" ignora la caché.
const PRODUCTOS_CACHE_MS = 3 * 60 * 1000
const PRODUCTOS_CACHE_MAX = 60
const MIN_CARACTERES_BUSQUEDA = 3
const productosCache = new Map()
// Identifica a esta pestaña para no aplicar dos veces el aviso de su propia venta
const ORIGEN_VENTA = `${Date.now()}-${Math.random().toString(36).slice(2)}`

function productosCacheInvalidar (ids) {
  const vendidos = new Set(ids.map(Number))
  for (const [clave, entrada] of productosCache) {
    if (entrada.data.products.data.some(p => vendidos.has(Number(p.id)))) {
      productosCache.delete(clave)
    }
  }
}

// A nivel de módulo: la caché sobrevive a salir de Venta, así que también debe
// enterarse de las ventas de otras cajas mientras esta página no está abierta
window.addEventListener('stock-actualizado', e => {
  const productos = e.detail?.productos
  if (Array.isArray(productos)) productosCacheInvalidar(productos.map(p => p.id))
})

function productosCacheGet (clave) {
  const entrada = productosCache.get(clave)
  if (!entrada) return null
  if (Date.now() - entrada.guardado > PRODUCTOS_CACHE_MS) {
    productosCache.delete(clave)
    return null
  }
  return entrada.data
}

function productosCacheSet (clave, data) {
  productosCache.delete(clave)
  productosCache.set(clave, { data, guardado: Date.now() })
  // Map conserva el orden de inserción: la primera clave es la más antigua
  if (productosCache.size > PRODUCTOS_CACHE_MAX) {
    productosCache.delete(productosCache.keys().next().value)
  }
}

const TERMINAL_CONFIG_PASSWORD = '2202'
const CAJA_STORAGE_KEY = 'caja_numero'
const CAJAS_VALIDAS = [1, 2, 3, 4]
const EVENTOS_PANTALLA_CLIENTE = new Set([
  'clienteDisplayData',
  'clienteQrData',
  'clienteSaleComplete',
  'clienteDisplayClose'
])

function normalizarCaja (value) {
  const caja = Number.parseInt(value, 10)
  return CAJAS_VALIDAS.includes(caja) ? caja : null
}

function redondearMoneda (value) {
  return roundCurrency(value)
}

export default {
  name: 'SalePage',
  components: { SaleComboPicker },
  data () {
    return {
      agencia_id: parseInt(localStorage.getItem('agencia_id')),
      // Formato de impresión de la factura; por defecto el ticket pequeño
      facturaPequena: true,
      // El administrador eligió una agencia distinta a la suya en el selector
      agenciaElegidaManual: false,
      caja_numero: normalizarCaja(localStorage.getItem(CAJA_STORAGE_KEY)),
      terminalConfigDialogOpen: false,
      cajasOptions: [
        { label: 'Caja 1', value: 1 },
        { label: 'Caja 2', value: 2 },
        { label: 'Caja 3', value: 3 },
        { label: 'Caja 4', value: 4 }
      ],
      saleDialog: false,
      saleCompleted: false,
      ventaEnviando: false,
      pendingSale: null,
      saleSubmissionMessage: '',
      dialogImagenCompleta: false,
      productoImagenSeleccionado: null,
      zoomScale: 1,
      panX: 0,
      panY: 0,
      isDragging: false,
      dragStartX: 0,
      dragStartY: 0,
      clientDisplayVisible: false,
      clientDisplayWindow: null,
      client: {},
      aporte: 0,
      descuento: 0,
      descuentoPorcentaje: 0,
      qr: false,
      qrId: null,
      qrMonto: null,
      qrVerificando: false,
      qrConsultando: false,
      qrConfirmado: false,
      qrRevision: false,
      qrAviso: '',
      qrVentaId: null,
      qrComprobante: null,
      qrImage: null,
      qrGenerando: false,
      qrCancelando: false,
      qrCopiando: false,
      qrCopiado: false,
      documents: [],
      metodoPago: 'Efectivo',
      montoEfectivoPersonalizado: 0,
      montoQrPersonalizado: 0,
      document: {},
      current_page: 1,
      last_page: 1,
      per_page: 12,
      perPageOptions: [12, 24, 36, 48],
      loadingPedidoOnline: false,
      cambiandoCanal: false,
      ventaDesmontada: false,
      loadingClientSearch: false,
      ruleNumber: [
        val => (val !== null && val !== '') || 'Por favor escriba su cantidad',
        val => (val >= 0 && val < 10000) || 'Por favor escriba una cantidad real'
      ],
      rulePorcentaje: [
        val => (val !== null && val !== '') || 'Por favor escriba el porcentaje',
        val => (val >= 0 && val <= 100) || 'El porcentaje debe estar entre 0 y 100'
      ],
      search: '',
      efectivo: '',
      loading: false,
      products: [],
      totalProducts: 0,
      agencias: [],
      product: { cantidad: 0, nombre: '', barra: '', costo: 0, precio: 0, descripcion: '', category_id: 0 },
      category: 0,
      categories: [
        { name: 'Ver todas las categorias', id: 0 }
      ],
      categoriesTable: [],
      categorySelected: {},
      categoriesTableColumns: [
        { name: 'name', label: 'Nombre', field: 'name', align: 'left', sortable: true },
        { name: 'actions', label: 'Acciones', field: 'actions', align: 'right', sortable: false }
      ],
      order: 'cantidad desc',
      columnsProductosVenta: [
        { label: 'borrar', field: 'borrar', name: 'borrar', align: 'left' },
        { label: 'nombre', field: 'nombre', name: 'nombre', align: 'left' },
        { label: 'cantidadVenta', field: 'cantidadVenta', name: 'cantidadVenta' }
      ],
      orders: [
        { label: 'Ordenar por', value: 'id' },
        { label: 'Menor precio', value: 'precio asc' },
        { label: 'Mayor precio', value: 'precio desc' },
        { label: 'Menor cantidad', value: 'cantidad asc' },
        { label: 'Mayor cantidad', value: 'cantidad desc' },
        { label: 'Orden alfabetico', value: 'nombre asc' }
      ],
      subcategories: [],
      subcategoria: ''
    }
  },
  watch: {
    '$store.user.id' (id) { if (id) this.recoverPendingSale() },
    // La agencia del usuario se conoce recién cuando responde 'me', que puede
    // llegar después de montar esta página. Sin esto quedaba seleccionada la
    // agencia guardada en el login anterior y la venta se emitía con la
    // sucursal SIAT equivocada. El administrador puede cambiarla a mano y su
    // elección manda.
    '$store.user.agencia_id' (agenciaUsuario) {
      if (!agenciaUsuario || this.agenciaElegidaManual) return
      if (parseInt(agenciaUsuario) === this.agencia_id) return

      this.agencia_id = parseInt(agenciaUsuario)
      this.productsGet()
    },
    'client.numeroDocumento' () { this.syncClientDisplayDebounced() },
    'client.complemento' () { this.syncClientDisplayDebounced() },
    'client.nombreRazonSocial' () { this.syncClientDisplayDebounced() },
    'client.email' () { this.syncClientDisplayDebounced() },
    document: {
      handler () { this.syncClientDisplayDebounced() },
      deep: true
    },

    saleDialog (val) {
      if (val) {
        this.saleCompleted = false
        this.clientDisplayVisible = false
        // Cada venta arranca con la factura pequeña marcada
        this.facturaPequena = true
      } else {
        // Diálogo cerrado (botón X, Atrás, o después de venta)
        if (this.clientDisplayVisible) {
          this.clientDisplayVisible = false
          this.clearClientDisplayData()
        }
        this.resetQrState()
      }
    },

    metodoPago (val, oldVal) {
      if (val === 'Personalizado') {
        this.montoEfectivoPersonalizado = parseFloat(this.totalFinal || 0)
        this.montoQrPersonalizado = 0
      }
      // El QR generado quedó atado a un monto/modo anterior: se invalida al cambiar
      if (oldVal !== val && this.qrId) {
        this.cancelarQr()
      }
    },

    totalFinal (val) {
      if (this.metodoPago === 'Personalizado') {
        this.montoEfectivoPersonalizado = parseFloat(val || 0)
        this.montoQrPersonalizado = 0
      }
    }
  },
  mounted () {
    this.recoverPendingSale()
    this.productsGet()
    this.catalogosGet()
    this.verificarConfiguracionTerminal()
    window.addEventListener('keydown', this.handleSecretTerminalKey)
    window.addEventListener('storage', this.handleTerminalStorageChange)
    window.addEventListener('stock-actualizado', this.handleStockActualizado)
  },
  beforeUnmount () {
    this.ventaDesmontada = true
    window.removeEventListener('keydown', this.handleSecretTerminalKey)
    window.removeEventListener('storage', this.handleTerminalStorageChange)
    window.removeEventListener('stock-actualizado', this.handleStockActualizado)
    if (this.productosAbort) this.productosAbort.abort()
    this.closeClientDisplay()
    this.detenerPollingQr()
    clearTimeout(this._qrCopyTimer)
  },
  computed: {
    comboGroups () {
      const groups = new Map()
      this.$store.productosVenta.forEach(p => { if (p.combo_grupo && !groups.has(p.combo_grupo)) groups.set(p.combo_grupo, { grupo: p.combo_grupo, nombre: p.combo_nombre, cantidad: Number(p.combo_cantidad) }) })
      return [...groups.values()]
    },
    canalVenta () { return this.$store.canalVenta || 'sucursal' },
    onlineTickets () {
      const tickets = new Map()
      this.$store.productosVenta.forEach(p => {
        if (p.online_order_number) tickets.set(p.online_order_number, { number: p.online_order_number, source: p.online_order_source })
      })
      return Array.from(tickets.values())
    },
    MIN_CARACTERES_BUSQUEDA: () => MIN_CARACTERES_BUSQUEDA,
    buscarMuyCorto () {
      const largo = (this.search || '').trim().length
      return largo > 0 && largo < MIN_CARACTERES_BUSQUEDA
    },
    urlImagenCompleta () {
      if (!this.productoImagenSeleccionado?.imagen) return ''
      const img = this.productoImagenSeleccionado.imagen
      return img.includes('http') ? img : `${this.$url}../images/${img}`
    },
    // ✅ PRODUCTOS QUE SOBREPASARON STOCK (se muestra en tiempo real)
    productosSobrepasaronStock () {
      const productos = []

      this.$store.productosVenta.forEach(product => {
        const stockDisponible = product.cantidadReal
        const requested = this.basketQuantity(product.id)
        if (requested > stockDisponible && !productos.some(p => p.id === product.id)) {
          productos.push({
            id: product.id,
            nombre: product.nombre,
            cantidadSolicitada: requested,
            stockDisponible
          })
        }
      })

      return productos
    },

    // Total SIN NINGÚN descuento (precio original * cantidad)
    totalSinDescuentos () {
      let s = 0
      this.$store.productosVenta.forEach(p => {
        const precio = roundCurrency(p.precio)
        s = s + parseFloat(precio * p.cantidadVenta)
      })
      return formatMoney(s)
    },

    // Descuento aplicado por el sistema (diferencia entre precio original y precio con descuento)
    totalDescuentoSistema () {
      let s = 0
      this.$store.productosVenta.forEach(p => {
        const precioOriginal = roundCurrency(p.precio)
        const precioConDescuento = roundCurrency(p.precioVenta)
        s = s + (Math.max(0, precioOriginal - precioConDescuento) * p.cantidadVenta)
      })
      return formatMoney(s)
    },

    // Total CON descuento del sistema (lo que ya venías usando)
    totalConDescuentoSistema () {
      let s = 0
      this.$store.productosVenta.forEach(p => {
        const precioConDescuento = roundCurrency(p.precioVenta)
        s = s + parseFloat(precioConDescuento * p.cantidadVenta)
      })
      return formatMoney(s)
    },

    // Resultado exacto antes del único redondeo comercial.
    totalCalculado () {
      const totalConSistema = parseFloat(this.totalConDescuentoSistema)
      const descAdicional = redondearMoneda(this.descuento)
      const aporte = redondearMoneda(this.aporte)
      return formatMoney(totalConSistema + aporte - descAdicional)
    },

    totalFinal () {
      return formatPayable(this.totalCalculado)
    },

    descuentoEfectivo () {
      const totalConSistema = parseFloat(this.totalConDescuentoSistema) || 0
      const descAdicional = redondearMoneda(this.descuento)
      const aporte = redondearMoneda(this.aporte)
      const totalFinal = parseFloat(this.totalFinal) || 0
      if (descAdicional > 0 && aporte === 0 && totalConSistema >= totalFinal) {
        return redondearMoneda(totalConSistema - totalFinal)
      }
      return descAdicional
    },

    totalCanasta () {
      return formatPayable(this.totalConDescuentoSistema)
    },

    // CAMBIO CALCULADO CORREGIDO
    cambioCalculado () {
      const efectivo = parseFloat(this.efectivo || 0)
      const totalFinal = parseFloat(this.totalFinal || 0)

      // Fórmula corregida: (Efectivo - Aporte) - Total Final
      const cambio = efectivo - totalFinal

      return roundPayable(cambio)
    },

    totalganancia () {
      let s = 0
      this.$store.productosVenta.forEach(p => {
        const precio = roundCurrency(p.precio)
        s = s + Math.max(0, precio - roundCurrency(p.precioVenta)) * p.cantidadVenta
      })
      return formatMoney(s)
    },

    // Mantener compatibilidad con código existente
    total () {
      return this.totalConDescuentoSistema
    },

    // Monto a cobrar por QR: el total completo, o solo la parte QR en pago dividido
    montoParaQr () {
      if (this.metodoPago === 'Personalizado') {
        return parseFloat(this.montoQrPersonalizado || 0)
      }
      return parseFloat(this.totalFinal || 0)
    }
  },
  methods: {
    comboLineKey,
    basketQuantity (id) { return this.$store.productosVenta.filter(p => Number(p.id) === Number(id)).reduce((n, p) => n + Number(p.cantidadVenta), 0) },
    basketPayload (rows) { return rows.map(p => ({ id: p.id, cantidadVenta: p.cantidadVenta, online_order_number: p.online_order_number || null, ...comboMetadata(p) })) },
    async verifyComboBasket (staged, original) {
      const userId = this.$store.user?.id
      const agency = this.agencia_id
      const { data } = await this.$axios.post('verificar-stock-venta', { canal_venta: 'trae', agencia_id: this.agencia_id, permitir_sustitucion_pendiente: true, productos: this.basketPayload(staged) })
      if (this.ventaDesmontada || this.$store.user?.id !== userId || this.$store.productosVenta !== original || Number(this.agencia_id) !== Number(agency)) return false
      const prices = new Map(data.precios.map(p => [p.line_key || String(p.id), p]))
      staged.forEach(p => {
        const price = prices.get(comboLineKey(p))
        if (!price) throw new Error('No se pudieron verificar todos los precios del combo.')
        Object.assign(p, { ...(price.stock !== undefined ? { cantidadReal: price.stock, cantidad: price.stock } : {}), combo_reemplazable: !!price.reemplazable, sustitucion_pendiente: !!price.sustitucion_pendiente, precio: formatMoney(price.precio), precioVenta: formatMoney(price.precioVenta), porcentajeEfectivo: Number(price.porcentajeEfectivo), porcentaje: Number(price.porcentajeEfectivo), promocion: price.promocion, promocion_id: price.promocion_id })
      })
      this.$store.productosVenta = staged
      this.$store.canalVenta = 'trae'
      this.aporte = 0; this.descuento = 0; this.descuentoPorcentaje = 0
      this.productsGet()
      return true
    },
    async handleComboSelection (combo, group) {
      if (!group) return this.cargarCombo(combo)
      if (this.pendingSale || this.cambiandoCanal || this.saleDialog || this.ventaDesmontada) return
      const original = this.$store.productosVenta
      const current = original.filter(p => p.combo_grupo === group)
      if (!current.length || current.some(p => Number(p.combo_id) !== Number(combo.id))) return
      const count = current[0].combo_cantidad
      const staged = original.filter(p => p.combo_grupo !== group).map(p => ({ ...p }))
      combo.items.forEach(item => staged.push({
        id: item.product_id,
        nombre: item.nombre,
        imagen: item.imagen || 'productDefault.jpg',
        precio: item.precio_base,
        precioVenta: item.precio_unitario,
        cantidadReal: item.stock,
        cantidad: item.stock,
        cantidadVenta: item.cantidad * count,
        cantidadPedida: item.cantidad * count,
        buys: [],
        combo_id: combo.id,
        combo_nombre: combo.nombre,
        combo_grupo: group,
        combo_cantidad: count,
        combo_unidades_producto: item.cantidad,
        combo_reemplazable: !!item.reemplazable,
        combo_producto_original_id: item.producto_original_id ?? item.product_id,
        combo_version: combo.version
      }))
      this.cambiandoCanal = true
      try { await this.verifyComboBasket(staged, original) } catch (e) { this.$alert.error(e.response?.data?.message || e.message) } finally { this.cambiandoCanal = false }
    },
    replaceCartCombo (row) {
      if (this.pendingSale || this.cambiandoCanal || this.saleDialog || !row.combo_reemplazable) return
      const items = this.$store.productosVenta.filter(p => p.combo_grupo === row.combo_grupo)
      this.$refs.comboPicker.openSubstitutes({
        id: row.combo_id,
        nombre: row.combo_nombre,
        precio_total: items.reduce((sum, p) => sum + Number(p.precioVenta) * Number(p.combo_unidades_producto), 0),
        items: items.map(p => ({ nombre: p.nombre, cantidad: p.combo_unidades_producto, precio_unitario: p.precioVenta, reemplazable: p.combo_reemplazable }))
      }, row.combo_grupo)
    },
    async cargarCombo (combo) {
      if (this.pendingSale || this.ventaDesmontada || this.cambiandoCanal || this.saleDialog || this.loadingPedidoOnline || this.loading) return
      if (this.$store.productosVenta.some(p => p.online_order_number)) { this.$alert.error('Finalice o retire el pedido online antes de cargar un combo interno.'); return }
      const original = this.$store.productosVenta
      let group
      try { group = createComboGroup() } catch (e) { this.$alert.error('No se pudo identificar el combo. Actualiza el navegador e inténtalo de nuevo.'); return }
      const staged = original.map(p => ({ ...p }))
      combo.items.forEach(item => staged.push({ id: item.product_id, nombre: item.nombre, imagen: item.imagen || 'productDefault.jpg', precio: item.precio_base, precioVenta: item.precio_unitario, cantidadReal: item.stock, cantidad: item.stock, cantidadVenta: item.cantidad, cantidadPedida: item.cantidad, buys: [], combo_id: combo.id, combo_nombre: combo.nombre, combo_grupo: group, combo_cantidad: 1, combo_unidades_producto: item.cantidad, combo_reemplazable: !!item.reemplazable, combo_producto_original_id: item.producto_original_id ?? item.product_id, combo_version: combo.version }))
      this.cambiandoCanal = true
      try { await this.verifyComboBasket(staged, original) } catch (e) { this.$alert.error(e.response?.data?.message || e.message || 'No se pudo cargar el combo.') } finally { this.cambiandoCanal = false }
    },
    async ajustarCombo (group, delta) {
      if (this.pendingSale || this.cambiandoCanal || this.saleDialog || this.loading) return
      const original = this.$store.productosVenta
      const count = group.cantidad + delta
      if (count <= 0) { this.quitarCombo(group.grupo); return }
      if (count > 100) return
      const staged = original.map(p => p.combo_grupo === group.grupo ? { ...p, combo_cantidad: count, cantidadVenta: p.combo_unidades_producto * count, cantidadPedida: p.combo_unidades_producto * count } : { ...p })
      this.cambiandoCanal = true
      try { await this.verifyComboBasket(staged, original) } catch (e) { this.$alert.error(e.response?.data?.message || e.message) } finally { this.cambiandoCanal = false }
    },
    quitarCombo (group) { if (this.pendingSale || this.cambiandoCanal || this.saleDialog) return; this.$store.productosVenta = this.$store.productosVenta.filter(p => p.combo_grupo !== group) },
    async cambiarCanalVenta () {
      if (this.pendingSale || this.cambiandoCanal || this.saleDialog || this.loadingPedidoOnline || this.loading) return
      const next = this.canalVenta === 'trae' ? 'sucursal' : 'trae'
      if (next === 'sucursal' && this.$store.productosVenta.some(p => p.combo_grupo)) { this.$alert.error('Retira los combos internos para cambiar a una venta normal.'); return }
      if (next === 'trae' && this.$store.productosVenta.some(p => p.online_order_number)) {
        this.$alert.error('Finalice o quite el pedido online antes de activar Venta TRAE.')
        return
      }
      this.cambiandoCanal = true
      const userId = this.$store.user?.id
      const agency = this.agencia_id
      const items = this.$store.productosVenta
      try {
        if (items.length) {
          const { data } = await this.$axios.post('verificar-stock-venta', {
            canal_venta: next,
            agencia_id: this.agencia_id,
            productos: items.map(p => ({ id: p.id, cantidadVenta: p.cantidadVenta }))
          })
          if (this.ventaDesmontada || this.$store.user?.id !== userId || this.$store.productosVenta !== items || Number(this.agencia_id) !== Number(agency)) return
          const prices = new Map(data.precios.map(p => [Number(p.id), p]))
          if (items.some(p => !prices.has(Number(p.id)))) throw new Error('No se pudieron verificar todos los precios.')
          items.forEach(p => {
            const price = prices.get(Number(p.id))
            p.precio = formatMoney(price.precio)
            p.precioVenta = formatMoney(price.precioVenta)
            p.porcentajeEfectivo = Number(price.porcentajeEfectivo)
            p.porcentaje = p.porcentajeEfectivo
            p.promocion = price.promocion
            p.promocion_id = price.promocion_id
          })
        }
        this.$store.canalVenta = next
        this.aporte = 0
        this.descuento = 0
        this.descuentoPorcentaje = 0
        this.productsGet()
      } catch (e) {
        this.$alert.error(e.response?.data?.errores?.[0] || e.response?.data?.message || e.message || 'No se pudo cambiar el canal de venta.')
      } finally { this.cambiandoCanal = false }
    },
    hasProductSavings,
    redondearMoneda,
    formatCurrency (value) {
      return formatMoney(value)
    },
    ahorroProducto (product) {
      const precioAnterior = Number(product?.precio ?? 0)
      const precioVenta = Number(product?.precioVenta ?? product?.precio ?? 0)
      return formatMoney(Math.max(0, precioAnterior - precioVenta))
    },
    // ✅ VERIFICAR STOCK AL CONFIRMAR VENTA
    verificarStockCanasta () {
      const productosSinStock = []

      this.$store.productosVenta.forEach(product => {
        const stockDisponible = product.cantidadReal
        const requested = this.basketQuantity(product.id)
        if (requested > stockDisponible && !productosSinStock.some(p => p.id === product.id)) {
          productosSinStock.push({
            id: product.id,
            nombre: product.nombre,
            cantidadSolicitada: requested,
            stockDisponible
          })
        }
      })

      return productosSinStock
    },

    // Clases dinámicas para productos
    getProductCardClass (product) {
      if (product.cantidadReal <= 0) {
        return 'bg-grey-3 cursor-not-allowed'
      }
      return 'bg-white cursor-pointer'
    },

    getStockTextClass (product) {
      if (product.cantidadReal <= 0) {
        return 'text-center text-bold text-red'
      } else if (product.cantidadReal <= 5) {
        return 'text-center text-bold text-orange'
      }
      return 'text-center text-bold'
    },

    // Método para calcular el cambio
    calcularCambio () {
      this.$forceUpdate()
    },

    onAporteChange () {
      if (this.qrId) this.cancelarQr()
      this.calcularCambio()
    },

    onMontoEfectivoChange (val) {
      const total = parseFloat(this.totalFinal || 0)
      const efe = parseFloat(val || 0)
      this.montoQrPersonalizado = Math.max(0, redondearMoneda(total - efe))
      // El monto del QR cambió: el QR ya generado quedó desactualizado
      if (this.qrId) this.cancelarQr()
    },

    onMontoQrChange (val) {
      const total = parseFloat(this.totalFinal || 0)
      const qr = parseFloat(val || 0)
      this.montoEfectivoPersonalizado = Math.max(0, redondearMoneda(total - qr))
      // El monto del QR cambió: el QR ya generado quedó desactualizado
      if (this.qrId) this.cancelarQr()
    },

    // Actualizar descuento desde monto fijo
    actualizarDesdeMonto (nuevoMonto) {
      if (nuevoMonto === '' || nuevoMonto === null || Number.isNaN(Number(nuevoMonto))) {
        this.descuento = 0
        this.descuentoPorcentaje = 0
      } else {
        this.descuento = redondearMoneda(nuevoMonto)

        // Calcular el porcentaje equivalente sobre el total con descuento del sistema
        const baseDescuento = parseFloat(this.totalConDescuentoSistema) || 0
        if (baseDescuento > 0) {
          this.descuentoPorcentaje = parseFloat(((this.descuento / baseDescuento) * 100).toFixed(2))
        } else {
          this.descuentoPorcentaje = 0
        }
      }
      if (this.qrId) this.cancelarQr()
      this.calcularCambio()
    },

    // Actualizar descuento desde porcentaje
    actualizarDesdePorcentaje (nuevoPorcentaje) {
      if (nuevoPorcentaje === '' || nuevoPorcentaje === null || Number.isNaN(Number(nuevoPorcentaje))) {
        this.descuentoPorcentaje = 0
        this.descuento = 0
      } else {
        this.descuentoPorcentaje = parseFloat(nuevoPorcentaje)

        // Calcular el monto equivalente sobre el total con descuento del sistema
        const baseDescuento = parseFloat(this.totalConDescuentoSistema) || 0
        this.descuento = redondearMoneda(baseDescuento * (this.descuentoPorcentaje / 100))
      }
      if (this.qrId) this.cancelarQr()
      this.calcularCambio()
    },

    // Calcular monto desde porcentaje (para el hint)
    calcularMontoDesdePorcentaje () {
      const baseDescuento = parseFloat(this.totalConDescuentoSistema) || 0
      if (this.descuentoPorcentaje > 0 && baseDescuento > 0) {
        return formatMoney(baseDescuento * (this.descuentoPorcentaje / 100))
      }
      return '0.00'
    },

    // Categorías, subcategorías, agencias y documentos en una sola petición,
    // cacheada en el store: al volver a esta página ya no se pide nada.
    async catalogosGet () {
      await this.$store.fetchCatalogos(this.$axios, [
        'categories',
        'subcategories',
        'agencias',
        'documents'
      ])

      this.categories = [{ name: 'Ver todas las categorias', id: 0 }, ...this.$store.categories]
      this.categoriesTable = this.$store.categories
      this.subcategories = this.$store.subcategories
      this.agencias = [{ nombre: 'Selecciona una agencia', id: 0 }, ...this.$store.agencias]

      this.documents = this.$store.documents.map(r => ({ ...r, label: r.descripcion }))
      this.document = this.documents[0]
    },

    // El selector solo está habilitado para el administrador: marcar la
    // elección evita que la agencia del usuario la vuelva a sobreescribir.
    agenciaSeleccionada () {
      this.agenciaElegidaManual = true
      this.productsGet()
    },

    async saleInsert () {
      if (this.ventaEnviando || this.ventaDesmontada || this.saleCompleted) return
      if (this.qrGenerando || (!this.pendingSale && this.qrId && !this.qrComprobante)) return
      if (!this.pendingSale && (!this.saleDialog || !this.$store.productosVenta.length)) return
      this.ventaEnviando = true
      this.loading = true
      try {
        if (!this.pendingSale) this.prepareSaleRequest()
        const pending = this.pendingSale
        this.saleSubmissionMessage = 'Guardando la venta y preparando la factura. No vuelva a enviarla.'
        const { data } = await this.$axios.post('sales', pending.payload, { timeout: 60000 })
        if (!data?.id) throw new Error('El servidor no confirmó el número de venta.')
        if (this.ventaDesmontada || Number(this.$store.user?.id) !== Number(pending.userId)) return
        await this.completeRegisteredSale(data)
      } catch (err) {
        if (!this.pendingSale) this.$alert.error(err.message || 'No se pudo preparar la venta.')
        else await this.reconcileSaleRequest(err)
      } finally { this.ventaEnviando = false; this.loading = false }
    },
    prepareSaleRequest () {
      if (!this.$store.user?.id) throw new Error('Espere a que termine de cargar su sesión.')
      const totalVenta = redondearMoneda(this.totalFinal)
      const docCliente = String(this.client?.numeroDocumento ?? '0').trim()
      const agenciaActual = this.agencias.find(a => Number(a.id) === Number(this.agencia_id))
      const sucursalSiat = Number(agenciaActual?.sucursal ?? this.$store.user?.agencia?.sucursal ?? 0)
      if (docCliente !== '0' && sucursalSiat > 0 && totalVenta <= 0) {
        throw new Error('Una factura con NIT/CI no puede quedar en Bs 0,00. Reduce el descuento manual o emite sin NIT.')
      }
      if (this.metodoPago === 'Personalizado') {
        const totalDividido = redondearMoneda(
          redondearMoneda(this.montoEfectivoPersonalizado) + redondearMoneda(this.montoQrPersonalizado)
        )
        if (totalDividido !== totalVenta) {
          throw new Error('La suma del pago en efectivo y QR debe ser igual al total de la venta.')
        }
      }

      this.detenerPollingQr()
      this.client.codigoTipoDocumentoIdentidad = this.document.codigoClasificador
      this.$store.productosVenta.forEach(p => {
        p.precioVenta = redondearMoneda(p.precioVenta)
        p.subTotal = redondearMoneda(p.cantidadPedida * p.precioVenta)
      })
      const data = {
        request_id: this.qrComprobante?.request_id || createComboGroup(),
        ...(this.qrComprobante && { qrConfirmation: this.qrComprobante.confirmation }),
        montoTotal: this.totalFinal,
        client: this.client,
        aporte: redondearMoneda(this.aporte),
        descuento: redondearMoneda(this.descuento),
        qr: this.qr,
        qrId: this.qrId,
        efectivo: this.efectivo,
        products: this.$store.productosVenta,
        metodoPago: this.metodoPago,
        montoEfectivo: this.metodoPago === 'Personalizado' ? redondearMoneda(this.montoEfectivoPersonalizado) : null,
        montoQr: this.metodoPago === 'Personalizado' ? redondearMoneda(this.montoQrPersonalizado) : null,
        agencia_id: this.agencia_id,
        canal_venta: this.canalVenta
      }
      const pending = JSON.parse(JSON.stringify({ userId: this.$store.user.id, request_id: data.request_id, payload: data }))
      savePendingSale(pending)
      this.pendingSale = pending
    },
    recoverPendingSale () {
      if (!this.$store.user?.id || this.pendingSale || this.ventaDesmontada) return
      try {
        this.pendingSale = readPendingSale(this.$store.user.id)
        if (this.pendingSale) { this.saleSubmissionMessage = 'Hay una venta sin confirmar. Compruebe su estado o reintente la misma operación.'; this.checkPendingSale() }
      } catch (err) { this.$alert.error(err.message) }
    },
    async checkPendingSale () {
      if (!this.pendingSale || this.ventaEnviando) return
      this.ventaEnviando = true
      try {
        const pending = this.pendingSale
        const { data } = await this.$axios.get(`sale-requests/${pending.request_id}`, { timeout: 15000 })
        if (!data?.id) throw new Error('No se pudo confirmar el número de venta.')
        if (this.ventaDesmontada || Number(this.$store.user?.id) !== Number(pending.userId)) return
        await this.completeRegisteredSale(data)
      } catch (err) { this.saleSubmissionMessage = 'Todavía no hay confirmación. Reintente la misma venta; se conservará su identificador.'; this.$alert.error(err.response?.data?.message || this.saleSubmissionMessage) } finally { this.ventaEnviando = false }
    },
    async reconcileSaleRequest (err) {
      const pending = this.pendingSale
      if (!pending || this.ventaDesmontada || Number(this.$store.user?.id) !== Number(pending.userId)) return
      try {
        const { data } = await this.$axios.get(`sale-requests/${pending.request_id}`, { timeout: 15000 })
        if (!data?.id) throw new Error('Respuesta sin venta confirmada.')
        if (this.ventaDesmontada || Number(this.$store.user?.id) !== Number(pending.userId)) return
        await this.completeRegisteredSale(data)
        return
      } catch (lookupError) {
        if (lookupError.response?.status === 404 && [400, 422].includes(err.response?.status)) {
          clearPendingSale(pending.userId)
          this.pendingSale = null
          this.saleSubmissionMessage = ''
          const errors = err.response?.data?.errors
          this.$alert.error((errors && Object.values(errors).flat()[0]) || err.response?.data?.message || 'Revise los datos de la venta.')
          return
        }
      }
      this.saleSubmissionMessage = 'No se pudo confirmar el resultado. Compruebe la venta o reintente esta misma operación; no genere otra.'
      this.$alert.error(this.saleSubmissionMessage)
    },
    async completeRegisteredSale (ventaRegistrada) {
      const pending = this.pendingSale
      if (!pending) return
      const vendidos = pending.payload.products.map(p => ({ id: p.id, cantidad: Number(p.cantidadPedida) || 0 }))
      clearPendingSale(pending.userId)
      this.pendingSale = null
      this.saleSubmissionMessage = ''
      this.$alert.success(`Venta #${ventaRegistrada.id} registrada correctamente.`)
      // Indicar que la venta se completó antes de cerrar el diálogo
      this.saleCompleted = true
      this.saleDialog = false
      const wasTrae = this.canalVenta === 'trae'
      this.$store.productosVenta = []
      this.$store.canalVenta = 'sucursal'

      // Lo vendido (cantidadPedida es lo que descuenta el backend): se corrige
      // el stock en pantalla y se avisa a las demás cajas sin volver a consultar
      productosCacheInvalidar(vendidos.map(p => p.id))
      if (!ventaRegistrada.solicitud_repetida) {
        vendidos.forEach(v => {
          const enGrid = this.products.find(p => p.id === v.id)
          if (!enGrid) return
          // La reserva de la canasta ya no aplica: el stock visible es el real
          enGrid.cantidadReal = Math.max(0, Number(enGrid.cantidadReal) - v.cantidad)
          enGrid.cantidad = enGrid.cantidadReal
        })
      }
      try {
        if (!ventaRegistrada.solicitud_repetida) this.notifySocket('stock_actualizado', { agencia_id: this.agencia_id, origen: ORIGEN_VENTA, productos: vendidos })
        this.notifySocket('clienteSaleComplete', { timestamp: Date.now().toString(), agencia_id: this.agencia_id, caja: this.caja_numero })
      } catch (err) { console.warn('Venta registrada; no se pudo actualizar la pantalla remota.', err) }
      this.client = {}
      this.aporte = 0
      this.qr = false
      this.efectivo = ''
      this.descuento = 0
      this.descuentoPorcentaje = 0
      this.montoEfectivoPersonalizado = 0
      this.montoQrPersonalizado = 0
      this.resetQrState()
      this.products.forEach(p => {
        p.cantidadPedida = 0
      })
      this.totalProducts = 0
      if (wasTrae || ventaRegistrada.solicitud_repetida) this.productsGet()
      // Con factura SIAT (venta 'F' y numeroFactura > 0) se imprime la factura;
      // si no se facturó (numeroFactura = 0, cliente sin NIT) se imprime la nota de venta.
      if (ventaRegistrada.procesamiento_pendiente || ventaRegistrada.advertencia_procesamiento || ventaRegistrada.estado === 'ANULADO' || ventaRegistrada.deleted_at || (Number(ventaRegistrada.numeroFactura) > 0 && ventaRegistrada.venta !== 'F')) {
        this.$q.notify({ type: 'warning', timeout: 15000, message: `La venta #${ventaRegistrada.id} ya está registrada. Su factura o estado requiere revisión en Movimientos; no registre otra venta.` })
        return
      }
      const tieneFactura = ventaRegistrada.venta === 'F' && Number(ventaRegistrada.numeroFactura) > 0
      try {
        await (tieneFactura
          ? (this.facturaPequena ? Imprimir.facturaPequena(ventaRegistrada) : Imprimir.factura(ventaRegistrada))
          : Imprimir.nota(ventaRegistrada))
      } catch (err) { this.$alert.error(`La venta #${ventaRegistrada.id} se registró; falló la impresión. Puede reimprimirla desde Movimientos.`) }
    },

    guardarCajaNumero (val) {
      const caja = normalizarCaja(val)
      if (!caja) {
        this.$q.notify({ type: 'negative', message: 'El número de caja no es válido.' })
        return
      }

      this.caja_numero = caja
      localStorage.setItem(CAJA_STORAGE_KEY, caja.toString())
      window.dispatchEvent(new CustomEvent('terminal-caja-changed', {
        detail: { caja }
      }))
      this.$q.notify({
        type: 'positive',
        message: `Esta computadora quedó configurada como Caja ${caja}.`,
        timeout: 2500
      })
    },

    abrirConfigTerminal (configuracionInicial = false) {
      if (this.terminalConfigDialogOpen) return
      this.terminalConfigDialogOpen = true

      const dialog = this.$q.dialog({
        title: configuracionInicial ? 'Configuración inicial del terminal' : 'Acceso restringido',
        message: configuracionInicial
          ? 'Esta computadora todavía no tiene una caja asignada. Ingrese la contraseña de administración.'
          : 'Ingrese la contraseña para cambiar la caja asignada a esta computadora.',
        prompt: {
          model: '',
          type: 'password',
          label: 'Contraseña',
          outlined: true,
          isValid: val => String(val || '').length > 0
        },
        ok: { label: 'Continuar', color: 'primary' },
        cancel: configuracionInicial ? false : { label: 'Cancelar', flat: true },
        persistent: true
      })
      this._terminalConfigDialog = dialog

      dialog.onOk(password => {
        if (String(password) !== TERMINAL_CONFIG_PASSWORD) {
          this.$q.notify({
            type: 'negative',
            message: 'Contraseña incorrecta.',
            timeout: 2000
          })
          if (configuracionInicial && !this.caja_numero) {
            setTimeout(() => this.abrirConfigTerminal(true), 300)
          }
          return
        }

        this.seleccionarCajaTerminal(configuracionInicial)
      }).onDismiss(() => {
        if (this._terminalConfigDialog === dialog) {
          this._terminalConfigDialog = null
          this.terminalConfigDialogOpen = false
        }
      })
    },

    seleccionarCajaTerminal (configuracionInicial = false) {
      const dialog = this.$q.dialog({
        title: 'Caja asignada a esta computadora',
        message: 'Seleccione la caja física correspondiente. Se conservará aunque cambie el usuario o el turno.',
        options: {
          type: 'radio',
          model: this.caja_numero || 1,
          items: this.cajasOptions.map(c => ({ label: c.label, value: c.value }))
        },
        ok: { label: 'Guardar configuración', color: 'primary' },
        cancel: configuracionInicial ? false : { label: 'Cancelar', flat: true },
        persistent: true
      })
      this._terminalConfigDialog = dialog
      this.terminalConfigDialogOpen = true

      dialog.onOk(val => this.guardarCajaNumero(val)).onDismiss(() => {
        if (this._terminalConfigDialog === dialog) {
          this._terminalConfigDialog = null
          this.terminalConfigDialogOpen = false
        }
      })
    },

    verificarConfiguracionTerminal () {
      // La caja se configura a pedido; entrar al sistema no obliga a asignarla.
      this.caja_numero = normalizarCaja(localStorage.getItem(CAJA_STORAGE_KEY))
    },

    handleTerminalStorageChange (e) {
      if (e.key !== CAJA_STORAGE_KEY) return

      const nuevaCaja = normalizarCaja(e.newValue)
      if (nuevaCaja === this.caja_numero) return

      this.caja_numero = nuevaCaja
      if (nuevaCaja) {
        if (this._terminalConfigDialog && typeof this._terminalConfigDialog.hide === 'function') {
          this._terminalConfigDialog.hide()
        }
        this.$q.notify({
          type: 'info',
          message: `Configuración sincronizada: Caja ${nuevaCaja}.`,
          timeout: 1800
        })
      }
    },

    handleSecretTerminalKey (e) {
      // Atajo secreto para el dueño/administrador: Ctrl + Alt + C
      if (e.ctrlKey && e.altKey && (e.key === 'c' || e.key === 'C')) {
        e.preventDefault()
        this.abrirConfigTerminal(false)
      }
    },

    // ===== PAGO CON QR (Baneco) =====
    generarQr () {
      if (this.qrGenerando || this.qrId || this.pendingSale) return
      const amount = this.montoParaQr
      if (!amount || amount <= 0) return

      this.qrGenerando = true
      this.$axios.post('qr/generar', {
        amount,
        description: `Venta ${this.client?.nombreRazonSocial || ''}`.trim()
      }).then(res => {
        if (!this.saleDialog || this.ventaDesmontada || !this.qrGenerando) return
        this.qrGenerando = false
        this.qrMonto = amount
        this.qrId = res.data.qrId
        this.qrImage = res.data.qrImage
        this.iniciarPollingQr()
        // Mostrar el QR también en la pantalla del cliente (pantallaCobro)
        this.notifySocket('clienteQrData', {
          qrImage: this.qrImage,
          monto: amount,
          visible: true,
          agencia_id: this.agencia_id,
          caja: this.caja_numero
        })
      }).catch(err => {
        this.qrGenerando = false
        this.$alert.error(err.response?.data?.message || 'No se pudo generar el QR')
      })
    },

    iniciarPollingQr () {
      this.detenerPollingQr()
      // Consultar cada 3 segundos si el QR ya fue pagado
      this._qrPollInterval = setInterval(() => {
        this.consultarEstadoQr()
      }, 3000)
    },

    detenerPollingQr () {
      if (this._qrPollInterval) {
        clearInterval(this._qrPollInterval)
        this._qrPollInterval = null
      }
    },

    async consultarEstadoQr (manual = false) {
      const id = this.qrId
      if (!id || this.ventaDesmontada || !this.saleDialog || this.qrCancelando || this.ventaEnviando || this.pendingSale || this.qrVentaId) return
      // Un clic durante la consulta automática aprovecha esa misma respuesta.
      if (manual) this.qrVerificando = true
      if (this.qrConsultando) return
      this.qrConsultando = true
      try {
        const { data } = await this.$axios.get(`qr/estado/${encodeURIComponent(id)}`, { params: { amount: this.qrMonto }, timeout: 15000 })
        if (id !== this.qrId || this.ventaDesmontada || !this.saleDialog || this.qrCancelando) return
        if (data.statusQrCode === 0 && !this.qrConfirmado && !this.qrRevision) {
          this.qrAviso = ''
          if (this.qrVerificando) this.$q.notify({ type: 'info', message: 'El banco aún no confirma el pago.' })
          return
        }
        if (data.statusQrCode === 9 && !this.qrConfirmado && !this.qrRevision) {
          this.$alert.error('El QR fue anulado')
          this.resetQrState()
          return
        }
        this.detenerPollingQr()
        this.qrRevision = true
        if (data.sale_id) {
          this.qrVentaId = data.sale_id
          this.qrAviso = 'Este QR ya está vinculado a la venta #' + data.sale_id + '. No vuelva a cobrar.'
          return
        }
        if (data.statusQrCode !== 1 || !data.confirmation || !data.request_id ||
            Math.round(this.montoParaQr * 100) !== Math.round(this.qrMonto * 100) ||
            !['Qr', 'Personalizado'].includes(this.metodoPago)) {
          this.qrAviso = 'Revise el importe y el estado en Pagos QR. No vuelva a cobrar.'
          return
        }
        this.qrConfirmado = true
        this.qrAviso = ''
        this.qrComprobante = data
        await this.saleInsert()
        if (this.qrId === id && !this.saleCompleted) {
          this.qrAviso = 'Venta pendiente de registro. No vuelva a cobrar. ' +
            (this.pendingSale ? 'Compruebe la venta.' : 'Corrija el error y pulse Verificar pago.')
        }
      } catch (err) {
        if (id !== this.qrId || this.ventaDesmontada || this.qrCancelando) return
        if (err.response?.data?.review) {
          this.detenerPollingQr()
          this.qrRevision = true
          this.qrAviso = err.response.data.message
        } else {
          this.qrAviso = 'No se pudo verificar el pago. Vuelva a verificar antes de cobrar.'
        }
      } finally {
        if (id === this.qrId) {
          this.qrComprobante = null
          this.qrConsultando = false
          this.qrVerificando = false
        }
      }
    },

    async cancelarQr () {
      const id = this.qrId
      if (!id || this.qrCancelando || this.qrConsultando || this.qrVerificando || this.qrRevision || this.ventaEnviando) return
      this.qrCancelando = true
      try {
        await this.$axios.post('qr/cancelar', { qrId: id }, { timeout: 15000 })
        if (id === this.qrId) this.resetQrState()
      } catch {
        if (id !== this.qrId || this.ventaDesmontada) return
        this.qrCancelando = false
        await this.consultarEstadoQr(true)
        if (id === this.qrId && !this.qrRevision) this.$alert.error('No se pudo confirmar la anulación del QR.')
      }
    },

    resetQrState () {
      this.detenerPollingQr()
      clearTimeout(this._qrCopyTimer)
      const teniaQr = !!this.qrId
      this.qrId = null
      this.qrMonto = null
      this.qrVerificando = false
      this.qrConsultando = false
      this.qrConfirmado = false
      this.qrRevision = false
      this.qrAviso = ''
      this.qrVentaId = null
      this.qrComprobante = null
      this.qrImage = null
      this.qrGenerando = false
      this.qrCancelando = false
      this.qrCopiando = false
      this.qrCopiado = false
      if (teniaQr) {
        this.notifySocket('clienteQrData', {
          qrImage: '',
          monto: '',
          visible: false,
          agencia_id: this.agencia_id,
          caja: this.caja_numero
        })
      }
    },

    nombreArchivoQr () {
      const monto = `${formatMoney(this.montoParaQr || 0)}Bs`
      const rawNombre = String(this.client?.nombreRazonSocial || '').trim()
      const doc = String(this.client?.numeroDocumento || '0').trim()
      const pedido = this.onlineTickets?.[0]?.number || ''
      const etiqueta = [
        pedido,
        rawNombre && rawNombre.toUpperCase() !== 'SN' ? rawNombre : (doc !== '0' ? `NIT-${doc}` : (this.caja_numero ? `Caja${this.caja_numero}` : ''))
      ]
        .filter(Boolean)
        .join('_')
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .replace(/[^A-Za-z0-9_-]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 36)
      const ahora = new Date()
      const hh = String(ahora.getHours()).padStart(2, '0')
      const mm = String(ahora.getMinutes()).padStart(2, '0')
      const ref = String(this.qrId || '').slice(-4)
      return ['QR', monto, etiqueta, `${hh}h${mm}`, ref].filter(Boolean).join('_') + '.png'
    },

    dataUrlToPngBlob (dataUrl) {
      const partes = String(dataUrl || '').split(',')
      const bin = window.atob(partes[1] || '')
      const bytes = new Uint8Array(bin.length)
      for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i)
      return new window.Blob([bytes], { type: 'image/png' })
    },

    generarTarjetaQrBlob () {
      const src = this.qrImage
      const montoTexto = `Bs ${formatMoney(this.montoParaQr || 0)}`
      const agenciaActual = this.agencias.find(a => Number(a.id) === Number(this.agencia_id))
      const sucursal = String(agenciaActual?.nombre || this.$store.user?.agencia?.nombre || '').trim()
      const rawNombre = String(this.client?.nombreRazonSocial || '').trim()
      const doc = String(this.client?.numeroDocumento || '0').trim()
      const clienteLinea = rawNombre && rawNombre.toUpperCase() !== 'SN'
        ? (doc !== '0' ? `${rawNombre} (${doc})` : rawNombre)
        : (doc !== '0' ? `NIT/CI: ${doc}` : '')
      const pedidoLinea = this.onlineTickets.length
        ? `Pedido: ${this.onlineTickets.map(t => t.number).join(', ')}`
        : ''
      const ahora = new Date()
      const fechaTexto = ahora.toLocaleDateString('es-BO', { day: '2-digit', month: '2-digit', year: 'numeric' }) +
        ' ' + ahora.toLocaleTimeString('es-BO', { hour: '2-digit', minute: '2-digit', hour12: false })
      const ref = String(this.qrId || '').slice(-6)
      const metaPartes = [
        fechaTexto,
        this.caja_numero ? `Caja ${this.caja_numero}` : '',
        ref ? `Ref #${ref}` : ''
      ].filter(Boolean)

      return new Promise(resolve => {
        const img = new window.Image()
        img.onload = () => {
          try {
            const w0 = Math.max(1, img.naturalWidth || img.width || 300)
            const h0 = Math.max(1, img.naturalHeight || img.height || w0)

            // 1) Copiar el QR 1:1 sobre blanco puro sin alterar ni interpolar píxeles
            const srcCanvas = document.createElement('canvas')
            srcCanvas.width = w0
            srcCanvas.height = h0
            const srcCtx = srcCanvas.getContext('2d')
            srcCtx.fillStyle = '#ffffff'
            srcCtx.fillRect(0, 0, w0, h0)
            srcCtx.imageSmoothingEnabled = false
            srcCtx.drawImage(img, 0, 0, w0, h0)

            // 2) Escalar únicamente por múltiplo entero exacto (1x, 2x, 3x, 4x...)
            //    Nunca reducir ni usar decimales: evita distorsión de módulos QR y soporta compresión de WhatsApp
            const scale = w0 >= 640 ? 1 : Math.max(1, Math.ceil(640 / w0))
            const qrW = w0 * scale
            const qrH = h0 * scale
            const quietPad = 64

            const extraLines = [clienteLinea, pedidoLinea].filter(Boolean)
            const headerH = 136
            const footerH = 220 + (extraLines.length * 38)
            const rawWidth = Math.max(920, qrW + (quietPad * 2))
            const width = rawWidth % 2 === 0 ? rawWidth : rawWidth + 1
            const height = headerH + quietPad + qrH + quietPad + footerH

            const canvas = document.createElement('canvas')
            canvas.width = width
            canvas.height = height
            const ctx = canvas.getContext('2d')

            // Fondo blanco puro en toda la zona del QR (quiet zone limpia sin bordes pegados)
            ctx.fillStyle = '#ffffff'
            ctx.fillRect(0, 0, width, height)

            // Encabezado institucional en alta resolución
            ctx.fillStyle = '#163a5f'
            ctx.fillRect(0, 0, width, headerH)
            ctx.fillStyle = '#ffffff'
            ctx.textAlign = 'center'
            ctx.font = 'bold 34px Arial, sans-serif'
            ctx.fillText('FARMACIA SANTIDAD DIVINA', width / 2, sucursal ? 60 : 80)
            if (sucursal) {
              ctx.fillStyle = '#cfe2f3'
              ctx.font = '23px Arial, sans-serif'
              ctx.fillText(sucursal.slice(0, 48), width / 2, 98)
            }

            // QR centrado en coordenadas enteras exactas y sin suavizado borroso
            const qrX = Math.floor((width - qrW) / 2)
            const qrY = headerH + quietPad
            ctx.imageSmoothingEnabled = false
            ctx.drawImage(srcCanvas, 0, 0, w0, h0, qrX, qrY, qrW, qrH)
            ctx.imageSmoothingEnabled = true

            // Sección inferior informativa separada debajo del margen blanco del QR
            const infoTop = qrY + qrH + quietPad
            ctx.fillStyle = '#f4f7fb'
            ctx.fillRect(0, infoTop, width, height - infoTop)
            ctx.fillStyle = '#dbe4f0'
            ctx.fillRect(0, infoTop, width, 2)

            let cursorY = infoTop + 28
            const pillW = Math.min(width - 96, 700)
            const pillH = 80
            const pillX = Math.floor((width - pillW) / 2)
            ctx.fillStyle = '#e8f5e9'
            ctx.strokeStyle = '#81c784'
            ctx.lineWidth = 3
            ctx.fillRect(pillX, cursorY, pillW, pillH)
            ctx.strokeRect(pillX, cursorY, pillW, pillH)

            ctx.fillStyle = '#1b5e20'
            ctx.font = 'bold 36px Arial, sans-serif'
            ctx.fillText(`MONTO: ${montoTexto}`, width / 2, cursorY + 53)
            cursorY += pillH + 42

            // Datos del cliente / pedido
            ctx.fillStyle = '#1f2937'
            ctx.font = 'bold 24px Arial, sans-serif'
            extraLines.forEach(line => {
              ctx.fillText(line.slice(0, 52), width / 2, cursorY)
              cursorY += 38
            })

            // Fecha, caja y referencia
            ctx.fillStyle = '#4b5563'
            ctx.font = '21px Arial, sans-serif'
            ctx.fillText(metaPartes.join('  ·  '), width / 2, cursorY)
            cursorY += 34
            ctx.fillStyle = '#6b7280'
            ctx.font = '19px Arial, sans-serif'
            ctx.fillText('Código QR de un solo uso · Pago bancario', width / 2, cursorY)

            canvas.toBlob(blob => {
              resolve(blob || this.dataUrlToPngBlob(src))
            }, 'image/png')
          } catch (e) {
            resolve(this.dataUrlToPngBlob(src))
          }
        }
        img.onerror = () => resolve(this.dataUrlToPngBlob(src))
        img.src = src
      })
    },

    async copiarQrImagen () {
      if (!this.qrImage || this.qrCopiando) return
      this.qrCopiando = true
      try {
        const blobPromise = this.generarTarjetaQrBlob()
        let copiado = false

        if (navigator.clipboard?.write && typeof window.ClipboardItem === 'function') {
          try {
            await navigator.clipboard.write([
              new window.ClipboardItem({ 'image/png': blobPromise })
            ])
            copiado = true
          } catch (errPromise) {
            const blob = await blobPromise
            await navigator.clipboard.write([
              new window.ClipboardItem({ 'image/png': blob })
            ])
            copiado = true
          }
        }

        if (copiado) {
          this.qrCopiado = true
          clearTimeout(this._qrCopyTimer)
          this._qrCopyTimer = setTimeout(() => { this.qrCopiado = false }, 2500)
          this.$q.notify({
            type: 'positive',
            icon: 'check_circle',
            message: 'QR copiado al portapapeles. Pégalo con Ctrl + V en WhatsApp.',
            timeout: 2500
          })
          return
        }

        // Respaldo solo si el navegador bloquea portapapeles por HTTP sin SSL
        const blob = await blobPromise
        const url = window.URL.createObjectURL(blob)
        const link = document.createElement('a')
        link.href = url
        link.download = this.nombreArchivoQr()
        document.body.appendChild(link)
        link.click()
        document.body.removeChild(link)
        setTimeout(() => window.URL.revokeObjectURL(url), 1000)
        this.$q.notify({
          type: 'info',
          icon: 'download',
          message: 'El navegador requiere HTTPS para copiar imágenes; se descargó el QR identificado.',
          timeout: 3500
        })
      } catch (err) {
        console.error('Error copiando imagen QR:', err)
        this.$alert.error('No se pudo copiar la imagen del QR.')
      } finally {
        this.qrCopiando = false
      }
    },

    clientSearch () {
      this.$axios.post('searchClient', this.client).then(res => {
        this.loadingClientSearch = false
        if (res.data.nombreRazonSocial !== undefined) {
          this.client.nombreRazonSocial = res.data.nombreRazonSocial
          this.client.email = res.data.email
          this.client.id = res.data.id
          const documento = this.documents.find(r => r.codigoClasificador === res.data.codigoTipoDocumentoIdentidad)
          documento.label = documento.descripcion
          this.document = documento
        }
      }).catch(() => {
        this.loadingClientSearch = false
      })
    },

    searchClient () {
      this.document = this.documents[0]
      this.client.nombreRazonSocial = ''
      this.client.complemento = ''
      this.client.email = ''
      this.client.id = undefined
      clearTimeout(this._searchTimer)
      if (this.client.numeroDocumento === '0' || this.client.numeroDocumento.length >= 5) {
        this.loadingClientSearch = true
        this._searchTimer = setTimeout(() => { this.clientSearch() }, 400)
      }
    },

    searchClientComplemento () {
      this.client.nombreRazonSocial = ''
      this.client.email = ''
      this.client.id = undefined
      clearTimeout(this._searchTimer)
      if (this.client.numeroDocumento.length >= 1) {
        this.loadingClientSearch = true
        this._searchTimer = setTimeout(() => { this.clientSearch() }, 400)
      }
    },

    async clickSale () {
      if (this.cambiandoCanal || this.loading || this.saleDialog) return
      // ✅ VERIFICACIÓN DE STOCK SOLO AL CONFIRMAR
      const productosSinStock = this.verificarStockCanasta()

      if (productosSinStock.length > 0) {
        let mensaje = 'No se puede realizar la venta por falta de stock:\n\n'
        productosSinStock.forEach(producto => {
          mensaje += `• ${producto.nombre}: Solicitado ${producto.cantidadSolicitada}, Disponible ${producto.stockDisponible}\n`
        })
        mensaje += '\nPor favor ajuste las cantidades antes de confirmar la venta.'
        this.$alert.error(mensaje)
        return
      }

      let hayProblema = false
      this.$store.productosVenta.forEach(p => {
        if (!p.precioVenta || p.precioVenta <= 0) {
          this.$alert.error(`El precio de venta de "${p.nombre}" debe ser mayor a 0.`)
          hayProblema = true
        }
      })
      if (hayProblema) return

      try {
        this.loading = true

        // VERIFICACIÓN EN BACKEND
        const items = this.$store.productosVenta
        const userId = this.$store.user?.id
        const agency = this.agencia_id
        const channel = this.canalVenta
        const productos = this.basketPayload(items)
        const signature = JSON.stringify(productos)

        const { data: verificacion } = await this.$axios.post('verificar-stock-venta', {
          productos,
          canal_venta: this.canalVenta,
          agencia_id: this.agencia_id
        })

        if (this.ventaDesmontada || this.$store.user?.id !== userId || this.$store.productosVenta !== items || Number(this.agencia_id) !== Number(agency) ||
          this.canalVenta !== channel || JSON.stringify(this.basketPayload(items)) !== signature) return
        const precios = new Map((verificacion.precios || []).map(p => [p.line_key || String(p.id), p]))
        if (items.some(p => !precios.has(comboLineKey(p)))) throw new Error('No se pudieron verificar todos los precios. Vuelve a intentar cobrar.')
        this.$store.productosVenta.forEach(producto => {
          const precioActual = precios.get(comboLineKey(producto))
          if (!precioActual) return
          producto.precio = formatMoney(precioActual.precio)
          producto.precioVenta = formatMoney(precioActual.precioVenta)
          producto.porcentajeEfectivo = Number(precioActual.porcentajeEfectivo ?? 0)
          producto.porcentaje = producto.porcentajeEfectivo
          producto.promocion = precioActual.promocion
          producto.promocion_id = precioActual.promocion_id
        })

        this.aporte = 0
        this.descuento = 0
        this.descuentoPorcentaje = 0
        this.saleDialog = true
        this.efectivo = 0
        this.qr = false
        this.client = {
          numeroDocumento: '0',
          nombreRazonSocial: 'SN',
          email: '',
          complemento: ''
        }
        this.metodoPago = 'Efectivo'
      } catch (error) {
        this.loading = false
        if (error.response && error.response.data && error.response.data.errores) {
          error.response.data.errores.forEach(msg => {
            this.$alert.error(msg)
          })
        } else {
          this.$alert.error(error.response?.data?.message || error.message || 'Error al verificar stock')
        }
      } finally {
        this.loading = false
      }
    },

    // ✅ CORREGIDO: Usa cantidadReal para verificar stock
    async clickAddSale (product) {
      if (this.cambiandoCanal || this.pendingSale) return
      // Verificación inmediata usando cantidadReal
      if (product.cantidadReal <= 0) {
        this.$q.notify({
          color: 'negative',
          message: 'Producto sin stock disponible',
          icon: 'error',
          position: 'top'
        })
        return
      }

      // Verificación de stock considerando lo ya en canasta
      const productoEnCanasta = this.$store.productosVenta.find(p => p.id === product.id && !p.combo_grupo)
      const cantidadReservada = this.basketQuantity(product.id)
      const stockDisponible = product.cantidadReal - cantidadReservada

      if (stockDisponible <= 0) {
        this.$q.notify({
          color: 'negative',
          message: 'Stock insuficiente',
          icon: 'error',
          position: 'top'
        })
        return
      }

      // Solo actualizar el stock visual para mostrar
      product.cantidad = stockDisponible - 1

      const precioVenta = product.precioVenta ?? (product.porcentaje
        ? this.$filters.precioRebajaVenta(product.precio, product.porcentaje)
        : product.precio)
      product.precioVenta = precioVenta != null ? formatMoney(precioVenta) : precioVenta

      if (productoEnCanasta) {
        productoEnCanasta.cantidadVenta++
        productoEnCanasta.cantidadPedida++
      } else {
        product.cantidadVenta = 1
        product.cantidadPedida = 1
        this.$store.productosVenta.push(product)
      }
    },

    precioVenta (n) {
      if (n.precioVenta === '') {
        n.precioVenta = 1
      }
    },

    redondeo (n) {
      return formatMoney(n)
    },

    addCantidad (n, i) {
      if (this.pendingSale || n.combo_grupo || this.cambiandoCanal || this.saleDialog) return
      n.cantidadPedida++
      n.cantidadVenta = parseInt(n.cantidadVenta) + 1
    },

    // ✅ PERMITE CUALQUIER VALOR - solo valida al confirmar
    cambioNumero (n, i) {
      if (this.pendingSale || n.combo_grupo || this.cambiandoCanal || this.saleDialog) return
      if (n.cantidadVenta !== '') {
        const nuevaCantidad = parseInt(n.cantidadVenta)

        if (!isNaN(nuevaCantidad)) {
          n.cantidadPedida = nuevaCantidad
        }

        // Si es 0 o negativo, eliminar del carrito
        if (nuevaCantidad <= 0) {
          this.$store.productosVenta.splice(i, 1)
          n.cantidadVenta = 0
          n.cantidadPedida = 0
        }
      }
    },

    removeCantidad (n, i) {
      if (this.pendingSale || n.combo_grupo || this.cambiandoCanal || this.saleDialog) return
      n.cantidadPedida--
      if (n.cantidadVenta > 1) {
        n.cantidadVenta = parseInt(n.cantidadVenta) - 1
      } else if (n.cantidadVenta === 1) {
        this.$store.productosVenta.splice(i, 1)
      }
    },

    deleteProductosVenta (p, i) {
      if (this.pendingSale || this.cambiandoCanal || this.saleDialog) return
      if (p.combo_grupo) { this.quitarCombo(p.combo_grupo); return }
      this.$store.productosVenta.splice(i, 1)
      p.cantidadVenta = 0
      p.cantidadPedida = 0
    },

    async vaciarCanasta () {
      if (this.cambiandoCanal || this.pendingSale) return
      await this.$store.productosVenta.forEach(p => {
        p.cantidadVenta = 0
        p.cantidadPedida = 0
      })
      this.$store.productosVenta = []
      if (this.canalVenta === 'trae') {
        this.$store.canalVenta = 'sucursal'
        this.productsGet()
      }
    },

    cambiarPorPagina () {
      this.current_page = 1
      this.productsGet()
    },
    // Venta hecha en otra caja: descuenta lo vendido de la lista visible. Solo
    // misma agencia (el stock es por sucursal) y no la venta de esta pestaña,
    // que ya se corrigió en saleInsert.
    handleStockActualizado (e) {
      const { agencia_id: agencia, origen, productos } = e.detail || {}
      if (origen === ORIGEN_VENTA || !Array.isArray(productos)) return
      if (String(agencia) !== String(this.agencia_id)) return
      productos.forEach(v => {
        const enGrid = this.products.find(p => p.id === v.id)
        if (!enGrid) return
        const cantidad = Number(v.cantidad) || 0
        // cantidad puede incluir la reserva de la canasta de esta caja: se
        // descuenta de ambos para mantener esa diferencia
        enGrid.cantidadReal = Math.max(0, Number(enGrid.cantidadReal) - cantidad)
        enGrid.cantidad = Math.max(0, Number(enGrid.cantidad) - cantidad)
      })
    },
    // Búsqueda o filtro nuevo: vuelve a la página 1 y evita consultar con 1-2 letras
    buscarProductos () {
      if (this.buscarMuyCorto) return
      this.current_page = 1
      this.productsGet()
    },
    // Botón "Actualizar": ignora la caché y trae el stock actual
    actualizarProductos () {
      productosCache.clear()
      this.productsGet()
    },
    productsGet () {
      // Como objeto: al limpiar el buscador search queda en null y en la URL
      // viajaba como el texto "null"
      const params = {
        page: this.current_page,
        paginate: this.per_page,
        search: (this.search || '').trim(),
        order: this.order,
        category: this.category,
        agencia: this.agencia_id,
        subcategory: this.subcategoria,
        canal_venta: this.canalVenta
      }
      const clave = JSON.stringify(params)

      // Una respuesta que llega tarde no debe pisar la búsqueda más reciente
      if (this.productosAbort) this.productosAbort.abort()
      this.productosAbort = null

      const enCache = this.canalVenta === 'trae' ? null : productosCacheGet(clave)
      if (enCache) {
        this.mostrarProductos(enCache)
        return
      }

      const controller = new AbortController()
      const userId = this.$store.user?.id
      const sessionToken = localStorage.getItem('tokenSantidad')
      this.productosAbort = controller
      this.loading = true
      this.products = []
      this.$axios.get('productsSale', { params, signal: controller.signal }).then(res => {
        if (this.productosAbort !== controller || this.ventaDesmontada || localStorage.getItem('tokenSantidad') !== sessionToken ||
          (userId != null && this.$store.user?.id !== userId) || params.canal_venta !== this.canalVenta || String(params.agencia) !== String(this.agencia_id)) return
        if (params.canal_venta !== 'trae') productosCacheSet(clave, res.data)
        this.mostrarProductos(res.data)
      }).catch(err => {
        if (err?.code === 'ERR_CANCELED' || this.productosAbort !== controller || this.ventaDesmontada) return
        this.loading = false
        console.log(err)
      }).finally(() => {
        if (this.productosAbort === controller) this.productosAbort = null
      })
    },
    mostrarProductos (data) {
      // Copia: los productos se modifican en pantalla (cantidades, carrito) y
      // la caché debe quedar tal como la devolvió el servidor
      data = JSON.parse(JSON.stringify(data))
      this.loading = false
      this.products = []
      this.totalProducts = data.products.total
      this.last_page = data.products.last_page
      this.current_page = data.products.current_page
      this.costoTotalProducts = parseFloat(data.costoTotal).toFixed(1)
      data.products.data.forEach(p => {
        p.cantidadPedida = 0
        p.cantidadReal = p.cantidad // ✅ Guardar stock real
        p.porcentaje = Number(p.porcentajeEfectivo ?? p.porcentaje ?? 0)
        p.precio = p.precio ? formatMoney(p.precio) : p.precio
        const precioVenta = p.precioVenta ?? (p.porcentaje
          ? this.$filters.precioRebajaVenta(p.precio, p.porcentaje)
          : p.precio)
        p.precioVenta = precioVenta != null ? formatMoney(precioVenta) : precioVenta
        p.cantidadAlmacen = p.cantidadAlmacen || 0
        this.products.push(p)
      })
    },
    cargarPedidoOnline () {
      if (this.canalVenta === 'trae' || this.cambiandoCanal || this.$store.productosVenta.some(p => p.combo_grupo)) return
      this.$q.dialog({
        title: 'Pedido Online',
        message: 'Ingrese el número de pedido',
        prompt: {
          model: '',
          type: 'text',
          isValid: val => !!(val && String(val).trim().length > 0)
        },
        cancel: true,
        persistent: true
      }).onOk(val => {
        const raw = String(val || '').trim()
        // 👇 Si son solo dígitos, construye el formato que tu API espera.
        const numero = /^\d+$/.test(raw) ? `PEDIDOWEB_Nº${raw}` : raw
        this.importarPedidoDesdeApi(numero)
      })
    },

    async importarPedidoDesdeApi (orderNumber) {
      if (this.pendingSale || this.canalVenta === 'trae' || this.cambiandoCanal) return
      if (this.loadingPedidoOnline) return
      try {
        this.loadingPedidoOnline = true

        const encoded = encodeURIComponent(orderNumber)
        // ⚠️ Ajusta la ruta si tu backend usa otra
        const { data: order } = await this.$axios.get(`orders/${encoded}`)

        if (!order || !Array.isArray(order.items) || order.items.length === 0) {
          this.$alert.error('Ese pedido no tiene ítems o no existe.')
          return
        }
        orderNumber = order.order_number
        if (this.$store.productosVenta.some(p => p.online_order_number === orderNumber)) {
          this.$alert.error('Este pedido ya está en la canasta. Modifique sus cantidades allí.')
          return
        }
        const staged = []

        // Validate current online prices before importing, rather than using physical catalog prices.
        const { data: verification } = await this.$axios.post('verificar-stock-venta', {
          agencia_id: this.agencia_id,
          productos: order.items.map(it => ({
            id: it.product_id,
            cantidadVenta: Number(it.quantity ?? it.cantidad ?? 0),
            online_order_number: orderNumber
          }))
        })
        const onlinePrices = new Map((verification.precios || []).map(p => [Number(p.id), p]))

        // Para cada item del pedido: solo usamos product_id y quantity
        for (const it of order.items) {
          const cantidad = Number(it.quantity ?? it.cantidad ?? 0)
          const productId = it.product_id ?? it.id ?? it.productId

          if (!productId || !Number.isInteger(cantidad) || cantidad <= 0) throw new Error('El pedido contiene cantidades inválidas.')

          const base = await this.obtenerProductoCanonico(productId)
          if (!base) {
            throw new Error(`No se pudo cargar el producto ID ${productId}.`)
          }

          const existing = this.$store.productosVenta.find(p => Number(p.id) === Number(productId))
          if (existing && existing.online_order_number !== orderNumber) {
            this.$alert.error('Retire este producto de la canasta antes de importar un pedido de otro origen.')
            return
          }
          base.online_order_number = orderNumber
          base.online_order_source = order.source
          const onlinePrice = onlinePrices.get(Number(productId))
          if (!onlinePrice) throw new Error('No se pudo verificar el precio online del producto.')
          base.precio = formatMoney(onlinePrice.precio)
          base.precioVenta = formatMoney(onlinePrice.precioVenta)
          base.porcentajeEfectivo = Number(onlinePrice.porcentajeEfectivo ?? 0)
          base.porcentaje = base.porcentajeEfectivo
          base.promocion = onlinePrice.promocion
          base.promocion_id = onlinePrice.promocion_id
          if (cantidad > Number(base.cantidadReal)) throw new Error(`Stock insuficiente para ${base.nombre}.`)
          base.cantidadVenta = cantidad
          base.cantidadPedida = cantidad
          base.cantidad = Number(base.cantidadReal) - cantidad
          staged.push(base)
        }

        // Commit once: failures above leave the original basket untouched.
        this.$store.productosVenta.push(...staged)

        this.$alert.success(`Pedido ${orderNumber} importado a la canasta.`)
      } catch (e) {
        console.error(e)
        this.$alert.error(e?.response?.data?.message || e.message || 'No se pudo recuperar el pedido.')
      } finally {
        this.loadingPedidoOnline = false
      }
    },

    async obtenerProductoCanonico (id) {
      // 1) ¿Ya está cargado en tu grid?
      const enGrid = this.products.find(p => p.id === id)
      if (enGrid) {
        // Online pricing and lot selection belong only to this basket, never to the grid.
        const copy = JSON.parse(JSON.stringify(enGrid))
        if (!Array.isArray(copy.buys)) copy.buys = []
        if (typeof copy.cantidadReal !== 'number') copy.cantidadReal = Number(copy.cantidad ?? 0)
        return copy
      }

      // 2) Si no está en el grid, pedir al backend
      try {
        // ⚠️ Ajusta la ruta si tu API usa otra
        const { data } = await this.$axios.get(`products/${id}`)
        const raw = data?.product || data
        if (!raw) return null

        // Normaliza campos mínimos para que clickAddSale funcione igual que con el grid
        const base = {
          ...raw,
          precio: raw.precio ? formatMoney(raw.precio) : raw.precio,
          // stock para las validaciones de clickAddSale
          cantidadReal: Number(raw.cantidadReal ?? raw.cantidad ?? raw.stock ?? 0),
          // El backend entrega el precio unitario oficial ya redondeado.
          precioVenta: raw.precioVenta ?? (raw.precio ? roundCurrency(raw.precio) : 0),
          porcentajeEfectivo: Number(raw.porcentajeEfectivo ?? raw.porcentaje ?? 0),
          porcentaje: Number(raw.porcentajeEfectivo ?? raw.porcentaje ?? 0),
          cantidadVenta: 0,
          cantidadPedida: 0,
          buys: Array.isArray(raw.buys) ? raw.buys : []
        }
        return base
      } catch (e) {
        console.error('No se pudo obtener el producto', id, e)
        return null
      }
    },

    agregarComoClicks (producto, cantidad) {
      // Reutiliza TODA tu lógica de clickAddSale (descuento, stock, etc.)
      for (let i = 0; i < cantidad; i++) {
        this.clickAddSale(producto)
      }
    },

    // ===== PANTALLA CLIENTE =====
    toggleClientDisplay () {
      if (this.clientDisplayVisible) {
        this.closeClientDisplay()
        return
      }

      this.openClientDisplay()
    },

    async openClientDisplay () {
      if (!normalizarCaja(this.caja_numero)) {
        this.abrirConfigTerminal(true)
        return
      }

      this.clientDisplayVisible = true
      this.syncClientDisplay(true)
    },

    syncClientDisplay (show = false) {
      const payload = {
        numeroDocumento: this.client?.numeroDocumento || '',
        complemento: this.client?.complemento || '',
        nombreRazonSocial: this.client?.nombreRazonSocial || '',
        email: this.client?.email || '',
        tipoDocumento: this.document?.descripcion || this.document?.label || '',
        visible: show,
        agencia_id: this.agencia_id,
        caja: this.caja_numero
      }

      // Notificar por Sockets para la aplicación de PC
      this.notifySocket('clienteDisplayData', payload)
    },

    // Evita mandar un notify por cada tecla presionada: espera 350ms de inactividad
    syncClientDisplayDebounced () {
      if (!this.clientDisplayVisible) return
      clearTimeout(this._clientSyncDebounce)
      this._clientSyncDebounce = setTimeout(() => {
        this.syncClientDisplay(true)
      }, 350)
    },

    clearClientDisplayData () {
      clearTimeout(this._clientSyncDebounce)
      this.clientDisplayVisible = false
      const payload = {
        numeroDocumento: '',
        complemento: '',
        nombreRazonSocial: '',
        email: '',
        tipoDocumento: '',
        visible: false,
        agencia_id: this.agencia_id,
        caja: this.caja_numero
      }
      this.notifySocket('clienteDisplayData', payload)
    },

    closeClientDisplay () {
      if (this.clientDisplayVisible) {
        this.clearClientDisplayData()
        this.notifySocket('clienteDisplayClose', {
          agencia_id: this.agencia_id,
          caja: this.caja_numero
        })
      }
    },

    notifySocket (event, data) {
      if (EVENTOS_PANTALLA_CLIENTE.has(event) && !normalizarCaja(this.caja_numero)) {
        console.warn(`No se envió ${event}: esta computadora no tiene una caja configurada.`)
        return
      }

      // const socketUrl = 'http://' + window.location.hostname + ':3000'
      // env VITE_API_SOCKET
      const socketUrl = import.meta.env.VITE_API_SOCKET || 'http://localhost:3000'
      fetch(`${socketUrl}/notify`, {
        method: 'POST',
        headers: {
          'Content-Type': 'application/json'
        },
        body: JSON.stringify({ event, data })
      }).catch(err => console.warn('Could not notify socket server:', err))
    },

    verImagenCompleta (e, product) {
      if (e) {
        if (typeof e.stopPropagation === 'function') e.stopPropagation()
        if (typeof e.preventDefault === 'function') e.preventDefault()
        if (e.cancelBubble !== undefined) e.cancelBubble = true
      }
      this.productoImagenSeleccionado = product
      this.resetZoom()
      this.dialogImagenCompleta = true
    },

    resetZoom () {
      this.zoomScale = 1
      this.panX = 0
      this.panY = 0
      this.isDragging = false
    },

    zoomIn () {
      this.zoomScale = Math.min(4, Math.round((this.zoomScale + 0.25) * 100) / 100)
    },

    zoomOut () {
      this.zoomScale = Math.max(0.6, Math.round((this.zoomScale - 0.25) * 100) / 100)
      if (this.zoomScale <= 1) {
        this.panX = 0
        this.panY = 0
      }
    },

    onWheelZoom (e) {
      const delta = e.deltaY < 0 ? 0.2 : -0.2
      const newScale = Math.min(4, Math.max(0.6, Math.round((this.zoomScale + delta) * 100) / 100))
      this.zoomScale = newScale
      if (this.zoomScale <= 1) {
        this.panX = 0
        this.panY = 0
      }
    },

    toggleDblClickZoom () {
      if (this.zoomScale > 1.2) {
        this.resetZoom()
      } else {
        this.zoomScale = 2.2
      }
    },

    startDrag (e) {
      if (this.zoomScale <= 1) return
      this.isDragging = true
      this.dragStartX = e.clientX - this.panX
      this.dragStartY = e.clientY - this.panY
    },

    onDrag (e) {
      if (!this.isDragging) return
      this.panX = e.clientX - this.dragStartX
      this.panY = e.clientY - this.dragStartY
    },

    stopDrag () {
      this.isDragging = false
    }

  }
}
</script>

<style scoped>
.qr-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; }
.qr-actions :deep(.q-btn) { border-radius: 9px; min-height: 38px; padding: 6px 12px; }
.qr-actions :deep(.q-icon) { font-size: 19px; }
@media (max-width: 599px) {
  .qr-actions :deep(.q-btn:first-child) { width: 100%; }
  .qr-actions :deep(.q-btn:not(:first-child)) { flex: 1 1 auto; }
}
.sale-toolbar-column { padding: 0 0 6px 10px; }
.sale-toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-end; gap: 6px; min-height: 44px; }
.sale-toolbar :deep(.q-btn) { min-height: 36px; border-radius: 10px; font-size: 12px; font-weight: 600; letter-spacing: 0; }
.sale-toolbar :deep(.q-icon.on-left) { font-size: 19px; margin-right: 6px; }
.sale-refresh { width: 36px; min-width: 36px; color: #7b8596; background: #fff; border: 1px solid #e3e7ee; }
.sale-refresh :deep(.q-icon) { font-size: 20px; }
.sale-online { color: #2f6965; background: #edf6f4; padding: 0 12px; }
.sale-action-divider { width: 1px; height: 24px; margin: 0 2px; background: #dfe4ec; }
.trae-actions { display: flex; align-items: center; gap: 5px; padding: 4px; border: 1px solid #e7e0f1; border-radius: 14px; background: #f5f2fa; }
.sale-trae-toggle { color: #665b7c; padding: 0 10px; }
.sale-trae-toggle.is-active { background: #e7ddfa; color: #6937b4; }
@media (max-width: 599px) {
  .sale-toolbar-column { padding: 6px 0; }
  .sale-toolbar { display: grid; grid-template-columns: 36px minmax(0, 1fr); gap: 8px; }
  .sale-online { justify-self: stretch; }
  .sale-action-divider { display: none; }
  .trae-actions { grid-column: 1 / -1; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
  .trae-actions :deep(.sale-combo-control), .trae-actions :deep(.combo-trigger) { width: 100%; }
}
.sale-fields-locked { pointer-events: none; opacity: .7; }
.online-ticket-list { padding: 10px 12px 0; display: grid; gap: 6px; }
.online-ticket { display: flex; align-items: center; gap: 9px; padding: 10px 12px; border: 1px solid #bce3ed; border-radius: 12px; background: #eff9fc; color: #12627a; }
.online-ticket strong { display: block; font-size: 11px; letter-spacing: .035em; }
.online-ticket span { display: block; font-size: 12px; margin-top: 2px; }
.cart-discount-badge { background: #fff0f6; color: #a52665; border: 1px solid #f2cfe0; border-radius: 8px; font-size: 10px; padding: 4px 6px; margin: 3px 0 6px; }
.product-sale-price-card__metric--saving,
.product-sale-price-card__metric--saving small {
  color: #c62828;
}

.cursor-not-allowed {
  cursor: not-allowed;
}

.sale-summary-card {
  overflow: hidden;
  border: 1px solid #dfe5f1;
  border-radius: 18px;
  background: #fff;
  box-shadow: 0 10px 28px rgba(34, 51, 84, 0.12);
}

.sale-summary-total {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  padding: 16px;
  color: #fff;
  background: linear-gradient(135deg, #273c75 0%, #4c5fd7 58%, #667eea 100%);
}

.sale-summary-total__identity,
.sale-summary-label {
  display: flex;
  align-items: center;
}

.sale-summary-total__identity {
  gap: 11px;
  min-width: 0;
}

.sale-summary-icon {
  display: grid;
  flex: 0 0 42px;
  width: 42px;
  height: 42px;
  place-items: center;
  border: 1px solid rgba(255, 255, 255, 0.25);
  border-radius: 13px;
  background: rgba(255, 255, 255, 0.14);
}

.sale-summary-eyebrow {
  margin-bottom: 2px;
  font-size: 9px;
  font-weight: 700;
  letter-spacing: 0.16em;
  opacity: 0.76;
}

.sale-summary-title {
  font-size: 14px;
  font-weight: 800;
  line-height: 1.15;
  letter-spacing: 0.025em;
}

.sale-summary-amount {
  display: flex;
  align-items: baseline;
  gap: 5px;
  white-space: nowrap;
  font-size: 29px;
  font-weight: 800;
  line-height: 1;
  letter-spacing: -0.035em;
  font-variant-numeric: tabular-nums;
}

.sale-summary-currency {
  font-size: 13px;
  font-weight: 700;
  letter-spacing: 0;
  opacity: 0.78;
}

.sale-summary-details {
  padding: 11px 14px 13px;
}

.sale-summary-details__title {
  padding: 2px 2px 7px;
  color: #8a94a6;
  font-size: 10px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.sale-summary-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  min-height: 37px;
  padding: 7px 2px;
  border-bottom: 1px solid #edf0f5;
}

.sale-summary-label {
  gap: 8px;
  min-width: 0;
  color: #687386;
  font-size: 12px;
  line-height: 1.25;
}

.sale-summary-label > .q-icon:first-child {
  flex: 0 0 auto;
  color: #6b78c8;
  font-size: 17px;
}

.sale-summary-info {
  flex: 0 0 auto;
  color: #a3aabc;
  cursor: help;
}

.sale-summary-value {
  flex: 0 0 auto;
  color: #273247;
  font-size: 13px;
  font-weight: 700;
  white-space: nowrap;
  font-variant-numeric: tabular-nums;
}

.sale-summary-value--discount {
  color: #15965a;
}

.sale-confirm-button {
  min-height: 42px;
  border-radius: 12px;
  font-weight: 700;
  letter-spacing: 0.01em;
}

@media (max-width: 420px) {
  .sale-summary-total {
    align-items: flex-start;
    flex-direction: column;
  }

  .sale-summary-amount {
    align-self: flex-end;
  }
}

.terminal-config-trigger {
  position: fixed;
  right: 4px;
  bottom: 4px;
  z-index: 2100;
  opacity: 0.14;
  transition: opacity 0.2s ease;
}

.terminal-config-trigger:hover,
.terminal-config-trigger:focus-visible {
  opacity: 0.8;
}

.client-display-button {
  transition: transform 0.2s ease, box-shadow 0.2s ease;
}

.client-display-button--active {
  box-shadow: 0 3px 10px rgba(33, 186, 69, 0.32);
  transform: translateY(-1px);
}

.client-display-live-badge {
  width: 9px;
  height: 9px;
  min-width: 9px;
  padding: 0;
  box-shadow: 0 0 0 0 rgba(139, 195, 74, 0.7);
  animation: client-display-pulse 1.5s infinite;
}

@keyframes client-display-pulse {
  0% {
    box-shadow: 0 0 0 0 rgba(139, 195, 74, 0.7);
  }
  70% {
    box-shadow: 0 0 0 7px rgba(139, 195, 74, 0);
  }
  100% {
    box-shadow: 0 0 0 0 rgba(139, 195, 74, 0);
  }
}
</style>
