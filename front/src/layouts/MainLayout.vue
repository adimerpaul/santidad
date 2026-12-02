<template>
  <q-layout view="lHh Lpr lFf" class="bg-grey-2">
    <q-header class="bg-blue-grey-10 text-grey-2">
      <q-toolbar class="q-px-sm q-py-xs header-toolbar">
        <q-btn
          flat
          dense
          round
          icon="menu"
          aria-label="Menu"
          @click="leftDrawerOpen = !leftDrawerOpen"
        />

        <q-toolbar-title class="q-ml-sm">
          <div class="row items-center no-wrap q-col-gutter-sm">
            <div class="col-auto">
              <q-avatar size="38px" color="blue-grey-8" text-color="white" icon="local_pharmacy" />
            </div>
            <div class="col">
              <div class="row items-center no-wrap toolbar-user-row">
                <div class="text-weight-bold text-body2 ellipsis toolbar-user-name">
                  {{ $store.user.name || 'Panel administrativo' }}
                </div>
                <div
                  class="header-terminal-badge q-ml-sm"
                  :class="{ 'header-terminal-badge--unset': !terminalCajaNumero }"
                >
                  <q-icon
                    :name="terminalCajaNumero ? 'point_of_sale' : 'warning_amber'"
                    size="13px"
                  />
                  <span>{{ terminalCajaNumero ? `Caja ${terminalCajaNumero}` : 'Sin caja' }}</span>
                  <q-tooltip>
                    {{ terminalCajaNumero
                      ? `Caja física asignada a esta computadora: ${terminalCajaNumero}`
                      : 'Esta computadora todavía no tiene una caja asignada' }}
                  </q-tooltip>
                </div>
              </div>
              <div class="row items-center q-gutter-xs">
                <q-chip
                  v-if="$store.user.agencia"
                  dense
                  square
                  size="11px"
                  color="blue-grey-7"
                  text-color="white"
                  icon="apartment"
                >
                  {{ $store.user.agencia.nombre }}
                </q-chip>
                <span class="text-caption text-grey-5">v{{ $version }}</span>
              </div>
            </div>
          </div>
        </q-toolbar-title>

        <promotion-notice
          v-if="$store.isLoggedIn && $store.user.id"
          :key="$store.user.id"
          :agencia-id="Number($store.user.agencia_id) || null"
        />

        <!-- Estado de Caja Dinámico y Animado -->
        <q-btn
          v-if="cajaStatus && String($store.user?.id) !== '1'"
          flat
          dense
          no-caps
          :color="cajaStatus === 'ABIERTO' ? 'green-4' : 'red-4'"
          class="q-mr-sm rounded-borders q-px-sm"
          style="border: 1px solid rgba(255,255,255,0.15);"
          @click="clickEstadoCaja"
        >
          <div class="row items-center no-wrap">
            <q-icon :name="cajaStatus === 'ABIERTO' ? 'point_of_sale' : 'lock'" size="16px" class="q-mr-xs" />
            <span class="text-caption text-weight-bold" style="font-size: 11px;">
              {{ cajaStatus === 'ABIERTO' ? 'Caja Abierta' : 'Caja Cerrada' }}
            </span>
            <span v-if="cajaStatus === 'ABIERTO'" class="pulse-indicator q-ml-xs"></span>
          </div>
          <q-tooltip>
            {{ cajaStatus === 'ABIERTO' ? 'Turno activo. Clic para Cerrar Caja.' : 'Sin turno activo. Clic para Aperturar Caja.' }}
          </q-tooltip>
        </q-btn>

        <!-- Acceso directo y alerta en vivo de Atención al Cliente -->
        <q-btn
          flat
          dense
          no-caps
          class="support-top-btn q-mr-xs"
          :class="{ 'support-top-btn--alert': supportAttentionCount > 0, 'support-top-btn--new': supportNewCount > 0 }"
          @click="$router.push('/atencion-cliente')"
        >
          <q-icon :name="supportAttentionCount > 0 ? 'mark_unread_chat_alt' : 'forum'" size="19px" />
          <span v-if="supportAttentionCount > 0" class="support-top-count">{{ supportAttentionCount }}</span>
          <q-tooltip>
            {{ supportAttentionCount > 0
              ? `${supportAttentionCount} chat(s) esperando atención humana · Clic para abrir`
              : 'Atención al cliente · Sin mensajes pendientes' }}
          </q-tooltip>
        </q-btn>

        <q-btn flat dense round icon="notifications_none" color="grey-3">
          <q-badge v-if="conteoNoLeidas > 0" color="red" floating>
            {{ conteoNoLeidas }}
          </q-badge>

          <q-menu ref="menuNotificaciones" @show="getNotificacionesEnviadas(1)">
            <q-list style="min-width: 340px; max-width: 340px">
              <q-item-label header class="q-pa-sm bg-grey-1">
                <q-btn-toggle
                  v-model="tabNotificaciones"
                  spread
                  no-caps
                  dense
                  toggle-color="primary"
                  color="white"
                  text-color="grey-8"
                  :options="[
                    { label: 'Recibidas', value: 'recibidas' },
                    { label: 'Enviadas', value: 'enviadas' }
                  ]"
                />
              </q-item-label>
              <q-separator />

              <div v-if="tabNotificaciones === 'recibidas'">
                <div v-if="notificaciones.length > 0">
                  <q-item
                    v-for="(notif, i) in notificaciones"
                    :key="'in-' + i"
                    clickable
                    v-ripple
                    class="q-py-sm"
                    @click="abrirNotificacion(notif, 'recibida')"
                  >
                    <q-item-section avatar style="min-width: 20px; padding-right: 10px;">
                      <q-icon name="circle" :color="!notif.leida ? 'green' : 'grey-3'" size="10px" />
                    </q-item-section>
                    <q-item-section>
                      <div style="font-size: 13px; line-height: 1.3;">{{ notif.mensaje }}</div>
                      <div class="text-caption text-grey-6">{{ formatDate(notif.created_at) }}</div>
                    </q-item-section>
                  </q-item>
                </div>
                <div v-else class="q-pa-md text-center text-grey">Sin notificaciones recibidas</div>
                <div class="row justify-between q-pa-sm bg-grey-1">
                  <q-btn flat dense size="sm" icon="chevron_left" :disable="pagination.current_page <= 1" @click.stop="cambiarPagina(pagination.current_page - 1)" />
                  <span class="text-caption q-pt-xs">Pág {{ pagination.current_page }}</span>
                  <q-btn flat dense size="sm" icon="chevron_right" :disable="pagination.current_page >= pagination.last_page" @click.stop="cambiarPagina(pagination.current_page + 1)" />
                </div>
              </div>

              <div v-else>
                <div v-if="notificacionesEnviadas.length > 0">
                  <q-item
                    v-for="(notif, i) in notificacionesEnviadas"
                    :key="'out-' + i"
                    clickable
                    v-ripple
                    class="q-py-sm"
                    @click="abrirNotificacion(notif, 'enviada')"
                  >
                    <q-item-section avatar style="min-width: 20px; padding-right: 10px;">
                      <q-icon name="north_east" color="blue-grey" size="16px" />
                    </q-item-section>
                    <q-item-section>
                      <div style="font-size: 13px; line-height: 1.3;">
                        <span class="text-grey-7">Para: </span>
                        <b>{{ notif.agencia ? notif.agencia.nombre : 'Destino desconocido' }}</b>
                      </div>
                      <div class="text-caption text-grey-6">{{ formatDate(notif.created_at) }}</div>
                    </q-item-section>
                  </q-item>
                </div>
                <div v-else class="q-pa-md text-center text-grey">No has enviado nada aún</div>

                <div class="row justify-between q-pa-sm bg-grey-1">
                  <q-btn flat dense size="sm" icon="chevron_left" :disable="paginationEnviadas.current_page <= 1" @click.stop="getNotificacionesEnviadas(paginationEnviadas.current_page - 1)" />
                  <span class="text-caption q-pt-xs">Pág {{ paginationEnviadas.current_page }}</span>
                  <q-btn flat dense size="sm" icon="chevron_right" :disable="paginationEnviadas.current_page >= paginationEnviadas.last_page" @click.stop="getNotificacionesEnviadas(paginationEnviadas.current_page + 1)" />
                </div>
              </div>
            </q-list>
          </q-menu>
        </q-btn>

        <q-btn flat dense round icon="logout" color="red-5" @click="logout" />
      </q-toolbar>
    </q-header>

    <q-drawer
      v-model="leftDrawerOpen"
      show-if-above
      :width="260"
      :breakpoint="500"
      class="drawer-shell text-white"
    >
      <div class="drawer-content">
        <div class="drawer-profile">
          <div class="drawer-profile__avatar">
            <q-icon name="medication" size="22px" />
          </div>
          <div class="drawer-profile__info">
            <div class="drawer-profile__name">{{ $store.user.name || 'Usuario' }}</div>
            <div class="drawer-profile__sub">{{ $store.user.agencia ? $store.user.agencia.nombre : 'Santidad Divina' }}</div>
          </div>
        </div>

        <div class="drawer-section-label">Navegación</div>

        <q-list dense class="drawer-list">
          <template v-for="section in menuSections" :key="section.title">
            <q-expansion-item
              dense
              dense-toggle
              expand-separator
              default-opened
              :icon="section.icon"
              :label="section.title"
              :header-class="sectionIsActive(section) ? 'drawer-group drawer-group--active' : 'drawer-group'"
            >
              <q-list dense class="q-pl-sm q-py-xs">
                <q-item
                  v-for="item in section.items"
                  :key="item.to"
                  clickable
                  :to="item.to"
                  exact
                  class="drawer-link"
                  :active="linkIsActive(item)"
                  active-class="drawer-link--active"
                >
                  <q-item-section avatar class="drawer-link__avatar">
                    <q-icon
                      :name="item.icon"
                      size="18px"
                      :class="linkIsActive(item) ? 'text-white' : 'text-blue-grey-2'"
                    />
                  </q-item-section>
                  <q-item-section>
                    <q-item-label class="drawer-link__label" :class="linkIsActive(item) ? 'text-white text-weight-bold' : 'text-blue-grey-1'">
                      {{ item.label }}
                    </q-item-label>
                  </q-item-section>
                  <q-item-section v-if="item.to === '/atencion-cliente' && supportAttentionCount > 0" side class="q-pl-xs">
                    <span class="drawer-support-badge" :class="supportNewCount > 0 ? 'drawer-support-badge--new' : 'drawer-support-badge--awaiting'">
                      <span class="drawer-support-dot" />
                      {{ supportAttentionCount }}
                    </span>
                  </q-item-section>
                </q-item>
              </q-list>
            </q-expansion-item>
          </template>
        </q-list>

        <q-item clickable class="drawer-logout" @click="logout">
          <q-item-section avatar>
            <q-icon name="exit_to_app" size="20px" />
          </q-item-section>
          <q-item-section>
            <q-item-label class="drawer-link__label">Salir</q-item-label>
          </q-item-section>
        </q-item>
      </div>
    </q-drawer>

    <q-page-container>
      <router-view />
    </q-page-container>

    <!-- Diálogo de Cierre de Caja -->
    <q-dialog v-model="dialogCierreCaja" persistent @hide="resetCierreDialog">
      <q-card style="min-width: 360px; max-width: 450px; border-radius: 12px;">
        <q-card-section class="row items-center q-pb-none">
          <div class="text-subtitle1 text-bold text-primary">
            <q-icon name="point_of_sale" size="24px" class="q-mr-xs"/>
            Cierre de Caja (Turno)
          </div>
          <q-space/>
          <q-btn icon="close" flat round dense v-close-popup />
        </q-card-section>

        <q-card-section class="q-pt-md">
          <div class="bg-blue-grey-1 rounded-borders q-pa-sm q-mb-md">
            <div class="row q-col-gutter-xs text-caption">
              <div class="col-6"><b>Sucursal:</b> {{ infoCierre.agencia_nombre }}</div>
              <div class="col-6"><b>Responsable:</b> {{ infoCierre.responsable }}</div>
              <div class="col-12"><b>Inicio de Turno (Apertura):</b> {{ formatDate(infoCierre.fecha_apertura) }}</div>
              <div class="col-12"><b>Fecha/Hora del Cierre:</b> {{ formatDate(infoCierre.fecha_cierre) }}</div>
            </div>
          </div>

          <q-form @submit.prevent="guardarCierreCaja">
            <!-- Solo visible para Admin -->
            <div v-if="isAdmin && infoCierre" class="q-mb-md q-pa-sm bg-orange-1 border-orange text-orange-9 rounded-borders" style="border: 1px solid #ffe0b2;">
              <div class="text-bold text-subtitle2 q-mb-xs"><q-icon name="lock" class="q-mr-xs"/>Monto Calculado por Sistema</div>
              <div class="row text-caption">
                <div class="col-6">💻 Sistema Efectivo:</div>
                <div class="col-6 text-bold text-right">{{ infoCierre.monto_sistema_efectivo }} Bs</div>
                <div class="col-6">📱 Sistema Digital (QR/Otros):</div>
                <div class="col-6 text-bold text-right">{{ infoCierre.monto_sistema_digital }} Bs</div>
                <div class="col-12 q-my-xs"><q-separator color="orange-3"/></div>
                <div class="col-6 text-subtitle2">Total Ventas:</div>
                <div class="col-6 text-bold text-subtitle2 text-right">{{ infoCierre.monto_sistema_total }} Bs</div>
              </div>
            </div>

            <!-- Input Monto Físico en caja -->
            <q-input
              v-model.number="formCierre.monto_fisico"
              outlined
              label="Efectivo Físico en Caja (Bs.) *"
              type="number"
              step="0.01"
              required
              class="q-mb-sm"
              prefix="Bs."
              :rules="[val => val !== null && val >= 0 || 'El monto físico debe ser mayor o igual a 0']"
            />

            <!-- Observaciones -->
            <q-input
              v-model="formCierre.observaciones"
              outlined
              type="textarea"
              label="Observaciones / Novedades"
              rows="3"
              class="q-mb-sm"
            />

            <div class="text-caption text-red text-center q-mb-sm">
              <q-icon name="warning" class="q-mr-xs"/>
              Al guardar el cierre de caja, se cerrará tu sesión automáticamente.
            </div>

            <div class="row justify-end q-mt-md">
              <q-btn flat label="Cancelar" color="grey" v-close-popup no-caps />
              <q-btn unelevated label="Confirmar y Cerrar Caja" color="primary" type="submit" no-caps :loading="loadingCierre" class="q-ml-sm" />
            </div>
          </q-form>
        </q-card-section>
      </q-card>
    </q-dialog>

    <!-- Diálogo de Apertura de Caja (Iniciar Turno) -->
    <q-dialog v-model="dialogAperturaCaja" :persistent="!isAdmin">
      <q-card style="min-width: 360px; max-width: 450px; border-radius: 12px;">
        <q-card-section class="row items-center q-pb-none">
          <div class="text-subtitle1 text-bold text-primary">
            <q-icon name="meeting_room" size="24px" class="q-mr-xs"/>
            Apertura de Caja (Iniciar Turno)
          </div>
          <q-space/>
          <q-btn icon="close" flat round dense v-close-popup v-if="isAdmin" />
          <q-btn icon="logout" color="red-5" flat round dense @click="ejecutarLogout" v-if="!isAdmin">
            <q-tooltip>Salir / Cerrar Sesión</q-tooltip>
          </q-btn>
        </q-card-section>

        <q-card-section class="q-pt-md" v-if="infoApertura">
          <div class="bg-blue-grey-1 rounded-borders q-pa-sm q-mb-md">
            <div class="row q-col-gutter-xs text-caption">
              <div class="col-12"><b>Sucursal:</b> {{ infoApertura.agencia_nombre }}</div>
              <div class="col-12"><b>Responsable:</b> {{ infoApertura.responsable }}</div>
              <div class="col-12"><b>Fecha/Hora de Apertura:</b> {{ formatDate(infoApertura.fecha_apertura) }}</div>
            </div>
          </div>

          <q-form @submit.prevent="guardarAperturaCaja">
            <!-- Fecha/Hora de apertura no modificable (se toma la hora del sistema) -->
            <q-input
              v-model="formApertura.fecha_apertura"
              outlined
              dense
              type="datetime-local"
              label="Fecha/Hora de Apertura del Turno"
              class="q-mb-md"
              readonly
              disable
            />

            <!-- Observaciones -->
            <q-input
              v-model="formApertura.observaciones_apertura"
              outlined
              type="textarea"
              label="Observaciones de Apertura (opcional)"
              rows="3"
              class="q-mb-md"
            />

            <div class="text-caption text-grey-7 text-center q-mb-md">
              Para comenzar a realizar ventas y registrar movimientos, debes iniciar el turno de caja.
            </div>

            <div class="row justify-end q-mt-md">
              <q-btn unelevated label="Iniciar Turno y Aperturar Caja" color="green" type="submit" no-caps :loading="loadingApertura" class="full-width" />
            </div>
          </q-form>
        </q-card-section>
      </q-card>
    </q-dialog>

    <!-- Diálogo de Confirmar Cierre Pendiente (Arqueo Obligatorio Posterior) -->
    <q-dialog v-model="dialogConfirmarPendiente" persistent>
      <q-card style="min-width: 360px; max-width: 450px; border-radius: 12px;">
        <q-card-section class="row items-center q-pb-none">
          <div class="text-subtitle1 text-bold text-orange-9">
            <q-icon name="pending_actions" size="24px" class="q-mr-xs"/>
            Finalizar Cierre de Caja (Arqueo Pendiente)
          </div>
        </q-card-section>

        <q-card-section class="q-pt-md" v-if="infoPendiente">
          <div class="bg-orange-1 text-orange-9 rounded-borders q-pa-sm q-mb-md" style="border: 1px solid #ffe0b2;">
            <div class="row q-col-gutter-xs text-caption">
              <div class="col-12"><b>Sucursal:</b> {{ infoPendiente.agencia_nombre }}</div>
              <div class="col-12"><b>Responsable:</b> {{ infoPendiente.responsable }}</div>
              <div class="col-12"><b>Fecha de Apertura:</b> {{ formatDate(infoPendiente.fecha_apertura) }}</div>
            </div>
          </div>

          <div class="text-caption text-grey-8 q-mb-md">
            Tienes un turno de caja que fue cerrado rápidamente para relevo. Por favor, <b>ingresa el monto físico de dinero en efectivo</b> que arqueaste de ese turno para finalizarlo.
          </div>

          <q-form @submit.prevent="guardarCierrePendiente">
            <!-- Monto Físico -->
            <q-input
              v-model.number="formPendiente.monto_fisico"
              outlined
              dense
              type="number"
              step="0.01"
              min="0"
              label="Monto Físico en Efectivo (Bs) *"
              class="q-mb-md text-bold"
              required
              suffix="Bs"
            />

            <!-- Observaciones -->
            <q-input
              v-model="formPendiente.observaciones"
              outlined
              type="textarea"
              label="Observaciones del Arqueo (opcional)"
              rows="3"
              class="q-mb-md"
            />

            <div class="row justify-end q-mt-md">
              <q-btn unelevated label="Registrar Arqueo y Finalizar Turno" color="orange-9" type="submit" :loading="loadingPendiente" class="full-width text-bold" no-caps />
            </div>

            <div class="row justify-center q-mt-xs">
              <q-btn
                flat
                dense
                no-caps
                size="11px"
                color="grey-6"
                label="Posponer Arqueo e Iniciar Nuevo Turno"
                @click="posponerArqueo"
              />
            </div>
          </q-form>
        </q-card-section>
      </q-card>
    </q-dialog>

    <!-- Diálogo Moderno de Cierre de Sesión con Caja Activa -->
    <q-dialog v-model="dialogLogoutCaja" persistent>
      <q-card style="min-width: 380px; max-width: 440px; border-radius: 16px; overflow: hidden;">
        <!-- Header con gradiente -->
        <q-card-section class="text-white text-center q-py-md" style="background: linear-gradient(135deg, #1e88e5 0%, #1565c0 100%);">
          <q-icon name="point_of_sale" size="36px" class="q-mb-xs" />
          <div class="text-subtitle1 text-bold">Turno de Caja Activo</div>
          <div class="text-caption" style="opacity: 0.85;">Tienes un turno abierto en esta sucursal</div>
        </q-card-section>

        <q-card-section class="q-pa-md">
          <!-- Opción 1: Cierre Normal -->
          <div
            class="logout-option-card q-pa-sm q-mb-sm rounded-borders cursor-pointer"
            style="border: 2px solid #e8f5e9; background: #f1f8e9;"
            @click="dialogLogoutCaja = false; abrirModalCierreCaja()"
          >
            <div class="row items-center no-wrap">
              <q-avatar size="40px" color="green-6" text-color="white" icon="lock" class="q-mr-sm" />
              <div class="col">
                <div class="text-bold text-green-9" style="font-size: 13px;">Realizar Cierre Completo y Salir</div>
                <div class="text-caption text-grey-7">Contar efectivo ahora, registrar el monto e irte</div>
              </div>
              <q-chip dense square size="10px" color="green" text-color="white" class="q-ml-xs">Recomendado</q-chip>
            </div>
          </div>

          <!-- Opción 2: Cierre Rápido -->
          <div
            class="logout-option-card q-pa-sm q-mb-sm rounded-borders cursor-pointer"
            style="border: 2px solid #fff3e0; background: #fff8e1;"
            @click="dialogLogoutCaja = false; ejecutarCierreRapido()"
          >
            <div class="row items-center no-wrap">
              <q-avatar size="40px" color="orange-8" text-color="white" icon="flash_on" class="q-mr-sm" />
              <div class="col">
                <div class="text-bold text-orange-9" style="font-size: 13px;">Cierre Rápido para Relevo</div>
                <div class="text-caption text-grey-7">Liberar caja ahora, contar el efectivo después</div>
              </div>
            </div>
          </div>

          <!-- Opción 3: Solo cerrar sesión -->
          <div
            class="logout-option-card q-pa-sm q-mb-sm rounded-borders cursor-pointer"
            style="border: 2px solid #eceff1; background: #fafafa;"
            @click="dialogLogoutCaja = false; ejecutarLogout()"
          >
            <div class="row items-center no-wrap">
              <q-avatar size="40px" color="grey-5" text-color="white" icon="logout" class="q-mr-sm" />
              <div class="col">
                <div class="text-bold text-grey-8" style="font-size: 13px;">Solo Cerrar Sesión</div>
                <div class="text-caption text-grey-6">La caja seguirá abierta para este turno</div>
              </div>
            </div>
          </div>
        </q-card-section>

        <q-separator />
        <q-card-actions align="center" class="q-pa-sm">
          <q-btn flat no-caps label="Cancelar" color="grey-7" icon="arrow_back" v-close-popup />
        </q-card-actions>
      </q-card>
    </q-dialog>

    <div id="myElement" style="display: none;" />
  </q-layout>
</template>

<script>
import { io } from 'socket.io-client'
import { computed, markRaw } from 'vue'
import PromotionNotice from 'src/components/PromotionNotice.vue'
import {
  bindAudioUnlock,
  isSupportSoundMuted,
  playSupportChime,
  setSupportSoundMuted
} from 'src/features/customer-support/sound'

// Ventana mínima entre consultas de estado de caja. Acota el gasto pase lo que
// pase: aunque algo dispare la verificación en bucle, no sale más de una
// petición por ventana. Los cambios reales llegan por socket y usan force.
const CAJA_CHECK_MIN_INTERVAL = 5000
const TERMINAL_CAJA_STORAGE_KEY = 'caja_numero'

function obtenerCajaTerminal (value) {
  const caja = Number.parseInt(value, 10)
  return caja >= 1 && caja <= 4 ? caja : null
}

export default {
  name: 'MainLayout',
  components: { PromotionNotice },
  provide () {
    return {
      mainSocketManager: computed(() => this.socket?.io),
      supportLiveConnected: computed(() => this.supportLiveConnected),
      supportSoundMuted: computed(() => this.supportSoundMuted),
      toggleSupportSound: () => this.toggleSupportSound()
    }
  },
  data () {
    return {
      socket: null,
      supportSocket: null,
      supportLiveConnected: false,
      supportNewCount: 0,
      supportAwaitingCount: 0,
      supportAttentionCount: 0,
      supportSoundMuted: isSupportSoundMuted(),
      supportSeenTokens: null,
      supportSummaryTimer: null,
      supportSummaryRevision: 0,
      baseDocumentTitle: '',
      leftDrawerOpen: false,
      notificaciones: [],
      tabNotificaciones: 'recibidas',
      notificacionesEnviadas: [],
      paginationEnviadas: {
        current_page: 1,
        last_page: 1
      },
      conteoNoLeidas: 0,
      prevNotificacionesIds: new Set(),
      pagination: {
        current_page: 1,
        last_page: 1
      },
      notificacionActiva: null,
      prevNotificaciones: [],
      dialogCierreCaja: false,
      loadingCierre: false,
      infoCierre: {
        agencia_nombre: '',
        responsable: '',
        fecha_apertura: '',
        fecha_cierre: '',
        monto_sistema_efectivo: 0,
        monto_sistema_digital: 0,
        monto_sistema_total: 0
      },
      formCierre: {
        monto_fisico: 0,
        observaciones: ''
      },
      dialogAperturaCaja: false,
      cajaStatus: '',
      // Deduplicación de current-status: petición en vuelo, momento de la
      // última respuesta y si quedó un cambio real por revalidar.
      cajaCheckInFlight: null,
      cajaCheckLastAt: 0,
      cajaCheckPendiente: false,
      forceLogoutTimeout: null,
      loadingApertura: false,
      infoApertura: {
        agencia_nombre: '',
        responsable: '',
        fecha_apertura: ''
      },
      formApertura: {
        fecha_apertura: '',
        observaciones_apertura: ''
      },
      dialogConfirmarPendiente: false,
      loadingPendiente: false,
      infoPendiente: {
        id: null,
        agencia_nombre: '',
        responsable: '',
        fecha_apertura: ''
      },
      formPendiente: {
        monto_fisico: 0,
        observaciones: ''
      },
      dialogLogoutCaja: false,
      terminalCajaNumero: obtenerCajaTerminal(localStorage.getItem(TERMINAL_CAJA_STORAGE_KEY))
    }
  },
  computed: {
    supportAccount () {
      const user = this.$store.user
      return user?.id ? `${user.id}:${user.agencia_id || 0}` : null
    },
    isAdmin () {
      return this.$store.user && String(this.$store.user.id) === '1'
    },
    menuSections () {
      const operacion = [
        // El dashboard muestra ganancias y márgenes: solo para el administrador.
        ...(this.isAdmin ? [{ to: '/dashboard', label: 'Dashboard', icon: 'insights' }] : []),
        { to: '/', label: 'Movimientos', icon: 'space_dashboard' },
        { to: '/sale', label: 'Venta', icon: 'point_of_sale' },
        { to: '/compras', label: 'Compras', icon: 'shopping_bag' },
        { to: '/pedidos', label: 'Pedidos', icon: 'assignment' },
        { to: '/atencion-cliente', label: 'Atención al cliente', icon: 'forum' },
        { to: '/historial-pedidos', label: 'Historial de pedidos', icon: 'history' },
        { to: '/transferencias', label: 'Transferencias', icon: 'swap_horiz' },
        { to: '/facturas', label: 'Facturas', icon: 'receipt_long' },
        { to: '/cierres-caja', label: 'Cierres de Caja', icon: 'lock' },
        { to: '/pagos-qr', label: 'Pagos QR', icon: 'qr_code_2' }
      ]

      const inventario = [
        { to: '/productos', label: 'Productos', icon: 'inventory_2' },
        { to: '/subcategorias', label: 'Subcategorías', icon: 'category' },
        { to: '/unidades', label: 'Unidades', icon: 'straighten' },
        { to: '/productosPorVencer', label: 'Por vencer', icon: 'warning_amber' },
        { to: '/productosVencidos', label: 'Vencidos', icon: 'report_gmailerrorred' },
        { to: '/informesBajas', label: 'Informes de bajas', icon: 'description' },
        { to: '/productosRetirados', label: 'Retirados', icon: 'remove_shopping_cart' }
      ]

      const gestion = [
        { to: '/clientes', label: 'Clientes', icon: 'groups' },
        { to: '/proveedores', label: 'Proveedores', icon: 'local_shipping' },
        { to: '/vendedores', label: 'Vendedores', icon: 'badge' },
        { to: '/users', label: 'Usuarios', icon: 'manage_accounts' },
        { to: '/agencias', label: 'Agencias', icon: 'apartment' },
        { to: '/promociones', label: 'Promociones', icon: 'sell' },
        { to: '/reportes', label: 'Reportes', icon: 'insert_chart' },
        { to: '/siat', label: 'SIAT', icon: 'verified' },
        { to: '/carousel', label: 'Carousel', icon: 'view_carousel' },
        { to: '/publicidad', label: 'Publicidad TV', icon: 'tv' }
      ]

      const sections = [
        { title: 'Operación', icon: 'point_of_sale', items: operacion },
        { title: 'Inventario', icon: 'inventory_2', items: this.isAdmin ? inventario : inventario.filter(item => item.to === '/productos' || item.to === '/productosPorVencer' || item.to === '/informesBajas') }
      ]

      if (this.isAdmin) {
        sections.push({ title: 'Gestión', icon: 'manage_accounts', items: gestion })
      }

      return sections
    }
  },
  watch: {
    // Solo el id: con `deep` el watcher se disparaba ante cualquier mutación
    // anidada de user. `immediate` cubre la carga inicial, por eso mounted()
    // ya no vuelve a pedir el estado de caja.
    '$store.user.id': {
      handler (id) {
        if (id) {
          this.verificarEstadoCaja()
        }
      },
      immediate: true
    },
    supportAccount: 'reconnectSupportForAccount'
  },
  mounted () {
    bindAudioUnlock()
    this.baseDocumentTitle = document.title || 'Farmacia Santidad Divina'
    // Carga inicial una sola vez; las actualizaciones llegan por socket (sin polling)
    this.getNotificaciones(1)
    this.conectarSocket()
    this.fetchSupportSummary(true)
    window.addEventListener('storage', this.handleTerminalCajaStorage)
    window.addEventListener('terminal-caja-changed', this.handleTerminalCajaChanged)
    window.addEventListener('support-summary-refresh', this.handleSupportMutated)
    window.addEventListener('support-sound-changed', this.handleSupportSoundChanged)
  },
  beforeUnmount () {
    window.removeEventListener('storage', this.handleTerminalCajaStorage)
    window.removeEventListener('terminal-caja-changed', this.handleTerminalCajaChanged)
    window.removeEventListener('support-summary-refresh', this.handleSupportMutated)
    window.removeEventListener('support-sound-changed', this.handleSupportSoundChanged)
    this.teardownSupportAlerts()
    if (this.socket) {
      this.socket.disconnect()
      this.socket = null
    }
    if (this.forceLogoutTimeout) {
      clearTimeout(this.forceLogoutTimeout)
    }
  },
  methods: {
    handleTerminalCajaStorage (e) {
      if (e.key === 'support_sound_muted') {
        this.supportSoundMuted = e.newValue === '1'
        return
      }
      if (e.key !== TERMINAL_CAJA_STORAGE_KEY) return
      this.terminalCajaNumero = obtenerCajaTerminal(e.newValue)
    },
    handleTerminalCajaChanged (e) {
      this.terminalCajaNumero = obtenerCajaTerminal(e.detail?.caja)
    },
    handleSupportSoundChanged (e) {
      this.supportSoundMuted = Boolean(e.detail?.muted)
    },
    toggleSupportSound () {
      const nextMuted = !this.supportSoundMuted
      setSupportSoundMuted(nextMuted)
      this.supportSoundMuted = nextMuted
      if (!nextMuted) {
        playSupportChime(true)
      }
    },
    handleSupportMutated () {
      this.scheduleSupportSummary()
    },
    scheduleSupportSummary () {
      if (this.supportSummaryTimer) return
      this.supportSummaryTimer = setTimeout(() => {
        this.supportSummaryTimer = null
        this.fetchSupportSummary(false)
      }, 350)
    },
    updateDocumentTitleBadge () {
      if (typeof document === 'undefined') return
      const cleanBase = this.baseDocumentTitle || 'Farmacia Santidad Divina'
      document.title = this.supportAttentionCount > 0
        ? `(${this.supportAttentionCount}) 💬 Mensaje pendiente · ${cleanBase}`
        : cleanBase
    },
    fetchSupportSummary (isInitial = false) {
      if (!this.$store.user?.id || !this.$axios) return
      const revision = this.supportSummaryRevision
      this.$axios.get('support/summary').then(({ data }) => {
        if (revision === this.supportSummaryRevision) this.applySupportSummary(data, isInitial)
      }).catch(() => {})
    },
    applySupportSummary (data, isInitial = false) {
      this.supportSummaryRevision++
      this.supportNewCount = Number(data?.new_count || 0)
      this.supportAwaitingCount = Number(data?.awaiting_count || 0)
      this.supportAttentionCount = Number(data?.attention_count || 0)
      this.updateDocumentTitleBadge()

      const tokens = Array.isArray(data?.tokens) ? data.tokens : []
      const latest = data?.latest_urgent || null

      if (isInitial || this.supportSeenTokens === null) {
        this.supportSeenTokens = new Set(tokens)
        return
      }

      const isBrandNewUrgent = latest?.token && !this.supportSeenTokens.has(latest.token)
      tokens.forEach(tok => this.supportSeenTokens.add(tok))
      if (this.supportSeenTokens.size > 250) {
        const recent = Array.from(this.supportSeenTokens).slice(-150)
        this.supportSeenTokens = new Set(recent)
      }

      if (isBrandNewUrgent) {
        playSupportChime(false)
        if (this.$route.path !== '/atencion-cliente') {
          this.$q.notify({
            position: 'top-right',
            timeout: 5500,
            color: latest.is_new ? 'red-8' : 'amber-9',
            textColor: 'white',
            icon: 'mark_unread_chat_alt',
            message: `${latest.is_new ? 'Nuevo chat' : 'Mensaje por responder'} · ${latest.name}`,
            caption: latest.preview || 'Requiere atención del personal',
            actions: [
              {
                label: 'Ver chat →',
                color: 'white',
                noCaps: true,
                handler: () => {
                  this.$router.push({ path: '/atencion-cliente', query: { case: latest.id } })
                }
              }
            ]
          })
        }
      }
    },
    conectarSupportSocket () {
      if (this.supportSocket || !this.socket?.io || !this.$store.user?.id) return
      const s = markRaw(this.socket.io.socket('/support'))
      this.supportSocket = s
      const authenticate = async sendCredentials => {
        try {
          const { data } = await this.$axios.get('support/realtime-ticket')
          if (s.auth === authenticate) sendCredentials({ ticket: data.ticket })
        } catch {
          if (s.auth === authenticate) sendCredentials({})
        }
      }
      s.auth = authenticate
      s.on('support_messages', (ids, update) => {
        if (update?.summary && Array.isArray(update.changes)) {
          this.applySupportSummary(update.summary)
          window.dispatchEvent(new CustomEvent('support-messages-updated', { detail: { changes: update.changes } }))
        } else {
          window.dispatchEvent(new CustomEvent('support-messages-updated', { detail: { ids } }))
          this.scheduleSupportSummary()
        }
      })
      s.on('connect', () => {
        this.supportLiveConnected = true
        window.dispatchEvent(new CustomEvent('support-messages-updated'))
        this.scheduleSupportSummary()
      })
      s.on('disconnect', () => {
        this.supportLiveConnected = false
      })
      s.connect()
    },
    reconnectSupportForAccount () {
      if (!this.socket) return
      this.teardownSupportAlerts()
      this.conectarSupportSocket()
      this.fetchSupportSummary(true)
    },
    teardownSupportAlerts () {
      this.supportSummaryRevision++
      if (this.supportSummaryTimer) {
        clearTimeout(this.supportSummaryTimer)
        this.supportSummaryTimer = null
      }
      if (this.supportSocket) {
        this.supportSocket.off('support_messages')
        this.supportSocket.off('connect')
        this.supportSocket.off('disconnect')
        this.supportSocket.auth = {}
        this.supportSocket.disconnect()
        this.supportSocket = null
      }
      this.supportLiveConnected = false
      this.supportAttentionCount = 0
      this.supportNewCount = 0
      this.supportAwaitingCount = 0
      this.supportSeenTokens = null
      this.updateDocumentTitleBadge()
    },
    conectarSocket () {
      const socketUrl = import.meta.env.VITE_API_SOCKET || 'http://localhost:3000'
      this.socket = markRaw(io(socketUrl, { autoConnect: false }))
      this.socket.on('nueva_notificacion', (data) => {
        if (String(data?.agencia_id) !== String(this.$store.agencia_id)) return

        if (data.notificacion) this.insertarNotificacion(data.notificacion, data.total_no_leidas)
      })
      // Venta en cualquier caja: la pantalla de venta ajusta su caché y su lista
      // (SalePage escucha 'stock-actualizado' en window)
      this.socket.on('stock_actualizado', (data) => {
        window.dispatchEvent(new CustomEvent('stock-actualizado', { detail: data }))
      })
      this.socket.on('caja_estado', (data) => {
        if (String(data?.agencia_id) === String(this.$store.agencia_id)) {
          // Cambio real de estado: salta el antirebote, pero sigue compartiendo
          // la petición en vuelo si ya hay una.
          this.verificarEstadoCaja({ force: true })
        }
      })
      this.socket.connect()
      this.conectarSupportSocket()
    },
    linkIsActive (item) {
      return this.$route.path === item.to
    },
    sectionIsActive (section) {
      return section.items.some(item => this.linkIsActive(item))
    },
    logout () {
      if (this.cajaStatus === 'ABIERTO') {
        this.dialogLogoutCaja = true
      } else {
        this.$q.dialog({
          message: '¿Quieres cerrar sesión?',
          title: 'Salir',
          ok: { label: 'Aceptar', color: 'primary' },
          cancel: { label: 'Cancelar', color: 'negative', flat: true }
        }).onOk(() => {
          this.ejecutarLogout()
        })
      }
    },
    ejecutarCierreRapido () {
      this.$q.dialog({
        title: 'Cierre Rápido (Relevo)',
        message: '¿Deseas agregar alguna observación de relevo rápido? (Opcional)',
        prompt: {
          model: '',
          type: 'text',
          outlined: true,
          dense: true,
          label: 'Observaciones'
        },
        cancel: { label: 'Cancelar', color: 'grey', flat: true },
        ok: { label: 'Confirmar Relevo Rápido', color: 'orange-9' },
        persistent: true
      }).onOk(observaciones => {
        this.$q.loading.show({ message: 'Registrando relevo rápido...' })
        this.$axios.post('cash-closures/close', {
          is_fast: true,
          observaciones,
          closure_id: this.infoCierre?.id
        }).then(() => {
          this.$alert.success('Cierre rápido registrado. Caja liberada para relevo.')
          this.ejecutarLogout()
        }).catch(err => {
          this.$alert.error(err.response?.data?.message || 'Error al procesar el cierre rápido')
        }).finally(() => {
          this.$q.loading.hide()
        })
      })
    },
    ejecutarLogout () {
      this.$store.resetTraeSale()
      this.teardownSupportAlerts()
      if (this.socket) {
        this.socket.disconnect()
        this.socket = null
      }
      if (this.forceLogoutTimeout) {
        clearTimeout(this.forceLogoutTimeout)
        this.forceLogoutTimeout = null
      }
      this.cajaStatus = ''
      this.dialogAperturaCaja = false
      this.dialogCierreCaja = false
      this.dialogConfirmarPendiente = false

      this.$q.loading.show()
      this.$axios.post('logout').then(() => {
        this.$axios.defaults.headers.common.Authorization = ''
        this.$store.user = {}
        localStorage.removeItem('tokenSantidad')
        localStorage.removeItem('agencia_id')
        this.$store.isLoggedIn = false
        this.$q.loading.hide()
        this.$router.push('/login')
      }).catch(() => {
        this.$axios.defaults.headers.common.Authorization = ''
        this.$store.user = {}
        localStorage.removeItem('tokenSantidad')
        localStorage.removeItem('agencia_id')
        this.$store.isLoggedIn = false
        this.$q.loading.hide()
        this.$router.push('/login')
      })
    },
    getNotificaciones (page = 1, isBackgroundCheck = false) {
      const agencia = this.$store.agencia_id
      const paginaSolicitada = isBackgroundCheck ? 1 : page
      const timeStamp = new Date().getTime()

      this.$axios.get(`/notificaciones/${agencia}?page=${paginaSolicitada}&_t=${timeStamp}`)
        .then(res => {
          const data = res.data
          const nuevosItems = data.listado.data

          this.conteoNoLeidas = data.total_no_leidas

          if (paginaSolicitada === 1) {
            this.notificaciones = nuevosItems
            this.pagination = {
              current_page: data.listado.current_page,
              last_page: data.listado.last_page,
              total: data.listado.total
            }

            if (isBackgroundCheck && this.prevNotificacionesIds.size > 0) {
              const alertasNuevas = nuevosItems.filter(n => !this.prevNotificacionesIds.has(n.id) && (n.leida === 0 || n.leida === false))

              if (alertasNuevas.length > 0) {
                this.$q.notify({
                  type: 'info',
                  color: 'primary',
                  icon: 'notifications_active',
                  message: `Tienes ${alertasNuevas.length} transferencia(s) nueva(s).`,
                  position: 'top-right'
                })
              }
            }

            nuevosItems.forEach(n => {
              this.prevNotificacionesIds.add(n.id)
            })
          } else {
            this.notificaciones = nuevosItems
            this.pagination = {
              current_page: data.listado.current_page,
              last_page: data.listado.last_page,
              total: data.listado.total
            }
          }
        })
        .catch(err => {
          console.error('Error notificaciones', err)
        })
    },
    // Inserta en vivo una notificación llegada por socket, sin tocar la API.
    insertarNotificacion (notif, totalNoLeidas) {
      if (this.prevNotificacionesIds.has(notif.id)) return
      this.prevNotificacionesIds.add(notif.id)

      if (typeof totalNoLeidas === 'number') {
        this.conteoNoLeidas = totalNoLeidas
      } else if (!notif.leida) {
        this.conteoNoLeidas++
      }

      // Solo se refleja en el listado si se está viendo la primera página;
      // en otra página el orden cambiaría bajo los pies del usuario.
      if (this.pagination.current_page <= 1) {
        this.notificaciones.unshift(notif)
        if (this.notificaciones.length > 15) {
          this.notificaciones.pop()
        }
      }

      this.$q.notify({
        type: 'info',
        color: 'primary',
        icon: 'notifications_active',
        message: 'Tienes 1 transferencia nueva.',
        position: 'top-right'
      })
    },
    cambiarPagina (page) {
      if (page >= 1 && page <= this.pagination.last_page) {
        this.getNotificaciones(page)
      }
    },
    formatDate (iso) {
      const d = new Date(iso)
      const day = d.getDate()
      const month = d.toLocaleDateString('es-ES', { month: 'long' })
      const year = d.getFullYear()
      const hours = String(d.getHours()).padStart(2, '0')
      const mins = String(d.getMinutes()).padStart(2, '0')
      return `${day} de ${month} del ${year}, ${hours}:${mins}`
    },
    getNotificacionesEnviadas (page = 1) {
      const agencia = this.$store.agencia_id
      this.$axios.get(`/notificaciones-enviadas/${agencia}?page=${page}`)
        .then(res => {
          const data = res.data
          this.notificacionesEnviadas = data.listado.data
          this.paginationEnviadas = {
            current_page: data.listado.current_page,
            last_page: data.listado.last_page,
            total: data.listado.total
          }
        })
        .catch(err => console.error('Error enviadas', err))
    },
    abrirNotificacion (notif, tipo = 'recibida') {
      this.notificacionActiva = notif

      const titulo = tipo === 'recibida' ? 'Transferencia recibida' : 'Transferencia enviada'
      let textoPrincipal = ''

      if (tipo === 'recibida') {
        textoPrincipal = `<b>${notif.mensaje}</b>`
      } else {
        const destinoName = notif.agencia ? notif.agencia.nombre : 'Destino desconocido'
        textoPrincipal = `Has enviado productos a: <br><b style="font-size: 14px; color: #1976D2">${destinoName}</b>`
      }

      const formatDialogDate = iso => {
        const d = new Date(iso)
        return d.toLocaleDateString('es-ES', { day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' })
      }

      let mensaje = `
        <div style="font-size:15px;margin-bottom:8px;">${textoPrincipal}</div>
        <div style="color:#777;font-size:12px;margin-bottom:12px;">Fecha: ${formatDialogDate(notif.created_at)}</div>
      `

      try {
        const productos = JSON.parse(notif.detalle)
        if (productos.length > 0) {
          mensaje += '<div style="margin-bottom: 5px;"><b>Detalle:</b></div>'
          mensaje += '<div style="max-height: 250px; overflow-y: auto; border: 1px solid #eee; border-radius: 4px;">'
          mensaje += '<table style="width: 100%; border-collapse: collapse;">'
          productos.forEach(p => {
            mensaje += `
              <tr style="border-bottom: 1px solid #f0f0f0;">
                <td style="padding: 8px;">
                  <b>${p.nombre}</b> <br>
                  <span style="color: #555; font-size: 12px;">${p.cantidad} unid. ${p.fechaVencimiento ? `(Vence: ${p.fechaVencimiento})` : ''}</span>
                </td>
              </tr>`
          })
          mensaje += '</table></div>'
        }
      } catch (e) {
        mensaje += '<div class="text-red">Error cargando detalle</div>'
      }

      this.$q.dialog({
        html: true,
        title: titulo,
        message: mensaje,
        ok: { label: 'Cerrar', flat: true, color: 'primary' }
      }).onOk(() => {
        if (tipo === 'recibida' && !notif.leida) {
          this.$axios.put(`/notificaciones/${notif.id}/leer`).then(() => {
            const idx = this.notificaciones.findIndex(n => n.id === notif.id)
            if (idx !== -1) this.notificaciones[idx].leida = 1
            if (this.conteoNoLeidas > 0) {
              this.conteoNoLeidas--
            }
          })
        }
      })
    },
    verificarEstadoCaja ({ force = false } = {}) {
      if (!this.$store.isLoggedIn) return Promise.resolve()
      if (!this.$store.user || !this.$store.user.id) return Promise.resolve()
      if (String(this.$store.user.id) === '1') {
        this.cajaStatus = ''
        this.dialogAperturaCaja = false
        this.dialogCierreCaja = false
        this.dialogConfirmarPendiente = false
        return Promise.resolve()
      }

      // Una sola petición en vuelo: los disparos simultáneos la comparten.
      if (this.cajaCheckInFlight) {
        if (force) this.cajaCheckPendiente = true
        return this.cajaCheckInFlight
      }

      // Antirebote: sin force, ignora repeticiones dentro de la ventana.
      if (!force && Date.now() - this.cajaCheckLastAt < CAJA_CHECK_MIN_INTERVAL) {
        return Promise.resolve()
      }

      this.cajaCheckInFlight = this.$axios.get('cash-closures/current-status').then(res => {
        this.cajaCheckLastAt = Date.now()
        this.aplicarEstadoCaja(res.data)
      }).catch(err => {
        console.error('Error al verificar estado de caja:', err)
      }).finally(() => {
        this.cajaCheckInFlight = null
        // Si llegó un cambio real mientras había una petición en curso,
        // revalidar exactamente una vez.
        if (this.cajaCheckPendiente) {
          this.cajaCheckPendiente = false
          this.verificarEstadoCaja({ force: true })
        }
      })

      return this.cajaCheckInFlight
    },
    // Aplica una respuesta de current-status al estado del layout. Separado de
    // la petición para poder reutilizar una respuesta ya obtenida.
    aplicarEstadoCaja (data) {
      const prevStatus = this.cajaStatus
      this.cajaStatus = data.status

      // Dynamic multidevice closing lock (if status changes from ABIERTO to CERRADO/PENDIENTE):
      if (prevStatus === 'ABIERTO' && data.status !== 'ABIERTO') {
        this.dialogAperturaCaja = false
        this.dialogCierreCaja = false
        this.dialogConfirmarPendiente = false

        if (this.forceLogoutTimeout) {
          clearTimeout(this.forceLogoutTimeout)
        }

        this.$q.dialog({
          title: 'Turno de Caja Relevado / Cerrado',
          message: 'El turno de caja de esta sucursal ha sido relevado o cerrado desde otro dispositivo. Tu sesión se cerrará automáticamente.',
          persistent: true,
          ok: { label: 'Entendido', color: 'primary' }
        }).onDismiss(() => {
          if (this.forceLogoutTimeout) {
            clearTimeout(this.forceLogoutTimeout)
            this.forceLogoutTimeout = null
          }
          this.ejecutarLogout()
        })

        this.forceLogoutTimeout = setTimeout(() => {
          this.forceLogoutTimeout = null
          if (this.$store.isLoggedIn) {
            this.ejecutarLogout()
          }
        }, 6000)
        return
      }

      if (data.status === 'PENDIENTE') {
        this.infoPendiente = {
          id: data.id,
          agencia_nombre: data.agencia_nombre,
          responsable: data.responsable,
          fecha_apertura: data.fecha_apertura
        }
        this.formPendiente.monto_fisico = 0
        this.formPendiente.observaciones = ''
        this.dialogConfirmarPendiente = true
        this.dialogAperturaCaja = false
        this.dialogCierreCaja = false
      } else if (data.status === 'CERRADO') {
        this.infoApertura = {
          agencia_nombre: data.agencia_nombre,
          responsable: data.responsable,
          fecha_apertura: data.fecha_apertura
        }
        this.formApertura.fecha_apertura = data.fecha_apertura
        this.formApertura.observaciones_apertura = ''
        this.dialogConfirmarPendiente = false
        this.dialogAperturaCaja = true
      } else {
        this.dialogConfirmarPendiente = false
        this.dialogAperturaCaja = false
      }
    },
    guardarCierrePendiente () {
      if (this.formPendiente.monto_fisico < 0) {
        this.$alert.error('El monto físico no puede ser negativo')
        return
      }
      this.loadingPendiente = true
      this.$axios.post(`cash-closures/${this.infoPendiente.id}/confirm-pending`, {
        monto_fisico: this.formPendiente.monto_fisico,
        observaciones: this.formPendiente.observaciones
      }).then(() => {
        this.$alert.success('Cierre de caja finalizado con éxito. Se cerrará tu sesión.')
        this.dialogConfirmarPendiente = false
        this.ejecutarLogout()
      }).catch(err => {
        this.$alert.error(err.response?.data?.message || 'Error al confirmar el cierre de caja')
      }).finally(() => {
        this.loadingPendiente = false
      })
    },
    posponerArqueo () {
      this.dialogConfirmarPendiente = false
      this.ejecutarLogout()
    },
    guardarAperturaCaja () {
      this.loadingApertura = true
      this.$axios.post('cash-closures/open', {
        fecha_apertura: this.formApertura.fecha_apertura,
        observaciones_apertura: this.formApertura.observaciones_apertura
      }).then(() => {
        this.$alert.success('Caja aperturada con éxito. Turno iniciado.')
        this.cajaStatus = 'ABIERTO'
        this.dialogAperturaCaja = false
      }).catch(err => {
        this.$alert.error(err.response?.data?.message || 'Error al aperturar caja')
      }).finally(() => {
        this.loadingApertura = false
      })
    },
    abrirModalCierreCaja () {
      this.loadingCierre = true
      this.$axios.get('cash-closures/current-status').then(res => {
        this.cajaCheckLastAt = Date.now()
        this.cajaStatus = res.data.status
        if (res.data.status === 'CERRADO') {
          this.$alert.warning('La caja ya se encuentra cerrada.')
          // Reutiliza la respuesta recién obtenida en vez de volver a pedirla.
          this.aplicarEstadoCaja(res.data)
        } else {
          this.infoCierre = res.data
          this.formCierre.monto_fisico = 0
          this.formCierre.observaciones = ''
          this.dialogCierreCaja = true
        }
      }).catch(err => {
        this.$alert.error(err.response?.data?.message || 'Error al obtener estado de caja')
      }).finally(() => {
        this.loadingCierre = false
      })
    },
    guardarCierreCaja () {
      if (this.formCierre.monto_fisico === 0) {
        this.$q.dialog({
          title: 'Monto Físico en 0 Bs.',
          message: 'Estás registrando que hay exactamente 0.00 Bs de efectivo en caja. ¿Estás seguro?',
          ok: { label: 'Sí, estoy seguro', color: 'negative' },
          cancel: { label: 'Cancelar', color: 'grey', flat: true },
          persistent: true
        }).onOk(() => {
          this.ejecutarCierreCaja()
        })
      } else {
        this.ejecutarCierreCaja()
      }
    },
    ejecutarCierreCaja () {
      this.loadingCierre = true
      const payload = {
        ...this.formCierre,
        closure_id: this.infoCierre?.id
      }
      this.$axios.post('cash-closures/close', payload).then(() => {
        this.$alert.success('Cierre de caja registrado con éxito')
        this.dialogCierreCaja = false
        this.cajaStatus = 'CERRADO'
        this.ejecutarLogout()
      }).catch(err => {
        this.$alert.error(err.response?.data?.message || 'Error al registrar cierre de caja')
      }).finally(() => {
        this.loadingCierre = false
      })
    },
    resetCierreDialog () {
      this.loadingCierre = false
      this.formCierre.monto_fisico = 0
      this.formCierre.observaciones = ''
    },
    clickEstadoCaja () {
      if (this.$store.user && String(this.$store.user.id) === '1') return
      if (this.cajaStatus === 'ABIERTO') {
        this.abrirModalCierreCaja()
      } else {
        this.verificarEstadoCaja()
      }
    }
  }
}
</script>

<style>
.toolbar-user-row,
.toolbar-user-name {
  min-width: 0;
}

.header-terminal-badge {
  display: inline-flex;
  align-items: center;
  flex-shrink: 0;
  gap: 4px;
  padding: 3px 8px;
  border: 1px solid rgba(255, 255, 255, 0.2);
  border-radius: 999px;
  background: linear-gradient(135deg, #26a69a 0%, #00897b 100%);
  box-shadow: 0 2px 8px rgba(0, 137, 123, 0.3);
  color: white;
  font-size: 10.5px;
  font-weight: 700;
  line-height: 1;
  letter-spacing: 0.02em;
  white-space: nowrap;
}

.header-terminal-badge--unset {
  background: linear-gradient(135deg, #fb8c00 0%, #ef6c00 100%);
  box-shadow: 0 2px 8px rgba(239, 108, 0, 0.3);
}

.drawer-shell {
  background: linear-gradient(180deg, #0f4c81 0%, #0a3558 100%) !important;
}

.drawer-content {
  min-height: 100%;
  padding: 8px 6px 10px;
  display: flex;
  flex-direction: column;
}

.drawer-profile {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 8px;
  margin-bottom: 6px;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.13);
}

.drawer-profile__avatar {
  width: 34px;
  height: 34px;
  border-radius: 9px;
  display: flex;
  align-items: center;
  justify-content: center;
  background: rgba(255, 255, 255, 0.18);
  flex-shrink: 0;
}

.drawer-profile__info {
  min-width: 0;
}

.drawer-profile__name {
  font-weight: 700;
  font-size: 14px;
  line-height: 1.2;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.drawer-profile__sub {
  font-size: 12px;
  color: rgba(255, 255, 255, 0.65);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.drawer-section-label {
  padding: 0 6px 3px;
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: 0.08em;
  text-transform: uppercase;
  color: rgba(255, 255, 255, 0.55);
}

.drawer-list {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

/* q-expansion-item header: se aplica via :header-class, necesita !important */
.drawer-group {
  border-radius: 8px !important;
  background: rgba(255, 255, 255, 0.07) !important;
  color: white !important;
  font-weight: 600 !important;
  font-size: 14px !important;
  min-height: 38px !important;
  padding: 0 10px !important;
}

.drawer-group--active {
  background: rgba(255, 255, 255, 0.16) !important;
}

/* separador de q-expansion-item */
.drawer-group + .q-expansion-item__content {
  padding: 0;
}

.drawer-link {
  min-height: 34px !important;
  padding: 3px 10px !important;
  border-radius: 6px !important;
  margin: 0;
  color: rgba(176, 210, 255, 0.85) !important;
}

.drawer-link__avatar {
  min-width: 28px !important;
  padding-right: 8px !important;
}

.drawer-group .q-item__section--avatar {
  min-width: 30px !important;
  padding-right: 8px !important;
}

.drawer-group .q-icon {
  font-size: 20px;
}

.drawer-link__label {
  font-size: 14px;
  line-height: 1.3;
}

/* active-class aplicado por Vue Router */
.drawer-link--active {
  background-color: #1565C0 !important;
  border-radius: 9px !important;
  color: white !important;
}

.drawer-link--active .q-icon {
  color: white !important;
}

.drawer-logout {
  margin-top: auto;
  border-radius: 8px !important;
  background: rgba(244, 67, 54, 0.18) !important;
  color: #ffd5d2 !important;
  min-height: 38px !important;
}

.pulse-indicator {
  width: 8px;
  height: 8px;
  background-color: #4caf50;
  border-radius: 50%;
  display: inline-block;
  position: relative;
  box-shadow: 0 0 0 0 rgba(76, 175, 80, 0.7);
  animation: pulse-green 1.8s infinite;
}

@keyframes pulse-green {
  0% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(76, 175, 80, 0.7);
  }
  70% {
    transform: scale(1);
    box-shadow: 0 0 0 6px rgba(76, 175, 80, 0);
  }
  100% {
    transform: scale(0.95);
    box-shadow: 0 0 0 0 rgba(76, 175, 80, 0);
  }
}

.logout-option-card {
  transition: all 0.2s ease;
}

.logout-option-card:hover {
  transform: translateY(-2px);
  box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
}

/* Botón moderno en barra superior e insignia en menú lateral para Atención al Cliente */
@keyframes pulse-support-alert {
  0%, 100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.55); }
  60% { box-shadow: 0 0 0 7px rgba(239, 68, 68, 0); }
}

.support-top-btn {
  position: relative;
  color: #cfd8dc;
  border-radius: 999px !important;
  padding: 4px 9px !important;
  border: 1px solid transparent;
  transition: all .18s ease;
}
.support-top-btn:hover {
  color: #ffffff;
  background: rgba(255, 255, 255, 0.08);
}
.support-top-btn--alert {
  color: #fffbeb !important;
  background: rgba(245, 158, 11, 0.22) !important;
  border-color: rgba(251, 191, 36, 0.5);
}
.support-top-btn--new {
  color: #ffffff !important;
  background: linear-gradient(135deg, #ef4444, #dc2626) !important;
  border-color: rgba(254, 202, 202, 0.55);
  animation: pulse-support-alert 2s infinite;
}
.support-top-count {
  margin-left: 5px;
  font-size: 11px;
  font-weight: 800;
  line-height: 1;
  padding: 2px 6px;
  border-radius: 999px;
  background: rgba(255, 255, 255, 0.95);
  color: #b91c1c;
}
.support-top-btn--alert:not(.support-top-btn--new) .support-top-count {
  background: #f59e0b;
  color: #ffffff;
}

.drawer-support-badge {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 800;
  line-height: 1.3;
  letter-spacing: .01em;
}
.drawer-support-badge--new {
  background: linear-gradient(135deg, #ef4444, #dc2626);
  color: #ffffff;
  box-shadow: 0 2px 8px rgba(239, 68, 68, 0.45);
  animation: pulse-support-alert 2s infinite;
}
.drawer-support-badge--awaiting {
  background: #f59e0b;
  color: #ffffff;
  box-shadow: 0 2px 6px rgba(245, 158, 11, 0.35);
}
.drawer-support-dot {
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: #ffffff;
}

@media (max-width: 600px) {
  .header-toolbar { flex-wrap: wrap; }
}
</style>
