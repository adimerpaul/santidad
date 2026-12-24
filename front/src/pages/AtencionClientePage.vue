<template>
  <q-page ref="supportPage" class="support-page" :class="{ 'chat-open': selected && !demo, 'demo-page': demo }">
    <header class="support-topbar">
      <div class="topbar-left">
        <div class="brand-mark" aria-hidden="true">
          <q-icon name="forum" size="18px" />
        </div>
        <h1>Atención al cliente</h1>
        <span class="scope-pill" :class="isAdmin ? 'scope-admin' : 'scope-branch'">
          <q-icon :name="isAdmin ? 'shield' : 'storefront'" size="13px" class="flex-shrink-0" />
          <span class="ellipsis">{{ demo ? `Demo · ${branchName}` : (isAdmin ? 'Admin · Todas las sucursales' : branchName) }}</span>
        </span>
        <span
          class="live-pill"
          :class="demo ? 'live-demo' : (liveConnected ? 'live-on' : 'live-idle')"
          role="status"
        >
          <span class="live-dot" />
          <span>{{ demo ? 'Modo demostración' : (liveConnected ? 'En vivo' : 'Manual') }}</span>
          <q-tooltip>{{ demo ? 'Las respuestas solo se simulan y se borran al salir.' : (liveConnected ? 'La bandeja se actualiza al llegar mensajes.' : liveFallback) }}</q-tooltip>
        </span>
      </div>

      <q-btn v-if="!demo" class="mobile-tools" flat round icon="more_horiz" aria-label="Herramientas de atención"
             :aria-expanded="toolsOpen" @click="toolsOpen = !toolsOpen" />
      <div class="topbar-actions" :class="{ expanded: toolsOpen || demo }">
        <q-btn
          v-if="!demo"
          flat
          dense
          no-caps
          class="admin-btn btn-sound"
          :class="{ 'btn-sound--muted': soundMuted }"
          :icon="soundMuted ? 'volume_off' : 'volume_up'"
          :label="soundMuted ? 'Silenciado' : 'Sonido'"
          @click="handleToggleSound"
        >
          <q-tooltip>
            {{ soundMuted
              ? 'Timbre desactivado en esta PC · Clic para activar sonido'
              : 'Suena un timbre suave cuando llega un chat nuevo o por responder · Clic para silenciar' }}
          </q-tooltip>
        </q-btn>
        <template v-if="isAdmin && !demo">
          <q-btn flat dense no-caps class="admin-btn btn-catalog" icon="medication" label="Catálogo del Bot" @click="toolsOpen = false; botCatalogOpen = true" />
          <q-btn flat dense no-caps class="admin-btn btn-ai" icon="smart_toy" label="Control de IA" @click="toolsOpen = false; aiPanelOpen = true" />
          <q-btn flat dense no-caps class="admin-btn btn-demo" icon="visibility" label="Probar demostración" @click="toolsOpen = false; startDemo()" />
          <q-btn unelevated dense no-caps color="teal-8" class="admin-btn btn-new" icon="add" label="Nuevo caso" :disable="!store.user?.id" @click="toolsOpen = false; openCreate()" />
        </template>
        <q-btn v-else-if="demo" outline dense no-caps color="amber-10" class="admin-btn" icon="close" label="Salir de demostración" @click="leaveDemo" />
      </div>
    </header>

    <q-banner v-if="error && !demo" dense class="error-banner" rounded role="alert">
      <template #avatar><q-icon name="error_outline" color="red-8" size="18px" /></template>
      {{ error }}
      <template #action><q-btn flat dense round size="sm" icon="close" color="red-8" @click="error = ''" /></template>
    </q-banner>

    <div class="support-workspace" :class="{ 'has-selection': !!selected }">
      <aside class="inbox-panel" aria-label="Bandeja de conversaciones">
        <div class="inbox-top">
          <div class="search-row">
            <q-input
              v-model="search"
              :debounce="demo ? 0 : 300"
              maxlength="160"
              outlined
              dense
              clearable
              class="search-input"
              placeholder="Nombre, teléfono o pedido…"
              aria-label="Buscar cliente, vendedor, teléfono o pedido"
              enterkeyhint="search"
              @keyup.enter="$event.target.blur()"
            >
              <template #prepend><q-icon name="search" size="18px" /></template>
            </q-input>
            <q-btn
              v-if="!demo"
              flat
              dense
              round
              icon="refresh"
              color="blue-grey-7"
              :loading="loading"
              aria-label="Actualizar conversaciones"
              @click="refreshFromToolbar"
            >
              <q-tooltip>Actualizar bandeja</q-tooltip>
            </q-btn>
          </div>

          <q-select
            v-if="!demo && isAdmin"
            v-model="branchFilter"
            :options="branchFilters"
            emit-value
            map-options
            outlined
            dense
            options-dense
            class="branch-select"
            aria-label="Filtrar por sucursal"
          >
            <template #prepend><q-icon name="storefront" size="16px" color="teal-8" /></template>
            <template #option="scope">
              <q-item v-bind="scope.itemProps">
                <q-item-section>
                  <q-item-label class="text-weight-medium">{{ scope.opt.label }}</q-item-label>
                  <q-item-label v-if="scope.opt.direccion" caption class="text-blue-grey-6">📍 {{ scope.opt.direccion }}</q-item-label>
                </q-item-section>
              </q-item>
            </template>
          </q-select>

          <div class="status-filter-bar" role="tablist" aria-label="Filtrar por estado">
            <button
              v-for="tab in statusTabs"
              :key="tab.value"
              type="button"
              role="tab"
              class="status-filter-pill"
              :class="[`pill-${tab.value}`, { active: filter === tab.value }]"
              :aria-selected="filter === tab.value"
              @click="selectStatusTab(tab.value)"
            >
              <span v-if="tab.dot" class="status-dot" :class="`dot-${tab.value}`" />
              <span>{{ tab.label }}</span>
              <span v-if="filter === tab.value && conversations.length" class="pill-count">{{ filtered.length }}</span>
            </button>
          </div>

          <div v-if="filter !== 'vendors'" class="tag-filter-bar" role="group" aria-label="Filtrar por etiqueta de cliente">
            <button
              v-for="item in customerTagOptions"
              :key="item.value"
              type="button"
              class="tag-filter-pill"
              :class="[`tag-filter-${item.value}`, { active: tagFilter === item.value }]"
              :aria-pressed="tagFilter === item.value"
              @click="toggleTagFilter(item.value)"
            >
              <q-icon :name="item.icon" size="12px" class="tag-filter-icon" />
              <span>{{ item.label }}</span>
            </button>
          </div>
        </div>

        <q-linear-progress v-if="!demo && loading" indeterminate color="teal-7" class="inbox-progress" />

        <div class="conversation-list">
          <button
            v-for="chat in filtered"
            :key="chat.id"
            type="button"
            class="conversation-item"
            :class="[`tone-${chatTone(chat)}`, { active: selectedId === chat.id }]"
            :aria-pressed="selectedId === chat.id"
            @click="selectChat(chat)"
          >
            <q-avatar size="38px" class="chat-list-avatar" :class="`avatar-tone-${chatTone(chat)}`">
              <img v-if="avatarFor(chat)" :src="chat.avatar" alt="" referrerpolicy="no-referrer" loading="lazy" @error="failedAvatars[chat.id] = chat.avatar">
              <template v-else>{{ chat.initials || '?' }}</template>
            </q-avatar>
            <div class="conversation-copy">
              <div class="row no-wrap justify-between items-center">
                <strong class="chat-name">{{ chat.name }}</strong>
                <div class="row no-wrap items-center q-gutter-x-xs">
                  <small class="chat-time">{{ time(lastMessage(chat)?.at || chat.at) }}</small>
                  <q-icon v-if="selectedId === chat.id" name="chevron_right" size="16px" class="active-chevron" />
                </div>
              </div>
              <p class="chat-preview">{{ previewText(chat) }}</p>
              <div class="tag-row">
                <span class="tag-chip" :class="`tag-tone-${chatTone(chat)}`">
                  <span class="tag-dot" :class="{ 'pulse-dot': chatTone(chat) === 'new', 'pulse-dot-blue': chat.is_vendor && awaitingHumanReply(chat) }" />{{ chatToneLabel(chat) }}
                </span>
                <span v-if="hasCustomerTag(chat, 'compro')" class="tag-chip tag-customer-compro">
                  <q-icon name="star" size="12px" class="compro-star" />Compró
                </span>
                <span v-if="hasCustomerTag(chat, 'encomienda')" class="tag-chip tag-customer-encomienda">
                  <q-icon name="inventory_2" size="11px" />Encomienda
                </span>
                <span v-if="chat.is_vendor && chat.vendor_company" class="tag-chip tag-vendor-company">
                  {{ shortBranch(chat.vendor_company) }}
                  <q-tooltip>{{ chat.vendor_company }}</q-tooltip>
                </span>
                <span v-if="chat.order" class="tag-chip tag-order">
                  <q-icon name="receipt_long" size="12px" />{{ chat.order.number }}
                </span>
                <span v-else class="tag-chip" :class="`tag-source-${chat.source}`">
                  {{ sources[chat.source]?.short || sources[chat.source]?.label }}
                </span>
                <span v-if="chat.is_vendor && chat.status === 'resolved'" class="tag-chip tag-tone-resolved">
                  Atendido
                </span>
                <span v-else-if="isAdmin && !demo && !chat.is_vendor && !chat.branch_id && chat.status !== 'resolved'" class="tag-chip" :class="chat.status === 'open' && chat.mode === 'manual' ? 'tag-branch' : 'tag-unassigned'">
                  {{ chat.status === 'open' && chat.mode === 'manual' ? 'Admin' : 'Por designar' }}
                </span>
                <span v-else-if="isAdmin && !chat.is_vendor && chat.branch && chat.branch !== 'Sin asignar'" class="tag-chip tag-branch">
                  {{ chat.branch_label || shortBranch(chat.branch) }}
                  <q-tooltip v-if="chat.branch_address">📍 {{ chat.branch_address }}</q-tooltip>
                </span>
                <span v-if="!chat.is_vendor && chat.mode === 'bot' && chat.status !== 'resolved'" class="tag-chip tag-bot">IA</span>
                <q-badge v-if="chat.unread" rounded color="red-7" class="q-ml-auto">{{ chat.unread }}</q-badge>
              </div>
            </div>
          </button>

          <div v-if="!filtered.length && !loading" class="inbox-empty">
            <q-icon name="mark_chat_read" size="32px" />
            <strong>{{ search || filter !== 'all' || tagFilter || branchFilter !== null ? 'Sin coincidencias' : 'Todavía no hay casos' }}</strong>
            <span>{{ search || filter !== 'all' || tagFilter || branchFilter !== null ? 'Prueba con otro filtro o término de búsqueda.' : 'Los pedidos enviados por WhatsApp y consultas asignadas aparecerán aquí.' }}</span>
          </div>
        </div>

        <q-pagination
          v-if="!demo && lastPage > 1"
          v-model="page"
          :max="lastPage"
          :max-pages="5"
          direction-links
          dense
          size="sm"
          color="teal-8"
          class="inbox-pagination"
        />
      </aside>

      <section v-if="selected" class="chat-panel" aria-label="Conversación seleccionada">
        <header class="chat-header">
          <q-btn flat round dense icon="arrow_back" class="mobile-back" aria-label="Volver a conversaciones" @click="clearSelection" />
          <q-avatar size="36px" class="chat-list-avatar" :class="`avatar-tone-${chatTone(selected)}`">
            <img v-if="avatarFor(selected)" :src="selected.avatar" alt="" referrerpolicy="no-referrer" @error="failedAvatars[selected.id] = selected.avatar">
            <template v-else>{{ selected.initials }}</template>
          </q-avatar>

          <div class="chat-person">
            <div class="person-top" :class="{ expanded: actionsOpen }">
              <strong>{{ selected.name }}</strong>
              <span class="tag-chip" :class="`tag-tone-${chatTone(selected)}`">
                <span class="tag-dot" :class="{ 'pulse-dot': chatTone(selected) === 'new', 'pulse-dot-blue': selected.is_vendor && awaitingHumanReply(selected) }" />{{ chatToneLabel(selected) }}
              </span>
              <span v-if="hasCustomerTag(selected, 'compro')" class="tag-chip tag-customer-compro">
                <q-icon name="star" size="12px" class="compro-star" />Compró
              </span>
              <span v-if="hasCustomerTag(selected, 'encomienda')" class="tag-chip tag-customer-encomienda">
                <q-icon name="inventory_2" size="11px" />Encomienda
              </span>
              <span v-if="selected.is_vendor && selected.vendor_company" class="tag-chip tag-vendor-company">
                <q-icon name="local_shipping" size="12px" />{{ selected.vendor_company }}
              </span>
              <span class="tag-chip" :class="`tag-source-${selected.source}`">
                <q-icon :name="sources[selected.source].icon" size="12px" />{{ sources[selected.source].label }}
              </span>
              <span v-if="selected.is_vendor && selected.status === 'resolved'" class="tag-chip tag-tone-resolved">
                Atendido
              </span>
              <span v-else-if="!selected.is_vendor && (demo || selected.branch_id || selected.status !== 'resolved')" class="tag-chip" :class="!demo && !selected.branch_id ? (selected.status === 'open' && selected.mode === 'manual' ? 'tag-branch' : 'tag-unassigned') : 'tag-branch'">
                <q-icon :name="!demo && !selected.branch_id ? (selected.status === 'open' && selected.mode === 'manual' ? 'admin_panel_settings' : 'alt_route') : 'storefront'" size="12px" />
                {{ !demo && !selected.branch_id ? (selected.status === 'open' && selected.mode === 'manual' ? 'Atención Admin' : 'Sin sucursal designada') : (selected.branch_label || selected.branch) }}
                <q-tooltip v-if="selected.branch_address">📍 {{ selected.branch_address }}</q-tooltip>
              </span>
            </div>
            <div v-if="selected.customer_phone" class="customer-phone">
              <q-icon name="phone" size="14px" />
              <span>{{ selected.customer_phone }}</span>
              <q-btn flat round dense size="sm" icon="content_copy" aria-label="Copiar número del cliente" @click="copyCustomerPhone" />
            </div>
          </div>

          <q-btn flat round class="mobile-tools" icon="more_vert" aria-label="Acciones del chat"
                 :aria-expanded="actionsOpen" @click="actionsOpen = !actionsOpen" />
          <div class="chat-actions" :class="{ expanded: actionsOpen }">
            <q-btn-dropdown
              v-if="canTagSelected"
              split
              unelevated
              no-caps
              dense
              class="action-btn tag-split-btn"
              :class="{ 'tag-split-btn--active': hasCustomerTag(selected, 'compro') }"
              :color="hasCustomerTag(selected, 'compro') ? 'indigo-1' : 'grey-2'"
              :text-color="hasCustomerTag(selected, 'compro') ? 'indigo-10' : 'blue-grey-8'"
              :icon="hasCustomerTag(selected, 'compro') ? 'star' : 'star_outline'"
              :label="hasCustomerTag(selected, 'compro') ? 'Compró' : 'Marcar Compró'"
              :disable="busy || tagSaving"
              aria-label="Marcar etiqueta Compró"
              @click="toggleCustomerTag('compro')"
            >
              <q-list dense style="min-width: 230px;">
                <q-item
                  v-for="item in customerTagOptions"
                  :key="item.value"
                  clickable
                  @click="toggleCustomerTag(item.value)"
                >
                  <q-item-section side>
                    <q-icon
                      :name="hasCustomerTag(selected, item.value) ? 'check_box' : 'check_box_outline_blank'"
                      :color="hasCustomerTag(selected, item.value) ? 'indigo-8' : 'grey-6'"
                      size="19px"
                    />
                  </q-item-section>
                  <q-item-section>
                    <q-item-label class="text-weight-bold row items-center q-gutter-x-xs">
                      <q-icon :name="item.icon" size="14px" :color="item.value === 'compro' ? 'amber-8' : 'cyan-9'" />
                      <span>{{ item.label }}</span>
                    </q-item-label>
                    <q-item-label caption>{{ item.hint }}</q-item-label>
                  </q-item-section>
                </q-item>
              </q-list>
            </q-btn-dropdown>
            <q-btn
              v-if="needsAdminClaim"
              unelevated
              no-caps
              dense
              color="teal-8"
              text-color="white"
              icon="person"
              label="Atender yo"
              class="action-btn"
              :disable="busy"
              @click="claimAsAdmin"
            />
            <q-btn
              v-if="canToggleBot && !(isMobile && selected.mode === 'bot')"
              unelevated
              no-caps
              dense
              class="action-btn"
              :disable="busy"
              :color="selected.mode === 'bot' ? 'teal-8' : 'blue-grey-1'"
              :text-color="selected.mode === 'bot' ? 'white' : 'blue-grey-9'"
              :icon="selected.mode === 'bot' ? 'person' : 'smart_toy'"
              :label="selected.mode === 'bot' ? 'Atender yo' : (demo || selected.bot_enabled ? 'Activar bot' : 'Elegir modo bot')"
              @click="toggleMode"
            />
            <q-btn
              v-if="selected.status !== 'resolved'"
              outline
              no-caps
              dense
              color="emerald"
              class="action-btn btn-resolve"
              icon="task_alt"
              label="Resolver"
              :disable="busy"
              @click="resolveChat"
            />
            <q-btn
              v-else
              outline
              no-caps
              dense
              color="teal-8"
              class="action-btn"
              icon="refresh"
              label="Reabrir"
              :disable="busy"
              @click="reopenChat"
            />
            <q-btn flat round dense icon="info_outline" color="blue-grey-7" aria-label="Ver detalles del pedido" @click="actionsOpen = false; detailsOpen = true">
              <q-tooltip>Detalles y asignación</q-tooltip>
            </q-btn>
            <q-btn
              v-if="isAdmin && !demo"
              flat
              round
              dense
              icon="delete_outline"
              color="negative"
              aria-label="Eliminar chat"
              :disable="busy"
              @click="confirmDeleteChat"
            >
              <q-tooltip>Eliminar chat</q-tooltip>
            </q-btn>
          </div>
        </header>

        <div class="mode-bar" :class="modeBarClass">
          <q-icon :name="modeBarIcon" size="17px" />
          <div class="mode-copy">
            <strong>{{ modeTitle }}</strong>
            <span v-if="modeHint" class="mode-sep">·</span>
            <span class="mode-hint">{{ modeHint }}</span>
          </div>

          <span v-if="hasCustomerTag(selected, 'compro') && selected.status !== 'resolved'" class="priority-buyer-pill">
            <q-icon name="star" size="13px" class="compro-star" />Cliente comprador · Prioridad
          </span>

          <q-badge
            v-if="assistantIndicator && !(isMobile && canToggleBot && selected.mode === 'bot')"
            outline
            class="indicator-badge"
            :color="selected.bot_indicator === 'interpretation_error' ? 'deep-orange-9' : (selected.mode === 'bot' ? 'deep-purple-8' : 'blue-9')"
          >
            {{ assistantIndicator }}
          </q-badge>

          <q-btn v-if="isMobile && canToggleBot && selected.mode === 'bot'" unelevated no-caps color="teal-8"
                 icon="person" label="Atender yo" :disable="busy" @click="toggleMode" />
          <q-btn
            v-if="needsAdminClaim"
            unelevated
            dense
            no-caps
            color="teal-8"
            icon="person"
            label="Atender yo (Admin)"
            :disable="busy"
            @click="claimAsAdmin"
          />
          <q-btn
            v-if="isMobile && !demo && isAdmin && !selected.is_vendor && !selected.branch_id && selected.status !== 'resolved' && branches.length"
            outline
            dense
            no-caps
            color="deep-orange-9"
            icon="storefront"
            label="Designar"
            :disable="busy"
            @click="actionsOpen = false; detailsOpen = true"
          />

          <form
            v-if="!demo && isAdmin && !selected.is_vendor && !selected.branch_id && selected.status !== 'resolved' && branches.length"
            class="quick-assign"
            @submit.prevent="assignBranch"
          >
            <q-select
              v-model="assignedBranch"
              :options="branches"
              :option-label="opt => opt.etiqueta || opt.nombre"
              option-value="id"
              emit-value
              map-options
              outlined
              dense
              options-dense
              bg-color="white"
              class="quick-assign-select"
              label="Designar sucursal"
            >
              <template #option="scope">
                <q-item v-bind="scope.itemProps">
                  <q-item-section>
                    <q-item-label class="text-weight-medium">{{ scope.opt.etiqueta || scope.opt.nombre }}</q-item-label>
                    <q-item-label v-if="scope.opt.direccion" caption class="text-blue-grey-6">📍 {{ scope.opt.direccion }}</q-item-label>
                  </q-item-section>
                </q-item>
              </template>
            </q-select>
            <q-btn
              type="submit"
              unelevated
              dense
              no-caps
              color="deep-orange-8"
              label="Designar"
              :disable="busy || !assignedBranch"
            />
          </form>
        </div>

        <div
          v-if="selected.order"
          class="order-strip"
          role="button"
          tabindex="0"
          @click="detailsOpen = true"
          @keydown.enter.prevent="detailsOpen = true"
        >
          <span class="order-pill">
            <q-icon name="receipt_long" size="15px" />
            <strong>{{ selected.order.number }}</strong>
          </span>
          <span v-if="selected.order.total" class="order-total">Total: Bs {{ selected.order.total }}</span>
          <span class="order-branch">{{ selected.branch }}</span>
          <q-btn
            flat
            dense
            no-caps
            size="sm"
            icon="content_copy"
            color="teal-9"
            label="Copiar código"
            aria-label="Copiar código de pedido"
            @click.stop="copyOrderNumber(selected.order.number)"
          >
            <q-tooltip>Copiar código para importar en Ventas</q-tooltip>
          </q-btn>
          <q-icon name="chevron_right" size="18px" />
        </div>

        <div ref="messageList" class="message-list" role="log" aria-live="polite" aria-label="Historial de mensajes" @scroll.passive="onMessageListScroll">
          <div v-if="demo" class="demo-divider">CONVERSACIÓN DE EJEMPLO</div>
          <div v-if="selected.before" class="text-center q-mb-sm">
            <q-btn flat dense no-caps size="sm" color="teal-8" icon="history" label="Ver mensajes anteriores" :disable="busy" @click="loadOlder" />
          </div>
          <div v-if="!selected.messages.length" class="inbox-empty">Todavía no hay mensajes en este caso.</div>

          <template v-for="message in selected.messages" :key="message.id">
            <div v-if="message.author === 'system'" class="system-message">
              <span>{{ message.text }} · {{ time(message.at) }}</span>
            </div>
            <div v-else class="message-row" :class="{ outgoing: message.author !== 'customer' }">
              <q-avatar v-if="message.author !== 'note'" class="message-avatar" :class="avatarClasses[message.author]" aria-hidden="true">
                <img v-if="message.author === 'whatsapp_app'" :src="businessAvatar" alt="" draggable="false" />
                <img v-else-if="message.author === 'customer' && avatarFor(selected)" :src="selected.avatar" alt="" referrerpolicy="no-referrer" @error="failedAvatars[selected.id] = selected.avatar">
                <template v-else-if="message.author === 'customer' && selected.initials">{{ selected.initials }}</template>
                <template v-else-if="message.author === 'agent' && message.author_initials">{{ message.author_initials }}</template>
                <q-icon v-else :name="avatarIcons[message.author] || 'person_outline'" />
              </q-avatar>
              <div class="message-bubble" :class="{ 'bot-bubble': message.author === 'bot', 'note-bubble': message.author === 'note' }">
                <div class="bubble-meta">
                  <strong class="author-badge" :class="`author-${message.author}`">{{ message.author_name || authors[message.author] }}</strong>
                  <small>{{ time(message.at) }}{{ messageStatus(message) }}</small>
                </div>
                <div
                  v-if="resolveImageUrl(message.image) && !hiddenImages[message.id]"
                  class="bubble-image-wrap"
                  @click="zoomedImage = resolveImageUrl(message.image)"
                >
                  <img
                    :src="resolveImageUrl(message.image)"
                    alt="Imagen del producto"
                    class="bubble-image"
                    loading="lazy"
                    @error="hiddenImages[message.id] = true"
                  >
                  <span class="bubble-zoom-hint"><q-icon name="zoom_in" size="14px" /></span>
                </div>
                <div v-for="(url, index) in message.images" :key="index" class="bubble-media-box">
                  <div
                    v-if="!hiddenImages[`messenger:${message.id}:${index}`]"
                    class="bubble-image-wrap customer-media-wrap"
                    role="button"
                    tabindex="0"
                    aria-label="Ampliar imagen de Messenger"
                    @click="zoomedImage = url"
                    @keydown.enter.prevent="zoomedImage = url"
                    @keydown.space.prevent="zoomedImage = url"
                  >
                    <img
                      :src="url"
                      alt="Imagen enviada por Messenger"
                      class="bubble-image customer-media-img"
                      loading="lazy"
                      referrerpolicy="no-referrer"
                      @error="hiddenImages[`messenger:${message.id}:${index}`] = true"
                    >
                    <span class="bubble-zoom-hint"><q-icon name="zoom_in" size="14px" /> Ampliar</span>
                  </div>
                  <small v-else>Imagen no disponible</small>
                </div>
                <div v-if="message.media?.url" class="bubble-media-box">
                  <div
                    v-if="message.media.kind === 'image' && !hiddenImages[`m:${message.id}`]"
                    class="bubble-image-wrap customer-media-wrap"
                    @click="zoomedImage = message.media.url"
                  >
                    <img
                      :src="message.media.url"
                      :alt="receivesMessenger ? 'Foto enviada por Messenger' : 'Imagen enviada por WhatsApp'"
                      class="bubble-image customer-media-img"
                      loading="lazy"
                      @error="hiddenImages[`m:${message.id}`] = true"
                    >
                    <span class="bubble-zoom-hint"><q-icon name="zoom_in" size="14px" /> Ampliar</span>
                  </div>
                  <video
                    v-else-if="message.media.kind === 'video'"
                    :src="message.media.url"
                    controls
                    playsinline
                    preload="metadata"
                    class="bubble-video"
                  />
                  <audio
                    v-else-if="message.media.kind === 'audio'"
                    :src="message.media.url"
                    controls
                    preload="metadata"
                    class="bubble-audio"
                  />
                  <a
                    v-else-if="message.media.kind === 'document'"
                    :href="message.media.url"
                    target="_blank"
                    rel="noopener"
                    class="bubble-doc-card"
                  >
                    <q-icon name="description" size="22px" color="teal-8" />
                    <div class="bubble-doc-copy">
                      <strong>{{ message.media.filename || 'Documento adjunto' }}</strong>
                      <span>Abrir documento en nueva pestaña ↗</span>
                    </div>
                  </a>
                </div>
                <div v-if="receivesMessenger && message.interactive?.type === 'messenger_carousel'"
                     class="messenger-carousel" role="region" aria-label="Tarjetas enviadas por Messenger" tabindex="0">
                  <section v-for="(panel, index) in message.interactive.elements" :key="index" class="messenger-panel">
                    <img v-if="panel.image_url?.startsWith('https://')" class="messenger-cover"
                         :src="panel.image_url" alt="" loading="lazy" decoding="async" @error="$event.target.hidden = true" />
                    <strong>{{ panel.title }}</strong>
                    <span>{{ panel.subtitle }}</span>
                    <div v-for="button in panel.buttons" :key="button.payload || button.url" class="messenger-action">
                      <a v-if="button.type === 'web_url' && button.url?.startsWith('https://')" :href="button.url" target="_blank" rel="noopener noreferrer">
                        {{ button.title }} <q-icon name="open_in_new" size="14px" />
                      </a>
                      <template v-else>{{ button.title }}</template>
                    </div>
                  </section>
                </div>
                <p v-else-if="message.author === 'bot'">
                  <template v-for="(part, index) in botTextParts(message.text)" :key="index">
                    <strong v-if="index % 2">{{ part.slice(1, -1) }}</strong>
                    <template v-else>{{ part }}</template>
                  </template>
                </p>
                <p v-else-if="message.text">{{ message.text }}</p>
                <WhatsAppCarousel v-if="message.interactive?.type === 'carousel'" :cards="message.interactive.action.cards" />
                <template v-if="receivesMessenger && message.interactive?.type === 'messenger_buttons'">
                  <div v-for="button in message.interactive.buttons" :key="button.payload" class="messenger-action">{{ button.title }}</div>
                </template>
                <details v-if="interactiveOptions(message.interactive).length" class="bubble-interactive" open>
                  <summary class="interactive-summary">
                    <q-icon name="list_alt" size="15px" />
                    <span>{{ message.interactive?.action?.button || (receivesMessenger ? 'Opciones de Messenger' : 'Opciones enviadas en WhatsApp') }}</span>
                    <span class="interactive-count">{{ interactiveOptions(message.interactive).length }}</span>
                  </summary>
                  <div class="interactive-rows" :class="{ 'messenger-choices': receivesMessenger }">
                    <div v-for="opt in interactiveOptions(message.interactive)" :key="opt.id" class="interactive-row">
                      <q-icon :name="optionIcon(opt.id)" size="16px" class="interactive-row-icon" />
                      <div class="interactive-row-copy">
                        <strong>{{ opt.title }}</strong>
                        <span v-if="opt.description">{{ opt.description }}</span>
                      </div>
                    </div>
                  </div>
                </details>
              </div>
            </div>
          </template>
        </div>

        <div class="composer" :class="{ 'composer-note': composeKind === 'note' }" @paste="pasteImage">
          <div class="composer-bar">
            <div class="composer-modes">
              <q-btn-toggle
                v-model="composeKind"
                no-caps
                unelevated
                dense
                size="sm"
                toggle-color="teal-8"
                toggle-text-color="white"
                color="grey-2"
                text-color="blue-grey-8"
                :options="[{ label: 'Respuesta', value: 'reply' }, { label: 'Nota interna', value: 'note' }]"
              />
              <span class="composer-channel">
                {{ composerHint }}
              </span>
            </div>
            <q-btn
              flat
              dense
              no-caps
              size="sm"
              color="teal-8"
              icon="bolt"
              label="Respuestas rápidas"
              :disable="!canCompose || composeKind === 'note'"
            >
              <q-menu>
                <q-list dense style="max-width: 340px">
                  <q-item v-for="reply in quickReplies" :key="reply.title" v-close-popup clickable @click="insertReply(reply.text)">
                    <q-item-section>
                      <q-item-label class="text-weight-medium">{{ reply.title }}</q-item-label>
                      <q-item-label caption lines="2">{{ reply.text }}</q-item-label>
                    </q-item-section>
                  </q-item>
                </q-list>
              </q-menu>
            </q-btn>
          </div>

          <div v-if="externalReply && attachment" class="attachment-preview">
            <img :src="attachment.url" alt="Vista previa de la imagen">
            <span v-if="photoOnly && draft.trim()" class="photo-hint">Se enviará solo la foto. El texto quedará como borrador.</span>
            <span v-else>{{ attachment.file.name || 'Imagen pegada' }}</span>
            <q-btn flat round dense icon="close" aria-label="Quitar imagen" :disable="busy" @click="clearAttachment" />
          </div>
          <div class="composer-input-row">
            <input v-if="externalReply" ref="imagePicker" type="file" accept="image/jpeg,image/png" hidden @change="chooseImage">
            <q-btn
              v-if="externalReply"
              flat round dense color="teal-8" icon="attach_file" aria-label="Adjuntar imagen"
              :disable="!canCompose" @click="imagePicker?.click()"
            >
              <q-tooltip>Adjuntar imagen (JPG o PNG)</q-tooltip>
            </q-btn>
            <q-input
              ref="composerInput"
              v-model="draft"
              outlined
              dense
              autogrow
              class="composer-field"
              :maxlength="externalReply && !receivesMessenger && attachment ? 1024 : 2000"
              :disable="!canCompose"
              :placeholder="placeholder"
              :aria-label="composeKind === 'note' ? 'Escribir nota interna' : 'Escribir respuesta'"
              @keydown.ctrl.enter.prevent="submit"
              @keydown.meta.enter.prevent="submit"
            />
            <q-btn
              unelevated
              no-caps
              :color="composeKind === 'note' ? 'amber-9' : 'teal-8'"
              class="send-btn"
              :aria-label="sendLabel"
              :icon="composeKind === 'note' ? 'sticky_note_2' : (externalReply || demo ? 'send' : 'save')"
              :label="isMobile ? undefined : sendLabel"
              :disable="!canCompose || (!draft.trim() && !(externalReply && attachment))"
              @click="submit"
            />
          </div>
        </div>
      </section>

      <section v-else class="welcome-panel">
        <div class="welcome-icon"><q-icon name="forum" size="36px" /></div>
        <h2>{{ demo ? 'Elige una conversación' : 'Bandeja de atención' }}</h2>
        <p>{{ demo ? 'Selecciona un caso de prueba en la columna izquierda para simular respuestas y notas.' : 'Selecciona una conversación a la izquierda para revisar los mensajes y responder al cliente.' }}</p>
        <div class="legend-pills">
          <span class="tag-chip tag-tone-new"><span class="tag-dot pulse-dot" />Nuevo · Sin atender</span>
          <span class="tag-chip tag-tone-pending"><span class="tag-dot" />En atención · Por resolver</span>
          <span class="tag-chip tag-tone-resolved"><span class="tag-dot" />Atendido · Resuelto</span>
          <span v-if="isAdmin" class="tag-chip tag-tone-vendor"><span class="tag-dot" />Vendedor · Proveedor</span>
          <span v-if="isAdmin" class="tag-chip tag-unassigned">Por designar</span>
        </div>
      </section>
    </div>

    <SupportAiPanel v-if="!demo && api && isAdmin" v-model="aiPanelOpen" :api="api" @saved="refresh" @open-catalog="aiPanelOpen = false; botCatalogOpen = true" />
    <SupportBotCatalogDialog v-if="!demo && api && isAdmin" v-model="botCatalogOpen" :api="api" />

    <q-dialog v-model="detailsOpen" :position="isMobile ? 'bottom' : 'right'">
      <q-card v-if="selected" class="support-details">
        <q-card-section class="row items-center justify-between q-py-sm">
          <h2>Detalles de atención</h2>
          <q-btn flat round dense icon="close" v-close-popup aria-label="Cerrar detalles" />
        </q-card-section>
        <q-separator />
        <q-card-section>
          <q-badge v-if="demo" color="amber-2" text-color="brown-9" class="q-mb-sm">Ejemplo · no es un pedido real</q-badge>
          <dl>
            <dt>{{ selected.is_vendor ? 'Vendedor' : 'Cliente' }}</dt><dd>{{ selected.name }}</dd>
            <template v-if="selected.is_vendor && selected.vendor_company">
              <dt>Proveedor</dt><dd>{{ selected.vendor_company }}</dd>
            </template>
            <dt>Estado</dt>
            <dd><span class="tag-chip" :class="`tag-tone-${chatTone(selected)}`"><span class="tag-dot" />{{ chatToneLabel(selected) }}</span></dd>
            <template v-if="!selected.is_vendor">
              <dt>Sucursal asignada</dt>
              <dd>
                <span class="tag-chip" :class="!demo && !selected.branch_id ? 'tag-unassigned' : 'tag-branch'">
                  {{ selected.branch }}
                </span>
              </dd>
            </template>
            <dt>Origen</dt><dd>{{ sources[selected.source].label }}</dd>
            <dt>Modo</dt><dd>{{ modeTitle }}</dd>
          </dl>

          <div v-if="canTagSelected" class="detail-tags q-mb-md">
            <div class="detail-tags-title">Etiquetas del cliente</div>
            <div class="row q-gutter-xs">
              <button
                v-for="item in customerTagOptions"
                :key="item.value"
                type="button"
                class="tag-filter-pill"
                :class="[`tag-filter-${item.value}`, { active: hasCustomerTag(selected, item.value) }]"
                :disabled="busy || tagSaving"
                @click="toggleCustomerTag(item.value)"
              >
                <q-icon :name="hasCustomerTag(selected, item.value) ? 'check' : item.icon" size="13px" />
                <span>{{ item.label }}</span>
              </button>
            </div>
          </div>

          <div v-if="selected.order" class="detail-order">
            <div class="row items-center justify-between no-wrap q-gutter-xs">
              <h3 class="q-my-none">{{ selected.order.number }}</h3>
              <q-btn flat dense no-caps size="sm" color="teal-8" icon="content_copy" label="Copiar código" @click="copyOrderNumber(selected.order.number)" />
            </div>
            <p v-for="(item, index) in selected.order.items" :key="item.id ?? index">{{ item.text ?? item }}</p>
            <strong>Total Bs {{ selected.order.total }}</strong>
          </div>
          <p v-else class="text-caption text-blue-grey-6">
            {{ selected.is_vendor ? 'Conversación con proveedor / vendedor (exclusiva de Administración, bot desactivado).' : 'Consulta sin pedido asociado.' }}
          </p>

          <form v-if="!demo && isAdmin && !selected.is_vendor" class="q-mt-md" @submit.prevent="assignBranch">
            <q-select
              v-model="assignedBranch"
              :options="branches"
              :option-label="opt => opt.etiqueta || opt.nombre"
              option-value="id"
              emit-value
              map-options
              outlined
              dense
              label="Sucursal de atención"
            >
              <template #option="scope">
                <q-item v-bind="scope.itemProps">
                  <q-item-section>
                    <q-item-label class="text-weight-medium">{{ scope.opt.etiqueta || scope.opt.nombre }}</q-item-label>
                    <q-item-label v-if="scope.opt.direccion" caption class="text-blue-grey-6">📍 {{ scope.opt.direccion }}</q-item-label>
                  </q-item-section>
                </q-item>
              </template>
            </q-select>
            <q-btn
              class="q-mt-sm full-width"
              type="submit"
              unelevated
              no-caps
              color="teal-8"
              label="Guardar asignación"
              :disable="busy || !assignedBranch || assignedBranch === selected.branch_id"
            />
            <p v-if="error" class="text-negative q-mt-sm" role="alert">{{ error }}</p>
          </form>
        </q-card-section>
      </q-card>
    </q-dialog>

    <q-dialog v-model="createOpen" :persistent="busy">
      <q-card class="support-details">
        <q-form @submit="createCase">
          <q-card-section class="row items-center justify-between q-py-sm">
            <h2>Nuevo caso</h2>
            <q-btn flat round dense icon="close" :disable="busy" v-close-popup aria-label="Cerrar nuevo caso" />
          </q-card-section>
          <q-separator />
          <q-card-section class="q-gutter-md">
            <q-btn-toggle
              v-if="isAdmin"
              v-model="createKind"
              no-caps
              unelevated
              spread
              toggle-color="teal-8"
              :options="[{ label: 'Pedido online', value: 'order' }, { label: 'Consulta directa', value: 'direct' }]"
            />
            <q-input v-if="createKind === 'order'" v-model.trim="orderNumber" outlined dense maxlength="120" label="Número de pedido web o app" :rules="[required]" />
            <template v-else>
              <q-input v-model.trim="customerName" outlined dense maxlength="160" label="Nombre del cliente" :rules="[required]" />
              <q-input v-model.trim="initialMessage" outlined dense autogrow maxlength="2000" label="Consulta del cliente (opcional)" />
              <p class="detail-hint">El caso quedará pendiente de designación a una sucursal.</p>
            </template>
            <div v-if="error" class="text-negative" role="alert">{{ error }}</div>
          </q-card-section>
          <q-card-actions align="right">
            <q-btn flat no-caps label="Cancelar" v-close-popup :disable="busy" />
            <q-btn type="submit" unelevated no-caps color="teal-8" label="Abrir caso" :loading="busy" />
          </q-card-actions>
        </q-form>
      </q-card>
    </q-dialog>

    <q-dialog v-model="zoomOpen">
      <q-card class="zoom-dialog-card">
        <div class="zoom-toolbar">
          <q-btn
            v-if="zoomedImage"
            flat
            dense
            no-caps
            icon="open_in_new"
            color="teal-9"
            label="Abrir original"
            :href="zoomedImage"
            target="_blank"
            rel="noopener noreferrer"
          />
          <q-btn flat round dense icon="close" color="grey-9" v-close-popup aria-label="Cerrar imagen" />
        </div>
        <img v-if="zoomedImage" :src="zoomedImage" alt="Vista ampliada" class="zoom-dialog-img" referrerpolicy="no-referrer">
      </q-card>
    </q-dialog>
  </q-page>
</template>

<script setup>
import { computed, getCurrentInstance, inject, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { copyToClipboard, useQuasar } from 'quasar'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import { useCounterStore } from 'stores/example-store'
import { createDemoConversations, quickReplies } from 'src/features/customer-support/demo'
import { isSupportSoundMuted, playSupportChime, setSupportSoundMuted } from 'src/features/customer-support/sound'
import WhatsAppCarousel from 'src/features/customer-support/WhatsAppCarousel.vue'
import SupportAiPanel from 'src/features/customer-support/SupportAiPanel.vue'
import SupportBotCatalogDialog from 'src/features/customer-support/SupportBotCatalogDialog.vue'

const store = useCounterStore()
const $q = useQuasar()
const route = useRoute()
const router = useRouter()
const api = getCurrentInstance().appContext.config.globalProperties.$axios
const sharedLiveConnected = inject('supportLiveConnected', null)
const sharedSoundMuted = inject('supportSoundMuted', null)
const sharedToggleSound = inject('toggleSupportSound', null)
const localSoundMuted = ref(isSupportSoundMuted())
const soundMuted = computed(() => sharedSoundMuted ? Boolean(sharedSoundMuted.value) : localSoundMuted.value)
const liveConnected = computed(() => Boolean(sharedLiveConnected?.value))
const liveFallback = ref('Puedes usar Actualizar para ver los mensajes recibidos.')

function handleToggleSound () {
  if (sharedToggleSound) {
    sharedToggleSound()
    return
  }
  const next = !localSoundMuted.value
  setSupportSoundMuted(next)
  localSoundMuted.value = next
  if (!next) playSupportChime(true)
}
const demo = ref(false)
const conversations = ref([])
const selectedId = ref(null)
const detail = ref(null)
const search = ref('')
const toolsOpen = ref(false)
const actionsOpen = ref(false)
const supportPage = ref(null)
const mobileViewport = ref(typeof window !== 'undefined' ? window.innerWidth <= 760 : false)
const stickToBottom = ref(true)
let headerResizeObserver = null
function onMessageListScroll () {
  const list = messageList.value
  if (!list) return
  stickToBottom.value = (list.scrollHeight - list.scrollTop - list.clientHeight) < 64
}
function resizeInbox () {
  mobileViewport.value = window.innerWidth <= 760
  const el = supportPage.value?.$el
  const viewport = window.visualViewport
  if (!el) return
  const vw = viewport?.width || window.innerWidth
  const vh = viewport?.height || window.innerHeight
  if (window.innerWidth > 760 || (viewport && viewport.scale !== 1 && vw > 760)) {
    el.style.removeProperty('--inbox-height')
    return
  }
  const offsetTop = viewport?.offsetTop || 0
  const top = Math.max(0, el.getBoundingClientRect().top - offsetTop)
  el.style.setProperty('--inbox-height', Math.max(220, Math.floor(vh - top)) + 'px')
  if (stickToBottom.value && messageList.value) {
    messageList.value.scrollTop = messageList.value.scrollHeight
    requestAnimationFrame(() => {
      if (stickToBottom.value && messageList.value) {
        messageList.value.scrollTop = messageList.value.scrollHeight
      }
    })
  }
}
onMounted(() => {
  resizeInbox()
  window.visualViewport?.addEventListener('resize', resizeInbox)
  window.visualViewport?.addEventListener('scroll', resizeInbox)
  window.addEventListener('resize', resizeInbox)
  const appHeader = document.querySelector('.q-header')
  if (appHeader && typeof ResizeObserver !== 'undefined') {
    headerResizeObserver = new ResizeObserver(() => resizeInbox())
    headerResizeObserver.observe(appHeader)
  }
})
onBeforeUnmount(() => {
  window.visualViewport?.removeEventListener('resize', resizeInbox)
  window.visualViewport?.removeEventListener('scroll', resizeInbox)
  window.removeEventListener('resize', resizeInbox)
  headerResizeObserver?.disconnect()
  headerResizeObserver = null
})
watch(selectedId, () => { actionsOpen.value = toolsOpen.value = false })
const filter = ref('all')
const tagFilter = ref('')
const tagSaving = ref(false)
const branchFilter = ref(null)
const branches = ref([])
const assignedBranch = ref(null)
const page = ref(1)
const lastPage = ref(1)
const loading = ref(false)
const busy = ref(false)
const error = ref('')
const createOpen = ref(false)
const aiPanelOpen = ref(false)
const botCatalogOpen = ref(false)
const createKind = ref('order')
const orderNumber = ref('')
const customerName = ref('')
const initialMessage = ref('')
let listRequest = 0
let detailRequest = 0
let scopeVersion = 0
const drafts = ref({})
const replyAttempts = new Map()
const imagePicker = ref(null)
const attachment = ref(null)
const composeKind = ref('reply')
const detailsOpen = ref(false)
const messageList = ref(null)
const composerInput = ref(null)
const hiddenImages = ref({})
const failedAvatars = ref({})
const avatarFor = chat => chat.avatar && chat.avatar !== failedAvatars.value[chat.id]
const zoomedImage = ref('')
const zoomOpen = computed({
  get: () => Boolean(zoomedImage.value),
  set: val => { if (!val) zoomedImage.value = '' }
})

const isAdmin = computed(() => String(store.user?.id) === '1')
const branchName = computed(() => store.user?.agencia?.nombre || 'Sin sucursal asignada')
const branchFilters = computed(() => [
  { label: 'Todas las sucursales', value: null },
  { label: 'Sin designar (Solo Admin)', value: 0 },
  ...branches.value.map(branch => ({ label: branch.etiqueta || branch.nombre, direccion: branch.direccion, value: branch.id }))
])

const statusTabs = computed(() => [
  { value: 'all', label: 'Todos', dot: false },
  { value: 'pending', label: 'Nuevos', dot: true },
  { value: 'open', label: 'Pendientes', dot: true },
  { value: 'resolved', label: 'Atendidos', dot: true },
  ...(isAdmin.value ? [{ value: 'vendors', label: 'Vendedores', dot: true }] : [])
])

const customerTagOptions = [
  { value: 'compro', label: 'Compró', icon: 'star', hint: 'Ya realizó compra · Prioridad' },
  { value: 'encomienda', label: 'Encomienda', icon: 'inventory_2', hint: 'Envío a otro departamento' }
]

function hasCustomerTag (chat, slug) {
  return Boolean(chat && !chat.is_vendor && Array.isArray(chat.tags) && chat.tags.includes(slug))
}

function selectStatusTab (nextTab) {
  filter.value = nextTab
  if (nextTab === 'vendors') tagFilter.value = ''
}

function toggleTagFilter (slug) {
  tagFilter.value = tagFilter.value === slug ? '' : slug
}

const sources = {
  web: { label: 'Página web', short: 'Web', icon: 'language' },
  app: { label: 'Aplicación móvil', short: 'APK', icon: 'smartphone' },
  direct: { label: 'Consulta directa', short: 'Directa', icon: 'chat' },
  whatsapp: { label: 'WhatsApp', short: 'WhatsApp', icon: 'chat' },
  messenger: { label: 'Messenger', short: 'Messenger', icon: 'chat_bubble_outline' }
}

function chatTone (chat) {
  if (!chat) return 'pending'
  if (chat.is_vendor) return 'vendor'
  if (chat.status === 'resolved') return 'resolved'
  if ((chat.status === 'pending' && chat.mode === 'manual') || chat.unread > 0) return 'new'
  return 'pending'
}

function awaitingHumanReply (chat) {
  if (!chat || chat.status === 'resolved' || chat.mode !== 'manual') return false
  const latest = chat.preview || chat.messages?.[chat.messages.length - 1]
  return latest?.author === 'customer'
}

function chatToneLabel (chat) {
  const tone = chatTone(chat)
  if (tone === 'vendor') return 'Vendedor'
  if (tone === 'resolved') return 'Atendido'
  if (tone === 'new') return 'Nuevo'
  if (chat?.mode === 'bot') return 'En curso · IA'
  if (awaitingHumanReply(chat)) return 'Por responder'
  return 'En atención'
}
const authors = {
  customer: 'Cliente',
  bot: 'Asistente IA',
  agent: 'Personal',
  whatsapp_app: 'Enviado desde WhatsApp Business',
  note: 'Nota interna'
}
const businessAvatar = `${import.meta.env.BASE_URL}icons/favicon-96x96.png`
const avatarClasses = { customer: 'customer-avatar', agent: 'agent-avatar', bot: 'bot-avatar', whatsapp_app: 'business-avatar' }
const avatarIcons = { agent: 'support_agent', bot: 'smart_toy' }
const selected = computed(() => demo.value ? conversations.value.find(chat => chat.id === selectedId.value) : detail.value)
const isMobile = computed(() => mobileViewport.value || $q.screen.width <= 760)
const canToggleBot = computed(() => {
  const chat = selected.value
  return chat && !chat.is_vendor && (!receivesMessenger.value || chat.bot_enabled || chat.mode === 'bot') &&
    chat.status !== 'resolved' && (demo.value || isAdmin.value || chat.mode === 'bot' || chat.branch_id)
})
const externalReply = computed(() => !demo.value && composeKind.value === 'reply' && ['whatsapp', 'messenger'].includes(selected.value?.source))
const receivesMessenger = computed(() => selected.value?.source === 'messenger')
const photoOnly = computed(() => externalReply.value && receivesMessenger.value && Boolean(attachment.value))
const whatsappStates = {
  sending: 'Enviando…',
  accepted: 'Aceptado por WhatsApp',
  failed: 'Envío rechazado',
  unknown: 'Sin confirmar'
}

function shortBranch (name) {
  const clean = String(name || '').trim()
  if (clean.length <= 22) return clean
  const paren = clean.match(/\(([^)]+)\)/)
  if (paren && paren[1].length <= 22) return paren[1]
  return `${clean.slice(0, 20)}…`
}

function botTextParts (text) {
  return String(text || '').split(/(\*[^*\n]+\*)/g)
}

function cleanPreview (text) {
  return String(text || '').replace(/\*([^*\n]+)\*/g, '$1').trim()
}

function resolveImageUrl (image) {
  if (!image || typeof image !== 'string') return ''
  if (/^https?:\/\//i.test(image) || image.startsWith('/')) return image
  const base = api?.defaults?.baseURL || import.meta.env.VITE_API_BACK || window.location.origin
  try {
    return new URL('../images/' + encodeURIComponent(image), base).href
  } catch {
    return ''
  }
}

function optionIcon (id) {
  if (id === 'support:greet:more' || String(id).startsWith('support:next:')) return 'more_horiz'
  if (id === 'support:menu:4') return 'support_agent'
  if (String(id).startsWith('support:price:')) return 'sell'
  if (String(id).startsWith('support:stock:')) return 'inventory_2'
  if (id === 'support:product:pharmacist') return 'medical_services'
  if (id === 'support:product:hours' || id === 'support:greet:hours') return 'schedule'
  if (id === 'support:product:promotions') return 'local_offer'
  if (id === 'support:greet:products' || String(id).startsWith('support:prod:')) return 'medication'
  if (id === 'support:greet:complaints') return 'support_agent'
  if (String(id).startsWith('support:menu:')) return 'menu'
  return 'storefront'
}

function interactiveOptions (interactive) {
  if (!interactive || !interactive.action) return []
  if (interactive.type === 'button' && Array.isArray(interactive.action.buttons)) {
    return interactive.action.buttons.map(btn => ({
      id: btn?.reply?.id || '',
      title: btn?.reply?.title || '',
      description: ''
    })).filter(o => o.id && o.title)
  }
  if (interactive.type === 'list' && Array.isArray(interactive.action.sections)) {
    return interactive.action.sections.flatMap(sec => sec.rows || []).map(row => ({
      id: row?.id || '',
      title: row?.title || '',
      description: row?.description || ''
    })).filter(o => o.id && o.title)
  }
  return []
}

function messageStatus (message) {
  if (message.messenger_state) {
    const states = { accepted: 'Aceptado por Messenger', failed: 'No enviado', cancelled: 'Envío cancelado', sending: 'Enviando por Messenger', unknown: 'Sin confirmar · Revisa Messenger antes de reenviar' }
    return ' · ' + (states[message.messenger_state] || 'Sin confirmar')
  }
  if (message.whatsapp_state && whatsappStates[message.whatsapp_state]) return ' · ' + whatsappStates[message.whatsapp_state]
  if (message.author === 'agent') return demo.value ? ' · Simulado' : ' · Guardado'
  return ''
}

const draftKey = computed(() => `${selectedId.value}:${composeKind.value}`)
const draft = computed({ get: () => drafts.value[draftKey.value] || '', set: value => { drafts.value[draftKey.value] = value } })
const composerHint = computed(() => {
  if (composeKind.value === 'note') return 'Privada para el equipo y Admin'
  if (demo.value) return 'Modo simulación'
  if (!externalReply.value) return 'Registro interno'
  if (selected.value?.is_vendor) return 'Se enviará al WhatsApp del vendedor'
  return receivesMessenger.value ? 'Se enviará por Messenger' : 'Se enviará al WhatsApp del cliente'
})
const sendLabel = computed(() => {
  if (composeKind.value === 'note') return 'Añadir nota'
  if (demo.value) return 'Simular respuesta'
  if (!externalReply.value) return 'Guardar respuesta'
  if (photoOnly.value) return 'Enviar foto por Messenger'
  return receivesMessenger.value ? 'Enviar por Messenger' : 'Enviar por WhatsApp'
})
const needsAdminClaim = computed(() => !demo.value && isAdmin.value && !selected.value?.is_vendor && !selected.value?.branch_id &&
  selected.value?.status === 'pending' && selected.value?.mode === 'manual')
const canCompose = computed(() => !busy.value && selected.value && selected.value.status !== 'resolved' &&
  (composeKind.value === 'note' || (selected.value.mode === 'manual' &&
    (demo.value || isAdmin.value || Boolean(selected.value.branch_id)))))
const canTagSelected = computed(() => Boolean(selected.value) && !selected.value.is_vendor &&
  (demo.value || isAdmin.value || Boolean(selected.value.branch_id)))

const modeBarClass = computed(() => {
  if (selected.value?.is_vendor) return 'mode-vendor'
  if (selected.value?.status === 'resolved') return 'mode-resolved'
  if (selected.value?.mode === 'bot') return 'mode-bot'
  if (!demo.value && !selected.value?.branch_id && selected.value?.status === 'pending') return 'mode-unassigned'
  return 'mode-manual'
})

const modeBarIcon = computed(() => {
  if (selected.value?.is_vendor) return 'local_shipping'
  if (selected.value?.status === 'resolved') return 'task_alt'
  if (selected.value?.mode === 'bot') return 'smart_toy'
  if (!demo.value && !selected.value?.branch_id && selected.value?.status === 'pending') return 'alt_route'
  return 'support_agent'
})

const modeTitle = computed(() => {
  if (selected.value?.is_vendor) return selected.value.status === 'resolved' ? 'Chat con Vendedor · Resuelto' : 'Chat con Vendedor · Bot desactivado'
  if (selected.value?.status === 'resolved') return 'Atención resuelta'
  if (selected.value?.mode === 'bot' && selected.value.bot_enabled) return 'Bot / IA activa'
  if (!demo.value && !selected.value?.branch_id && selected.value?.status === 'pending') return 'Pendiente de atención'
  if (!demo.value && !selected.value?.branch_id) return 'Atención de Administración'
  if (selected.value?.mode === 'bot') return demo.value ? 'Modo bot · simulación' : 'Modo bot guardado'
  return 'Atención del personal'
})

const assistantIndicator = computed(() => {
  if (demo.value || selected.value?.is_vendor || selected.value?.status === 'resolved' || !['whatsapp', 'messenger'].includes(selected.value?.source)) return ''
  const indicators = {
    automatic: 'Atención automática',
    ai: 'Asistencia con IA',
    waiting: 'Esperando al cliente',
    human: 'Atención humana',
    interpretation_error: 'Error de interpretación'
  }
  return indicators[selected.value.bot_indicator] || (selected.value.mode === 'bot' && selected.value.bot_enabled ? indicators.automatic : '')
})

const modeHint = computed(() => {
  if (selected.value?.is_vendor) {
    if (selected.value.status === 'resolved') return 'Reabre la conversación si necesitas continuar con el proveedor.'
    return selected.value.vendor_company
      ? `Proveedor: ${selected.value.vendor_company} · La IA nunca responde en este chat.`
      : 'Conversación con proveedor · La IA nunca responde en este chat.'
  }
  if (selected.value?.status === 'resolved') return 'Reabre el caso si necesitas continuar.'
  if (selected.value?.bot_handoff_reason) return selected.value.bot_handoff_reason
  if (selected.value?.mode === 'bot' && selected.value.bot_enabled) return 'Responde automáticamente. Pulsa «Atender yo» para intervenir.'
  if (receivesMessenger.value) return 'Responde por Messenger dentro de las 24 horas del último mensaje del cliente.'
  if (!demo.value && !selected.value?.branch_id && selected.value?.status === 'pending') return 'Puedes responder directo como Admin o designar una sucursal.'
  if (!demo.value && !selected.value?.branch_id) return 'Solo visible para Administración hasta que designes una sucursal.'
  if (selected.value?.mode === 'bot') return demo.value ? 'Pulsa «Atender yo» para responder manualmente.' : 'Pasa a modo manual para responder.'
  return demo.value ? 'Escribe para simular tu respuesta.' : 'Listo para responder al cliente.'
})

const placeholder = computed(() => {
  if (isMobile.value) {
    if (selected.value?.status === 'resolved') return 'Reabre el chat para escribir'
    if (composeKind.value === 'note') return 'Nota interna…'
    if (selected.value?.mode === 'bot') return 'Pulsa «Atender yo»'
    return 'Escribe un mensaje…'
  }
  if (selected.value?.status === 'resolved') return 'Reabre la atención para escribir…'
  if (composeKind.value === 'note') return 'Escribe una nota interna para el equipo… (Ctrl + Enter)'
  if (selected.value?.is_vendor) return 'Escribe tu mensaje para el vendedor… (Ctrl + Enter para enviar)'
  if (receivesMessenger.value && selected.value.mode === 'manual') return 'Escribe o pega una foto con Ctrl + V…'
  if (!demo.value && !selected.value?.branch_id && !isAdmin.value) return 'Primero designa una sucursal arriba para habilitar la respuesta…'
  if (selected.value?.mode === 'bot') return 'Pulsa «Atender yo» arriba para escribir al cliente…'
  if (!demo.value && !selected.value?.branch_id && isAdmin.value) return 'Escribe tu respuesta como Administrador (o designa una sucursal arriba)…'
  return 'Escribe tu mensaje para el cliente… (Ctrl + Enter para enviar)'
})

const normalize = value => String(value || '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
function matchesFilterTab (chat, currentFilter) {
  if (currentFilter === 'all') return true
  if (currentFilter === 'vendors') return Boolean(chat.is_vendor)
  return !chat.is_vendor && chat.status === currentFilter
}
function matchesTagFilter (chat, currentTag) {
  if (!currentTag) return true
  return hasCustomerTag(chat, currentTag)
}
function searchableChatText (chat) {
  const tagWords = (Array.isArray(chat?.tags) ? chat.tags : []).map(t => t === 'compro' ? 'compro' : t).join(' ')
  return `${chat.name} ${chat.vendor_company || ''} ${chat.order?.number || ''} ${tagWords}`
}
function phoneSearch () {
  const input = (search.value || '').replace(/[\u200B-\u200F\u202A-\u202E\u2066-\u2069\u00A0\u202F]+/g, ' ').trim()
  if (!input || !/^\+?[\d\s().-]+$/.test(input)) return ''
  const digits = input.replace(/\D/g, '').replace(/^00591/, '591')
  return digits.length >= 4 && digits.length <= 15 ? digits.replace(/^591(?=\d{4,8}$)/, '') : ''
}
const filtered = computed(() => {
  if (!demo.value) return conversations.value
  return conversations.value.filter(chat => matchesFilterTab(chat, filter.value) &&
    matchesTagFilter(chat, tagFilter.value) &&
    (normalize(searchableChatText(chat)).includes(normalize(search.value)) ||
      (phoneSearch() && chat.customer_phone?.replace(/\D/g, '').includes(phoneSearch()))))
    .sort((a, b) => lastMessage(b).at - lastMessage(a).at)
})
const lastMessage = chat => chat.preview || chat.messages?.[chat.messages.length - 1]
function previewText (chat) {
  const last = lastMessage(chat)
  const photo = last?.image || last?.images?.length || last?.media?.kind === 'image'
  return cleanPreview(last?.text) || (photo ? '📷 Imagen' : chat.order?.number || 'Sin mensajes')
}
const time = at => new Date(at).toLocaleTimeString('es-BO', { hour: '2-digit', minute: '2-digit' })
const required = value => !!value?.trim() || 'Completa este campo.'

async function copyOrderNumber (number) {
  if (!number) return
  try {
    await copyToClipboard(String(number))
    $q.notify({ type: 'positive', message: `Código ${number} copiado al portapapeles` })
  } catch {
    $q.notify({ type: 'warning', message: `No se pudo copiar automáticamente: ${number}` })
  }
}

function showError (failure) {
  const status = failure.response?.status
  if (status === 404) error.value = 'El caso o pedido no existe o ya no está disponible para tu sucursal.'
  else if (status === 403) error.value = 'Tu cuenta no tiene permiso para realizar esta acción.'
  else if (status === 503 && failure.config?.url?.endsWith('/messenger-replies')) error.value = 'Revisa la página y el token de Messenger.'
  else if (status === 422) error.value = failure.response.data.message || 'Revisa los datos del caso.'
  else error.value = 'No se pudo conectar con la bandeja. Intenta actualizar en unos momentos.'
}

async function loadCases () {
  if (demo.value || !api || !store.user?.id) return
  const version = scopeVersion
  const requestId = ++listRequest
  loading.value = true
  try {
    const params = { page: page.value }
    if (filter.value !== 'all') params.status = filter.value
    if (filter.value !== 'vendors' && tagFilter.value) params.tag = tagFilter.value
    if (search.value?.trim()) params.search = search.value.trim()
    if (isAdmin.value && filter.value !== 'vendors' && branchFilter.value !== null) params.branch = branchFilter.value
    const { data } = await api.get('support/cases', { params })
    if (requestId !== listRequest || version !== scopeVersion) return
    conversations.value = data.data
    lastPage.value = data.last_page || 1
    if (page.value > lastPage.value) page.value = lastPage.value
    if (selectedId.value && detail.value) {
      const summary = data.data.find(item => item.id === selectedId.value)
      if (summary) detail.value = { ...detail.value, ...summary, order: detail.value.order || summary.order }
    }
  } catch (failure) {
    if (requestId === listRequest && version === scopeVersion) showError(failure)
  } finally {
    if (requestId === listRequest && version === scopeVersion) loading.value = false
  }
}

async function loadBranches () {
  if (!api || !isAdmin.value) return
  const version = scopeVersion
  try {
    const { data } = await api.get('support/branches')
    if (version === scopeVersion && isAdmin.value) branches.value = data
  } catch {
    // El filtro por sucursal queda con las opciones básicas si falla esta consulta auxiliar.
  }
}

function setDetail (data) {
  detail.value = data
  assignedBranch.value = data.branch_id
  const index = conversations.value.findIndex(item => item.id === data.id)
  if (index !== -1) conversations.value[index] = { ...conversations.value[index], ...data }
}

async function loadDetail (id, silent = false) {
  if (demo.value || !api) return
  const version = scopeVersion
  const requestId = ++detailRequest
  if (!silent) busy.value = true
  try {
    const { data } = await api.get(`support/cases/${id}`)
    if (requestId === detailRequest && version === scopeVersion) setDetail(data)
  } catch (failure) {
    if (requestId !== detailRequest || version !== scopeVersion) return
    if (failure.response?.status === 404) {
      clearSelection()
      loadCases()
    }
    showError(failure)
  } finally {
    if (!silent && requestId === detailRequest && version === scopeVersion) busy.value = false
  }
}

function refresh () {
  error.value = ''
  loadBranches()
  loadCases()
  if (selectedId.value) loadDetail(selectedId.value)
}

function refreshFromToolbar () {
  refresh()
  if (!demo.value) window.dispatchEvent(new CustomEvent('support-summary-refresh'))
}

function clearSelection () {
  detailRequest++
  selectedId.value = null
  detail.value = null
  detailsOpen.value = false
}

function confirmDeleteChat () {
  const chat = selected.value
  if (!chat || demo.value || !isAdmin.value) return
  $q.dialog({
    title: 'Eliminar chat',
    message: `Se eliminará la conversación con ${chat.name} y todos sus mensajes. Esta acción es permanente.`,
    cancel: { label: 'Cancelar', flat: true },
    ok: { label: 'Eliminar chat', color: 'negative' }
  }).onOk(() => {
    const id = chat.id
    runAction(() => api.delete(`support/cases/${id}`), () => {
      Object.keys(drafts.value).forEach(key => {
        if (key.startsWith(`${id}:`)) delete drafts.value[key]
      })
      replyAttempts.delete(`${id}:reply`)
      conversations.value = conversations.value.filter(item => item.id !== id)
      if (selectedId.value === id) clearSelection()
    })
  })
}

async function runAction (request, apply) {
  const version = scopeVersion
  detailRequest++
  busy.value = true
  error.value = ''
  try {
    const { data } = await request()
    if (version === scopeVersion) {
      apply(data)
      if (!liveConnected.value) {
        loadCases()
        window.dispatchEvent(new CustomEvent('support-summary-refresh'))
      }
    }
  } catch (failure) {
    if (version !== scopeVersion) return
    if (failure.response?.status === 404 && !createOpen.value) {
      clearSelection()
      loadCases()
    }
    showError(failure)
  } finally {
    if (version === scopeVersion) busy.value = false
  }
}

function openCreate () {
  error.value = ''
  createKind.value = 'order'
  orderNumber.value = ''
  customerName.value = ''
  initialMessage.value = ''
  createOpen.value = true
}

function createCase () {
  const payload = createKind.value === 'order'
    ? { order_number: orderNumber.value }
    : { customer_name: customerName.value, message: initialMessage.value || null }
  runAction(() => api.post('support/cases', payload), data => {
    createOpen.value = false
    selectedId.value = data.id
    composeKind.value = 'reply'
    setDetail(data)
  })
}

function changeState (action, id = selectedId.value) {
  runAction(() => api.patch(`support/cases/${id}`, { action }), data => {
    if (selectedId.value === id) setDetail(data)
  })
}

function assignBranch () {
  const id = selectedId.value
  runAction(() => api.patch(`support/cases/${id}/branch`, { agencia_id: assignedBranch.value }), data => {
    if (selectedId.value === id) setDetail(data)
  })
}

async function toggleCustomerTag (slug) {
  const chat = selected.value
  if (!chat || !canTagSelected.value || tagSaving.value) return
  const current = Array.isArray(chat.tags) ? [...chat.tags] : []
  const nextTags = current.includes(slug)
    ? current.filter(item => item !== slug)
    : customerTagOptions.map(o => o.value).filter(v => v === slug || current.includes(v))

  if (demo.value) {
    chat.tags = nextTags
    return
  }

  const id = chat.id
  const version = scopeVersion
  tagSaving.value = true
  error.value = ''
  try {
    const { data } = await api.patch(`support/cases/${id}/tags`, { tags: nextTags })
    if (version === scopeVersion) {
      if (selectedId.value === id) setDetail(data)
      if (tagFilter.value && !matchesTagFilter(data, tagFilter.value)) {
        loadCases()
      }
    }
  } catch (failure) {
    if (version === scopeVersion) showError(failure)
  } finally {
    if (version === scopeVersion) tagSaving.value = false
  }
}

function loadOlder () {
  const id = selectedId.value
  const before = detail.value?.before
  if (!before) return
  const top = messageList.value
  const offset = top?.scrollHeight - top?.scrollTop
  runAction(() => api.get(`support/cases/${id}`, { params: { before } }), async data => {
    if (selectedId.value !== id || !detail.value) return
    detail.value.messages = [...data.messages, ...detail.value.messages]
    detail.value.before = data.before
    await nextTick()
    if (messageList.value === top && top) top.scrollTop = top.scrollHeight - offset
  })
}

function reset () {
  scopeVersion++
  listRequest++
  detailRequest++
  demo.value = false
  conversations.value = []
  clearSelection()
  drafts.value = {}
  replyAttempts.clear()
  search.value = ''
  filter.value = 'all'
  tagFilter.value = ''
  tagSaving.value = false
  page.value = 1
  lastPage.value = 1
  branchFilter.value = null
  loading.value = false
  busy.value = false
  createOpen.value = false
  error.value = ''
  composeKind.value = 'reply'
}

function startDemo () {
  reset()
  conversations.value = createDemoConversations(branchName.value)
  demo.value = true
}

function leaveDemo () {
  $q.dialog({
    title: 'Salir de la demostración',
    message: 'Se borrarán las respuestas, notas y borradores de ejemplo.',
    cancel: { label: 'Seguir probando', flat: true },
    ok: { label: 'Salir', color: 'teal-8' }
  }).onOk(() => {
    reset()
    refresh()
  })
}

function selectChat (chat) {
  if (busy.value) return
  error.value = ''
  selectedId.value = chat.id
  composeKind.value = 'reply'
  if (demo.value) {
    chat.unread = 0
  } else {
    detail.value = null
    loadDetail(chat.id)
  }
}

function append (chat, author, text) {
  chat.messages.push({ id: `${chat.id}-${chat.messages.length}-${Date.now()}`, author, text, at: Date.now() })
}

function claimAsAdmin () {
  const chat = selected.value
  if (!chat || demo.value || chat.status === 'resolved') return
  actionsOpen.value = false
  runAction(() => api.patch(`support/cases/${chat.id}`, { action: 'manual' }), async data => {
    if (selectedId.value === chat.id) {
      setDetail(data)
      await nextTick()
      composerInput.value?.focus()
    }
  })
}

function toggleMode () {
  const chat = selected.value
  if (!chat || chat.status === 'resolved') return
  actionsOpen.value = false
  if (!demo.value) {
    if (chat.mode === 'bot') {
      runAction(() => api.patch(`support/cases/${chat.id}`, { action: 'manual' }), async data => {
        if (selectedId.value === chat.id) {
          setDetail(data)
          await nextTick()
          composerInput.value?.focus()
        }
      })
    } else {
      const enabled = chat.bot_enabled
      $q.dialog({
        title: enabled ? (receivesMessenger.value ? 'Activar bot de Messenger' : 'Activar bot de WhatsApp') : 'Elegir modo bot',
        message: enabled ? 'El bot responderá a los próximos mensajes de este chat.' : 'Se guardará este modo. Las respuestas automáticas están pendientes.',
        cancel: { label: 'Cancelar', flat: true },
        ok: { label: enabled ? 'Activar bot' : 'Guardar modo', color: 'teal-8' }
      }).onOk(() => changeState('bot', chat.id))
    }
    return
  }
  if (chat.mode === 'bot') {
    chat.mode = 'manual'
    chat.status = 'open'
    append(chat, 'system', 'Tomaste la atención. Bot pausado (simulación)')
  } else {
    $q.dialog({
      title: 'Activar bot en esta conversación',
      message: 'Dejarás la atención manual. En esta demostración no se generarán respuestas automáticas.',
      cancel: { label: 'Cancelar', flat: true },
      ok: { label: 'Activar bot', color: 'teal-8' }
    }).onOk(() => {
      if (!demo.value || !conversations.value.includes(chat) || chat.status === 'resolved') return
      chat.mode = 'bot'
      append(chat, 'system', 'Modo bot activado (simulación)')
    })
  }
}

function resolveChat () {
  const chat = selected.value
  if (!chat) return
  actionsOpen.value = false
  $q.dialog({
    title: 'Resolver atención',
    message: 'Podrás reabrir el caso para continuar.',
    cancel: { label: 'Cancelar', flat: true },
    ok: { label: 'Resolver', color: 'teal-8' }
  }).onOk(() => {
    if (!demo.value) {
      changeState('resolve', chat.id)
      return
    }
    if (!demo.value || !conversations.value.includes(chat)) return
    chat.status = 'resolved'
    chat.mode = 'manual'
    append(chat, 'system', 'Atención resuelta (simulación)')
  })
}

function reopenChat () {
  if (!selected.value) return
  actionsOpen.value = false
  if (!demo.value) {
    changeState('reopen')
    return
  }
  selected.value.status = 'open'
  selected.value.mode = 'manual'
  append(selected.value, 'system', 'Atención reabierta en modo manual (simulación)')
}

function insertReply (text) {
  if (!canCompose.value || composeKind.value !== 'reply') return
  draft.value = `${draft.value}${draft.value ? '\n' : ''}${text}`.slice(0, 2000)
}

function submit () {
  const file = externalReply.value ? attachment.value?.file : null
  if (!canCompose.value || (!draft.value.trim() && !file)) return
  const id = selectedId.value
  const key = draftKey.value
  const author = composeKind.value === 'note' ? 'note' : 'agent'
  const text = photoOnly.value ? '' : draft.value.trim().slice(0, 2000)
  if (externalReply.value) {
    if (file && [...text].length > 1024) {
      error.value = 'El texto de una imagen admite hasta 1024 caracteres.'
      return
    }
    const previous = replyAttempts.get(key)
    const requestId = previous?.text === text && previous.file === file ? previous.id : globalThis.crypto.randomUUID()
    replyAttempts.set(key, { text, file, id: requestId })
    const payload = { text, request_id: requestId }
    let body = payload
    if (file) {
      body = new FormData()
      body.append('text', text)
      body.append('request_id', requestId)
      body.append('image', file)
    }
    const channel = selected.value.source
    runAction(() => api.post(`support/cases/${id}/${channel}-replies`, body), message => {
      replyAttempts.delete(key)
      const state = message.messenger_state || message.whatsapp_state
      if (message.messenger_error || message.whatsapp_error) error.value = message.messenger_error || message.whatsapp_error
      if (state !== 'failed' && !(channel === 'messenger' && file)) delete drafts.value[key]
      if (selectedId.value !== id || !detail.value) return
      if (file && state !== 'failed' && attachment.value?.file === file) clearAttachment()
      const index = detail.value.messages.findIndex(item => item.id === message.id)
      if (index === -1) detail.value.messages.push(message)
      else detail.value.messages[index] = message
      if (state === 'accepted' && detail.value.status === 'pending') detail.value.status = 'open'
    })
    return
  }
  if (!demo.value) {
    runAction(() => api.post(`support/cases/${id}/messages`, { author, text }), message => {
      delete drafts.value[key]
      if (selectedId.value !== id || !detail.value) return
      detail.value.messages.push(message)
      if (author === 'agent' && detail.value.status === 'pending') detail.value.status = 'open'
    })
    return
  }
  append(selected.value, author, text)
  draft.value = ''
}

async function copyCustomerPhone () {
  try {
    await copyToClipboard(selected.value.customer_phone)
    $q.notify({ type: 'positive', message: 'Número copiado.' })
  } catch {
    $q.notify({ type: 'warning', message: 'No se pudo copiar el número.' })
  }
}

function clearAttachment () {
  if (attachment.value) URL.revokeObjectURL(attachment.value.url)
  attachment.value = null
}

function attachImage (file) {
  if (!externalReply.value || !canCompose.value || !file) return
  if (!['image/jpeg', 'image/png'].includes(file.type) || file.size > 5 * 1024 * 1024) {
    error.value = 'Adjunta una imagen JPG o PNG de hasta 5 MB.'
    return
  }
  clearAttachment()
  attachment.value = { file, url: URL.createObjectURL(file) }
  error.value = ''
}

function chooseImage (event) {
  attachImage(event.target.files?.[0])
  event.target.value = ''
}

function pasteImage (event) {
  if (!externalReply.value || !canCompose.value) return
  const file = Array.from(event.clipboardData?.files || []).find(item => item.type.startsWith('image/'))
  if (!file) return
  event.preventDefault()
  attachImage(file)
}

watch(selectedId, clearAttachment, { flush: 'sync' })
onBeforeUnmount(clearAttachment)

watch([selectedId, () => lastMessage({ messages: selected.value?.messages })?.id], async () => {
  stickToBottom.value = true
  await nextTick()
  if (messageList.value) messageList.value.scrollTop = messageList.value.scrollHeight
})

watch(() => [store.user?.id, store.user?.agencia_id], () => {
  reset()
  branches.value = []
  refresh()
}, { immediate: true })

watch([search, filter, tagFilter, branchFilter], () => {
  if (page.value === 1) loadCases()
  else page.value = 1
})
watch(page, loadCases)

let scheduleLiveSync = null
watch([busy, loading], () => scheduleLiveSync?.())

function applyLiveChange ({ id, case: chat, messages }) {
  if (chat && selectedId.value === id && detail.value) {
    const current = detail.value
    const merged = new Map(current.messages.map(message => [message.id, message]))
    for (const message of messages) merged.set(message.id, message)
    setDetail({
      ...current,
      ...chat,
      order: current.order || chat.order,
      messages: [...merged.values()].sort((a, b) => a.id - b.id)
    })
  } else if (!chat && selectedId.value === id) {
    clearSelection()
  }

  const existing = conversations.value.find(item => item.id === id)
  const matching = chat && matchesFilterTab(chat, filter.value) &&
    matchesTagFilter(chat, tagFilter.value) &&
    (!isAdmin.value || filter.value === 'vendors' || branchFilter.value === null || (Number(chat.branch_id) || 0) === Number(branchFilter.value)) &&
    (normalize(searchableChatText(chat)).includes(normalize(search.value?.trim())) || (existing && phoneSearch()))
  if (!existing && (!matching || page.value > 1)) return
  const rows = conversations.value.filter(item => item.id !== id)
  if (matching) rows.push(chat)
  conversations.value = rows.sort((a, b) => Date.parse(b.at) - Date.parse(a.at) || b.id - a.id).slice(0, 25)
}

watch(() => route.query.case, caseParam => {
  const numericId = Number.parseInt(caseParam, 10)
  if (numericId > 0 && !demo.value && store.user?.id) {
    selectedId.value = numericId
    composeKind.value = 'reply'
    loadDetail(numericId)
    router.replace({ path: route.path, query: {} }).catch(() => {})
  }
}, { immediate: true })

watch([() => store.user?.id, demo],
  ([userId, isDemo], _previous, onCleanup) => {
    if (!api || !userId || isDemo) return

    const changed = new Set()
    const pendingChanges = []
    let active = true
    let catchUp = false
    let timer
    let syncing = false

    function schedule () {
      if (active && !busy.value && !loading.value && !syncing) {
        for (const change of pendingChanges.splice(0)) applyLiveChange(change)
      }
      if (!active || timer || syncing || busy.value || (!catchUp && !changed.size)) return
      timer = setTimeout(async () => {
        timer = undefined
        if (!active || busy.value) return
        const id = selectedId.value
        const syncDetail = id !== null && (catchUp || changed.has(Number(id)))
        catchUp = false
        changed.clear()
        syncing = true
        try {
          await Promise.all([loadCases(), syncDetail && loadDetail(id, true)])
        } finally {
          syncing = false
          schedule()
        }
      }, 300)
    }

    function onMessagesUpdated (e) {
      if (Array.isArray(e?.detail?.changes)) {
        // Los eventos no contienen teléfonos. Solo el servidor puede evaluar este filtro.
        if (phoneSearch()) {
          for (const change of e.detail.changes) changed.add(Number(change.id))
        }
        pendingChanges.push(...e.detail.changes)
        schedule()
        return
      }
      const ids = e?.detail?.ids
      if (Array.isArray(ids) && ids.length) {
        ids.forEach(id => changed.add(Number(id)))
      } else {
        catchUp = true
      }
      schedule()
    }

    window.addEventListener('support-messages-updated', onMessagesUpdated)
    scheduleLiveSync = schedule

    onCleanup(() => {
      active = false
      clearTimeout(timer)
      scheduleLiveSync = null
      window.removeEventListener('support-messages-updated', onMessagesUpdated)
    })
  }, { immediate: true })

onBeforeRouteLeave(() => {
  if (!Object.values(drafts.value).some(value => value.trim())) return true
  return new Promise(resolve => {
    $q.dialog({
      title: 'Hay borradores pendientes',
      message: 'Al salir se descartará el texto que aún no guardaste.',
      cancel: { label: 'Quedarme', flat: true },
      ok: { label: 'Salir', color: 'teal-8' }
    }).onOk(() => resolve(true)).onCancel(() => resolve(false)).onDismiss(() => resolve(false))
  })
})
</script>

<style scoped>
.support-page {
  display: flex;
  flex-direction: column;
  height: calc(100dvh - 54px);
  min-height: 540px;
  padding: 8px 12px 10px;
  background: #f1f5f9;
  color: #1e293b;
  overflow: hidden;
}

h1, h2, h3, p { margin: 0; }
h1 { font-size: 16px; line-height: 1.2; font-weight: 700; letter-spacing: -.3px; color: #0f172a; }
h2 { font-size: 17px; line-height: 1.3; font-weight: 700; color: #0f172a; }
h3 { font-size: 14px; line-height: 1.35; font-weight: 700; }

/* Barra superior minimalista */
.support-topbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  min-height: 38px;
  margin-bottom: 8px;
  padding: 0 2px;
  flex-shrink: 0;
}
.topbar-left {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
  flex-wrap: wrap;
}
.brand-mark {
  display: grid;
  place-items: center;
  width: 28px;
  height: 28px;
  border-radius: 8px;
  background: #ccfbf1;
  color: #0f766e;
}
.scope-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 3px 9px;
  border-radius: 999px;
  font-size: 11.5px;
  font-weight: 600;
}
.scope-admin { background: #e0e7ff; color: #3730a3; border: 1px solid #c7d2fe; }
.scope-branch { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }

.live-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 2px 8px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 600;
  cursor: default;
}
.live-dot { width: 7px; height: 7px; border-radius: 50%; }
.live-on { background: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; }
.live-on .live-dot { background: #10b981; box-shadow: 0 0 0 2px #a7f3d080; }
.live-idle { background: #f8fafc; color: #64748b; border: 1px solid #e2e8f0; }
.live-idle .live-dot { background: #94a3b8; }
.live-demo { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
.live-demo .live-dot { background: #f59e0b; }

.topbar-actions {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.admin-btn {
  font-size: 12.5px;
  font-weight: 600;
  border-radius: 8px;
  padding: 4px 10px;
}
.btn-sound { background: #eff6ff; color: #0369a1; border: 1px solid #bae6fd; }
.btn-sound--muted { background: #f8fafc; color: #64748b; border-color: #cbd5e1; }
.btn-catalog { background: #ecfdf5; color: #0f766e; border: 1px solid #a7f3d0; }
.btn-ai { background: #ede9fe; color: #5b21b6; border: 1px solid #ddd6fe; }
.btn-demo { color: #475569; border: 1px solid #cbd5e1; background: white; }
.btn-new { padding: 4px 12px; }

.error-banner {
  background: #fef2f2;
  color: #991b1b;
  border: 1px solid #fecaca;
  margin-bottom: 8px;
  font-size: 12.5px;
  flex-shrink: 0;
}

/* Área principal de trabajo a pantalla completa */
.support-workspace {
  display: flex;
  flex: 1;
  min-height: 0;
  border: 1px solid #dbe3ec;
  border-radius: 14px;
  background: #ffffff;
  overflow: hidden;
  box-shadow: 0 4px 18px rgba(15, 23, 42, 0.05);
}

/* Columna izquierda: Bandeja */
.inbox-panel {
  display: flex;
  flex-direction: column;
  width: clamp(290px, 27%, 375px);
  flex-shrink: 0;
  border-right: 1px solid #e2e8f0;
  background: #ffffff;
}
.inbox-top {
  padding: 10px 10px 8px;
  border-bottom: 1px solid #edf2f7;
  display: flex;
  flex-direction: column;
  gap: 7px;
}
.search-row {
  display: flex;
  align-items: center;
  gap: 6px;
}
.search-input { flex: 1; }
.search-input :deep(.q-field__control),
.branch-select :deep(.q-field__control) {
  min-height: 34px;
  height: 34px;
  border-radius: 8px;
  font-size: 13px;
}
.search-input :deep(.q-field__marginal),
.branch-select :deep(.q-field__marginal) {
  height: 34px;
}

/* Filtros de estado con color */
.status-filter-bar {
  display: flex;
  flex-wrap: wrap;
  gap: 5px 4px;
}
.status-filter-pill {
  display: inline-flex;
  align-items: center;
  gap: 5px;
  padding: 4px 9px;
  border-radius: 999px;
  border: 1px solid #e2e8f0;
  background: #f8fafc;
  color: #475569;
  font-size: 11.5px;
  font-weight: 600;
  cursor: pointer;
  white-space: nowrap;
  transition: all .15s ease;
}
.status-filter-pill:hover { background: #f1f5f9; }
.status-dot { width: 7px; height: 7px; border-radius: 50%; }
.dot-pending { background: #ef4444; }
.dot-open { background: #f59e0b; }
.dot-resolved { background: #16a34a; }
.dot-vendors { background: #2563eb; }

.pill-all.active { background: #0f172a; color: #ffffff; border-color: #0f172a; }
.pill-pending.active { background: #fee2e2; color: #991b1b; border-color: #ef4444; }
.pill-open.active { background: #fef3c7; color: #92400e; border-color: #f59e0b; }
.pill-resolved.active { background: #dcfce7; color: #166534; border-color: #16a34a; }
.pill-vendors.active { background: #dbeafe; color: #1e40af; border-color: #3b82f6; }

/* Filtro rápido por etiquetas de cliente (Compró / Encomienda) */
.tag-filter-bar {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 5px;
}
.tag-filter-pill {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 9px;
  border-radius: 999px;
  border: 1px dashed #cbd5e1;
  background: #ffffff;
  color: #475569;
  font-size: 11px;
  font-weight: 600;
  cursor: pointer;
  transition: all .14s ease;
}
.tag-filter-pill:hover { background: #f8fafc; border-style: solid; border-color: #94a3b8; }
.tag-filter-compro .tag-filter-icon { color: #d97706; }
.tag-filter-encomienda .tag-filter-icon { color: #0e7490; }
.tag-filter-compro.active {
  background: #e0e7ff;
  color: #312e81;
  border: 1px solid #6366f1;
  font-weight: 700;
}
.tag-filter-encomienda.active {
  background: #cffafe;
  color: #155e75;
  border: 1px solid #06b6d4;
  font-weight: 700;
}

.pill-count {
  font-size: 10px;
  padding: 0 5px;
  border-radius: 999px;
  background: rgba(15, 23, 42, 0.12);
}
.pill-all.active .pill-count { background: rgba(255, 255, 255, 0.22); }

.inbox-progress { flex-shrink: 0; }
.conversation-list { flex: 1; overflow-y: auto; }

@keyframes sdNewPulse {
  0%, 100% { box-shadow: 0 0 0 0 rgba(239, 68, 68, 0.45); }
  50% { box-shadow: 0 0 0 4px rgba(239, 68, 68, 0); }
}
@keyframes sdVendorPulse {
  0%, 100% { box-shadow: 0 0 0 0 rgba(37, 99, 235, 0.45); }
  50% { box-shadow: 0 0 0 4px rgba(37, 99, 235, 0); }
}

.conversation-item {
  position: relative;
  display: flex;
  align-items: flex-start;
  gap: 10px;
  width: 100%;
  padding: 11px 12px;
  text-align: left;
  border: 0;
  border-bottom: 1px solid rgba(15, 23, 42, 0.06);
  border-left: 4px solid transparent;
  background: #ffffff;
  color: inherit;
  cursor: pointer;
  font: inherit;
  transition: background .14s ease, box-shadow .14s ease;
}

/* Semáforo visual por estado del chat */
.conversation-item.tone-new {
  background: #fef2f2;
  border-left-color: #ef4444;
}
.conversation-item.tone-new:hover { background: #fee2e2; }

.conversation-item.tone-pending {
  background: #fffbeb;
  border-left-color: #f59e0b;
}
.conversation-item.tone-pending:hover { background: #fef3c7; }

.conversation-item.tone-resolved {
  background: #f0fdf4;
  border-left-color: #22c55e;
}
.conversation-item.tone-resolved:hover { background: #dcfce7; }

.conversation-item.tone-vendor {
  background: #eff6ff;
  border-left-color: #2563eb;
}
.conversation-item.tone-vendor:hover { background: #dbeafe; }

/* Chat seleccionado: conserva su color real del semáforo + marco nítido de selección */
.conversation-item.active {
  box-shadow: inset 0 0 0 2px rgba(2, 132, 199, 0.55);
  z-index: 1;
}
.conversation-item.tone-new.active { background: #fee2e2; }
.conversation-item.tone-pending.active { background: #fef3c7; }
.conversation-item.tone-resolved.active { background: #dcfce7; }
.conversation-item.tone-vendor.active { background: #dbeafe; }
.active-chevron { color: #0284c7; }

.chat-list-avatar { font-size: 12.5px; font-weight: 700; flex-shrink: 0; }
.avatar-tone-new { background: #fee2e2; color: #b91c1c; border: 1px solid #fecaca; }
.avatar-tone-pending { background: #fef3c7; color: #92400e; border: 1px solid #fde68a; }
.avatar-tone-resolved { background: #dcfce7; color: #166534; border: 1px solid #bbf7d0; }
.avatar-tone-vendor { background: #dbeafe; color: #1d4ed8; border: 1px solid #93c5fd; }

.conversation-copy { flex: 1; min-width: 0; }
.chat-name { font-size: 13.5px; font-weight: 700; color: #0f172a; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.chat-time { font-size: 11px; color: #64748b; margin-left: 6px; white-space: nowrap; }
.chat-preview { font-size: 12.5px; color: #475569; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin: 2px 0 6px; }

/* Etiquetas semánticas con color */
.tag-row { display: flex; align-items: center; flex-wrap: wrap; gap: 4px; }
.tag-chip {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  font-size: 11px;
  font-weight: 600;
  padding: 1px 7px;
  border-radius: 999px;
  line-height: 1.5;
  white-space: nowrap;
}
.tag-dot { width: 6px; height: 6px; border-radius: 50%; background: currentColor; }
.pulse-dot { animation: sdNewPulse 1.8s infinite; }
.pulse-dot-blue { animation: sdVendorPulse 1.8s infinite; }

.tag-tone-new { background: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; font-weight: 700; }
.tag-tone-pending { background: #fef3c7; color: #b45309; border: 1px solid #fcd34d; }
.tag-tone-resolved { background: #dcfce7; color: #15803d; border: 1px solid #86efac; }
.tag-tone-vendor { background: #dbeafe; color: #1d4ed8; border: 1px solid #93c5fd; font-weight: 700; }
.tag-vendor-company { background: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; }
.tag-customer-compro {
  background: #e0e7ff;
  color: #312e81;
  border: 1px solid #818cf8;
  font-weight: 700;
}
.compro-star { color: #d97706; }
.tag-customer-encomienda {
  background: #cffafe;
  color: #155e75;
  border: 1px solid #67e8f9;
  font-weight: 700;
}
.tag-split-btn--active :deep(.q-icon.on-left) { color: #d97706 !important; }
.priority-buyer-pill {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  padding: 2px 8px;
  border-radius: 999px;
  background: #e0e7ff;
  color: #312e81;
  border: 1px solid #818cf8;
  font-size: 11.5px;
  font-weight: 700;
}
.detail-tags-title {
  font-size: 12px;
  font-weight: 700;
  color: #475569;
  margin-bottom: 6px;
}

.tag-order { background: #ccfbf1; color: #0f766e; border: 1px solid #99f6e4; }
.tag-source-whatsapp { background: #ecfdf5; color: #15803d; }
.tag-source-messenger { background: #e0f2fe; color: #075985; }
.tag-source-web { background: #e0e7ff; color: #4338ca; }
.tag-source-app { background: #fae8ff; color: #a21caf; }
.tag-source-direct { background: #f1f5f9; color: #475569; }

.tag-unassigned { background: #ffedd5; color: #c2410c; border: 1px solid #fed7aa; }
.tag-branch { background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0; }
.tag-bot { background: #ede9fe; color: #6d28d9; border: 1px solid #ddd6fe; }

.inbox-empty {
  display: flex;
  align-items: center;
  flex-direction: column;
  text-align: center;
  gap: 6px;
  padding: 44px 20px;
  color: #64748b;
  font-size: 12px;
}
.inbox-empty strong { color: #334155; font-size: 13.5px; }
.inbox-pagination { padding: 6px; align-self: center; border-top: 1px solid #f1f5f9; width: 100%; justify-content: center; }

/* Panel de bienvenida */
.welcome-panel {
  flex: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  padding: 28px;
  text-align: center;
  background: radial-gradient(ellipse at top, #f0fdfa, #ffffff 68%);
}
.welcome-icon {
  display: grid;
  place-items: center;
  width: 68px;
  height: 68px;
  background: #ccfbf1;
  color: #0f766e;
  border-radius: 20px;
  margin-bottom: 16px;
}
.welcome-panel h2 { font-size: 21px; letter-spacing: -.4px; }
.welcome-panel > p { font-size: 13.5px; color: #64748b; max-width: 360px; margin-top: 6px; }
.legend-pills { display: flex; gap: 6px; flex-wrap: wrap; justify-content: center; margin-top: 18px; }

/* Panel de conversación maximizado */
.chat-panel { display: flex; flex-direction: column; flex: 1; min-width: 0; }
.chat-header {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 14px;
  border-bottom: 1px solid #e2e8f0;
  background: #ffffff;
  flex-shrink: 0;
}
.chat-person { flex: 1; min-width: 0; }
.customer-phone { display: flex; align-items: center; gap: 5px; color: #42626d; font-size: .8rem; }
.person-top {
  display: flex;
  align-items: center;
  gap: 6px;
  flex-wrap: wrap;
}
.person-top strong {
  font-size: 15px;
  font-weight: 700;
  color: #0f172a;
  margin-right: 2px;
}
.chat-actions { display: flex; align-items: center; gap: 6px; flex-shrink: 0; }
.action-btn { font-size: 12.5px; font-weight: 600; border-radius: 8px; padding: 3px 10px; }
.btn-resolve { color: #15803d !important; }

/* Franja compacta de modo / asignación rápida */
.mode-bar {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 6px 14px;
  font-size: 12.5px;
  border-bottom: 1px solid #e2e8f0;
  flex-shrink: 0;
  flex-wrap: wrap;
}
.mode-bot { background: #f5f3ff; color: #5b21b6; border-bottom-color: #ddd6fe; }
.mode-manual { background: #f0f9ff; color: #0369a1; border-bottom-color: #bae6fd; }
.mode-unassigned { background: #fff7ed; color: #c2410c; border-bottom-color: #fed7aa; }
.mode-resolved { background: #f0fdf4; color: #15803d; border-bottom-color: #bbf7d0; }
.mode-vendor { background: #eff6ff; color: #1e40af; border-bottom-color: #bfdbfe; }

.mode-copy {
  display: flex;
  align-items: baseline;
  gap: 6px;
  flex: 1;
  min-width: 180px;
  flex-wrap: wrap;
}
.mode-copy strong { font-weight: 700; }
.mode-hint { opacity: .9; font-size: 12px; }
.indicator-badge { font-weight: 600; }

.quick-assign {
  display: flex;
  align-items: center;
  gap: 6px;
}
.quick-assign-select { min-width: 210px; }
.quick-assign-select :deep(.q-field__control),
.quick-assign-select :deep(.q-field__marginal) {
  min-height: 30px;
  height: 30px;
  font-size: 12px;
}

/* Tira de pedido compacta */
.order-strip {
  display: flex;
  gap: 10px;
  align-items: center;
  border-bottom: 1px solid #ccebd7;
  background: #ecfdf5;
  padding: 5px 14px;
  color: #065f46;
  font-size: 12px;
  cursor: pointer;
  flex-shrink: 0;
}
.order-pill { display: inline-flex; align-items: center; gap: 5px; font-weight: 700; color: #047857; }
.order-total { font-weight: 700; background: #d1fae5; padding: 1px 8px; border-radius: 999px; }
.order-branch { flex: 1; color: #0f766e; font-size: 11.5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }

/* Historial de mensajes amplio y limpio */
.message-list {
  flex: 1;
  min-height: 120px;
  overflow-y: auto;
  padding: 14px clamp(16px, 2.5vw, 34px);
  background: #f4f6f9;
}
.demo-divider {
  font-size: 10.5px;
  font-weight: 700;
  letter-spacing: .8px;
  text-align: center;
  color: #64748b;
  margin-bottom: 14px;
}
.message-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin: 8px 0;
  --message-avatar-size: 28px;
}
.message-row.outgoing { flex-direction: row-reverse; }
.message-avatar { flex: none; margin-top: 2px; font-size: var(--message-avatar-size); background: #e2e8f0; color: #334155; }
.message-avatar :deep(.q-avatar__content) { font-size: 10.5px; font-weight: 700; }
.message-avatar :deep(.q-icon) { font-size: 15px; }
.customer-avatar { background: #dbeafe; color: #1e40af; }
.agent-avatar { background: #ccfbf1; color: #0f766e; }
.bot-avatar { background: #ede9fe; color: #5b21b6; }
.business-avatar { background: #ffffff; border: 1px solid #cbd5e1; }
.business-avatar img { width: 84%; height: 84%; object-fit: contain; }

.message-bubble {
  max-width: min(calc(100% - var(--message-avatar-size) - 8px), 74ch);
  padding: 9px 13px;
  border: 1px solid #e2e8f0;
  background: #ffffff;
  border-radius: 4px 14px 14px 14px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.03);
  overflow-wrap: anywhere;
}
.outgoing .message-bubble {
  background: #e6f7f1;
  border-color: #c6ebe0;
  border-radius: 14px 4px 14px 14px;
}
.outgoing .bot-bubble { background: #f3f0ff; border-color: #ddd6fe; }
.outgoing .note-bubble { background: #fef9c3; border-color: #fde047; }

.bubble-meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 2px 10px;
  margin-bottom: 3px;
}
.author-badge { font-size: 11px; font-weight: 700; overflow-wrap: anywhere; }
.author-customer { color: #1d4ed8; }
.author-bot { color: #6d28d9; }
.author-agent { color: #0f766e; }
.author-whatsapp_app { color: #15803d; }
.author-note { color: #a16207; }

.message-bubble p {
  font-size: 14.5px;
  line-height: 1.48;
  color: #0f172a;
  white-space: pre-wrap;
  margin: 2px 0 0;
}
.bot-bubble p strong { font-size: inherit; color: #3b0764; }
.bubble-meta small { font-size: 10.5px; color: #64748b; white-space: nowrap; }

.bubble-image-wrap {
  position: relative;
  display: inline-block;
  margin: 4px 0 6px;
  border-radius: 10px;
  overflow: hidden;
  border: 1px solid #dcd7f7;
  background: #ffffff;
  cursor: zoom-in;
}
.bubble-image {
  display: block;
  max-width: min(230px, 100%);
  max-height: 155px;
  object-fit: contain;
  background: #ffffff;
}
.bubble-zoom-hint {
  position: absolute;
  right: 6px;
  bottom: 6px;
  display: grid;
  place-items: center;
  width: 22px;
  height: 22px;
  border-radius: 999px;
  background: rgba(15, 23, 42, 0.65);
  color: #ffffff;
}

.bubble-interactive {
  margin-top: 8px;
  border: 1px solid #dcd7f7;
  border-radius: 10px;
  background: rgba(255, 255, 255, 0.88);
  overflow: hidden;
}
.interactive-summary {
  display: flex;
  align-items: center;
  gap: 6px;
  padding: 6px 10px;
  font-size: 12px;
  font-weight: 700;
  color: #4c1d95;
  cursor: pointer;
  user-select: none;
  background: #ede9fe80;
}
.interactive-count {
  margin-left: auto;
  font-size: 10.5px;
  padding: 0 6px;
  border-radius: 999px;
  background: #ddd6fe;
  color: #4c1d95;
}
.interactive-rows {
  display: flex;
  flex-direction: column;
  max-height: 240px;
  overflow-y: auto;
}
.interactive-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  padding: 6px 10px;
  border-top: 1px solid #f1effb;
}
.interactive-row-icon { color: #0f766e; margin-top: 2px; flex-shrink: 0; }
.message-bubble:has(.messenger-carousel) { width: 550px; min-width: 0; }
.messenger-carousel {
  display: flex;
  overflow-x: auto;
  scroll-snap-type: x mandatory;
  gap: 10px;
  padding: 6px 0;
  scrollbar-width: thin;
}
.messenger-panel {
  flex: 0 0 min(250px, 88%);
  scroll-snap-align: start;
  display: flex;
  flex-direction: column;
  min-width: 0;
  border-radius: 15px;
  padding: 12px;
  background: white;
  border: 1px solid #dfe5ef;
  color: #182e49;
  font-size: 15px;
}
.messenger-panel > span { flex: 1; margin: 3px 0 6px; color: #516479; font-size: 13px; }
.messenger-cover {
  width: calc(100% + 24px);
  aspect-ratio: 1200 / 630;
  object-fit: cover;
  margin: -12px -12px 12px;
  border-radius: 14px 14px 0 0;
}
.messenger-action a { display: block; color: inherit; text-decoration: none; }
.messenger-action a:hover { text-decoration: underline; }
.messenger-action {
  padding: 8px;
  margin-top: 6px;
  border-radius: 9px;
  background: #eaf2ff;
  color: #174e9a;
  font-size: 14px;
  font-weight: 600;
  text-align: center;
}
.message-bubble:has(.messenger-choices) { min-width: min(390px, calc(100% - var(--message-avatar-size) - 8px)); }
.interactive-rows.messenger-choices {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(min(100%, 105px), 1fr));
  gap: 6px;
  padding: 7px;
}
.messenger-choices .interactive-row {
  align-items: center;
  justify-content: center;
  gap: 4px;
  padding: 8px 4px;
  border: 1px solid #c7dcfa;
  background: #f3f8ff;
  border-radius: 12px;
  text-align: center;
  overflow-wrap: anywhere;
}
.messenger-choices .interactive-row-icon, .messenger-choices .interactive-row-copy strong { color: #1755a4; }
.interactive-row-copy { display: flex; flex-direction: column; min-width: 0; }
.interactive-row-copy strong { font-size: 12px; font-weight: 700; color: #0f172a; line-height: 1.3; }
.interactive-row-copy span { font-size: 11.5px; color: #475569; line-height: 1.35; }

.bubble-media-box { margin: 6px 0 8px; }
.customer-media-wrap { max-width: 280px; }
.customer-media-img { max-height: 240px; width: 100%; object-fit: cover; }
.bubble-video {
  display: block;
  width: 100%;
  max-width: 300px;
  max-height: 240px;
  border-radius: 10px;
  background: #0f172a;
}
.bubble-audio {
  display: block;
  width: 260px;
  max-width: 100%;
  height: 38px;
}
.bubble-doc-card {
  display: inline-flex;
  align-items: center;
  gap: 10px;
  padding: 8px 12px;
  border-radius: 10px;
  background: #f8fafc;
  border: 1px solid #cbd5e1;
  text-decoration: none;
  color: #0f172a;
  max-width: 280px;
  transition: background .15s, border-color .15s;
}
.bubble-doc-card:hover { background: #f0fdfa; border-color: #14b8a6; }
.bubble-doc-copy { display: flex; flex-direction: column; min-width: 0; }
.bubble-doc-copy strong { font-size: 12.5px; font-weight: 700; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.bubble-doc-copy span { font-size: 11px; color: #0f766e; font-weight: 600; }

.zoom-dialog-card {
  position: relative;
  padding: 10px 12px 12px;
  background: #ffffff;
  border-radius: 14px;
  max-width: 92vw;
  max-height: 90vh;
}
.zoom-toolbar {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 6px;
  margin-bottom: 6px;
}
.zoom-dialog-img {
  display: block;
  max-width: 86vw;
  max-height: 80vh;
  object-fit: contain;
}

.system-message { text-align: center; margin: 12px 0; }
.system-message span {
  display: inline-block;
  font-size: 11px;
  color: #475569;
  background: #e2e8f080;
  padding: 2px 10px;
  border-radius: 999px;
}

/* Redactor inferior compacto de una fila auto-expandible */
.composer {
  padding: 8px 14px 10px;
  border-top: 1px solid #e2e8f0;
  background: #ffffff;
  flex-shrink: 0;
}
.composer-note { background: #fffef5; }
.composer-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 6px;
}
.composer-modes {
  display: flex;
  align-items: center;
  gap: 8px;
  flex-wrap: wrap;
}
.composer-channel { font-size: 11.5px; color: #64748b; }

.attachment-preview {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 6px 8px;
  margin-bottom: 8px;
  border: 1px solid #d8e5e6;
  border-radius: 8px;
  color: #42626d;
}
.attachment-preview span.photo-hint { white-space: normal; }
.attachment-preview img { width: 56px; height: 48px; object-fit: cover; border-radius: 5px; }
.attachment-preview span { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.composer-input-row {
  display: flex;
  align-items: flex-end;
  gap: 8px;
}
.composer-field { flex: 1; }
.composer-field :deep(.q-field__control) { border-radius: 10px; }
.composer-field :deep(textarea) {
  min-height: 36px;
  max-height: 128px;
  font-size: 14.5px;
  line-height: 1.4;
  padding-top: 6px;
  padding-bottom: 6px;
  overflow-y: auto !important;
}
.send-btn {
  min-height: 40px;
  border-radius: 10px;
  padding: 0 14px;
  font-weight: 600;
  flex-shrink: 0;
}

.support-details { width: 380px; max-width: 95vw; }
.support-details dl { margin: 14px 0; }
.support-details dt { font-size: 11px; color: #64748b; margin-top: 12px; font-weight: 600; }
.support-details dd { margin: 3px 0 0; font-size: 13.5px; }
.detail-order { border: 1px solid #dbe3ec; border-radius: 10px; padding: 12px; background: #f8fafc; margin-top: 12px; }
.detail-order p { margin: 8px 0; font-size: 12.5px; }
.detail-hint { font-size: 12px; color: #64748b; margin-top: 10px; }

.mobile-back, .mobile-tools { display: none; }

@media (max-width: 1100px) {
  .inbox-panel { width: 280px; }
  .composer-channel { display: none; }
}
@media (max-width: 760px) {
  .support-page {
    height: var(--inbox-height, calc(100dvh - 50px));
    min-height: 0 !important;
    padding: 0 0 env(safe-area-inset-bottom, 0);
    background: white;
  }
  .support-workspace { border: none; border-radius: 0; box-shadow: none; }
  .support-topbar { margin: 0; padding: 4px 10px; flex-wrap: wrap; gap: 4px; border-bottom: 1px solid #eef2f6; }
  .chat-open .support-topbar { display: none; }
  .topbar-left { flex: 1; min-width: 0; gap: 6px; flex-wrap: nowrap; }
  .topbar-left h1 { font-size: 15px; white-space: nowrap; flex-shrink: 0; }
  .brand-mark, .demo-page .live-pill { display: none; }
  .scope-pill { font-size: 11px; padding: 2px 7px; flex: 0 1 auto; min-width: 0; }
  .live-pill { flex-shrink: 0; }
  .topbar-actions:not(.expanded), .chat-actions:not(.expanded) { display: none; }
  .topbar-actions.expanded, .chat-actions.expanded { flex-wrap: wrap; gap: 6px; flex-basis: 100%; padding-top: 4px; }
  .topbar-actions .admin-btn, .chat-actions :deep(.q-btn) { min-height: 40px; }
  .mobile-back, .mobile-tools { display: inline-flex; width: 42px; height: 42px; flex-shrink: 0; }
  .inbox-panel { width: 100%; border-right: 0; }
  .inbox-top { padding: 6px 10px 8px; gap: 6px; }
  .search-input :deep(.q-field__control),
  .search-input :deep(.q-field__marginal),
  .branch-select :deep(.q-field__control),
  .branch-select :deep(.q-field__marginal) {
    min-height: 38px;
    height: 38px;
  }
  .search-input :deep(input), .composer-field :deep(textarea) { font-size: 16px; }
  .status-filter-bar, .tag-filter-bar {
    flex-wrap: nowrap;
    overflow-x: auto;
    scrollbar-width: none;
    -webkit-overflow-scrolling: touch;
  }
  .status-filter-bar::-webkit-scrollbar, .tag-filter-bar::-webkit-scrollbar { display: none; }
  .status-filter-pill, .tag-filter-pill { flex-shrink: 0; min-height: 34px; font-size: 12px; }
  .conversation-item { padding: 11px 12px; }
  .conversation-list, .message-list { overscroll-behavior: contain; }
  .welcome-panel { display: none; }
  .has-selection .inbox-panel { display: none; }
  .chat-header { padding: 5px 6px; gap: 4px; flex-wrap: wrap; }
  .chat-header > .q-avatar { display: none; }
  .person-top { flex-wrap: nowrap; }
  .person-top strong { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
  .person-top:not(.expanded) .tag-chip:not([class*="tag-source-"]) { display: none; }
  .person-top.expanded { flex-wrap: wrap; }
  .person-top.expanded strong { white-space: normal; overflow-wrap: anywhere; }
  .customer-phone :deep(.q-btn) { min-width: 34px; min-height: 30px; }
  .mode-bar { padding: 5px 10px; gap: 6px; }
  .mode-copy { min-width: 0; }
  .mode-hint, .mode-sep, .quick-assign, .order-branch { display: none; }
  .order-strip { padding: 5px 10px; gap: 5px; flex-wrap: wrap; }
  .message-list { min-height: 0; padding: 10px 8px; }
  .message-bubble { padding: 8px 11px; }
  .composer { padding: 6px 8px calc(8px + env(safe-area-inset-bottom, 0)); }
  .composer-bar { gap: 4px; margin-bottom: 5px; }
  .composer-bar :deep(.q-btn) { min-height: 32px; font-size: 11.5px !important; }
  .composer-input-row { gap: 6px; align-items: flex-end; }
  .composer-field { min-width: 0; }
  .composer-field :deep(.q-field__control) { border-radius: 18px; padding: 0 11px; }
  .composer-field :deep(textarea) { max-height: min(96px, 18dvh); }
  .composer-input-row > :deep(.q-btn) { width: 42px; height: 42px; flex-shrink: 0; }
  .send-btn { border-radius: 50%; padding: 0; }
  .send-btn :deep(.q-btn__content > span) { display: none !important; }
  .send-btn :deep(.q-icon) { margin: 0; }
  .attachment-preview .photo-hint { display: none; }
  .support-details { width: 100%; max-width: 100vw; max-height: 86dvh; border-radius: 16px 16px 0 0; }
}
@media (max-width: 760px) and (max-height: 500px) {
  .chat-header { padding: 3px 6px; }
  .customer-phone { display: none; }
  .mode-bar, .order-strip { padding: 3px 10px; }
  .composer { padding: 4px 8px 5px; }
  .composer-bar { margin-bottom: 3px; }
  .composer-bar :deep(.q-btn) { min-height: 28px; }
}
</style>
