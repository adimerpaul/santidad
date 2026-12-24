// Requiere Playwright disponible vía NODE_PATH. Usa Vite en un puerto aislado.
// No inicia sesión ni accede al backend. Ejecutar: node tests/customer-support.smoke.cjs
const assert = require('node:assert/strict')
const { chromium } = require('playwright')
const path = require('node:path')
const os = require('node:os')
const { createServer } = require('vite')
const vue = require('@vitejs/plugin-vue')
const { quasar } = require('@quasar/vite-plugin')

async function main () {
  const root = path.resolve(__dirname, '..')
  const server = await createServer({
    configFile: false,
    root,
    cacheDir: path.join(os.tmpdir(), 'santidad-support-vite-test'),
    plugins: [vue(), quasar()],
    resolve: { alias: { src: path.join(root, 'src'), stores: path.join(root, 'src/stores') } },
    server: { host: '127.0.0.1', port: 0 },
    define: { 'process.env.CLIENT': true, 'process.env.SERVER': false, 'process.env.DEV': true }
  })
  let browser
  try {
    await server.listen()
    browser = await chromium.launch({ headless: true, executablePath: process.env.SUPPORT_CHROMIUM_PATH || undefined })
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } })
    const errors = []
    page.on('pageerror', error => { errors.push(error.message); console.error(error.message) })
    page.on('console', message => { if (message.type() === 'error') console.error(message.text()) })
    const base = `http://127.0.0.1:${server.httpServer.address().port}`
    await page.route('**/*', route => new URL(route.request().url()).origin === base ? route.continue() : route.abort())
    let supportCase
    const carousel = { type: 'carousel', action: { cards: [
      ['Consultar producto', 'Ver sucursales'], ['Ver promociones', 'Hablar Farmacéutico'], ['Tienda en línea', 'App para Android']
    ].map((labels, i) => ({
      card_index: i, body: { text: '*Grupo ' + i + '*' },
      action: { buttons: labels.map(title => ({ quick_reply: { id: title === 'App para Android' ? 'support:greet:android' : title, title } })) }
    })) } }
    await page.route('**/api/support/**', async route => {
      const request = route.request()
      const pathname = new URL(request.url()).pathname
      const method = request.method()
      if (pathname.endsWith('/support/ai/preview') && method === 'POST') {
        if (request.postDataJSON().question === 'Hola') {
          return route.fulfill({ json: { replies: [{ text: 'Bienvenido', interactive: carousel }], engine: 'traditional', intents: [], resolved_intents: [], tools: [], usage: [], latency_ms: 1 } })
        }
        if (request.postDataJSON().choice === 'support:greet:android') {
          return route.fulfill({ json: { replies: [{ text: 'Enlace de prueba' }], engine: 'traditional', intents: [], resolved_intents: [], tools: [], usage: [], latency_ms: 1 } })
        }
        assert.equal(request.postDataJSON().question, 'Horario de Central')
        return route.fulfill({
          json: {
            replies: [{ text: 'Central abre a las 08:00.' }],
            engine: 'ai',
            ai_written: true,
            latency_ms: 123,
            verified_facts: { horario: 'Central abre a las 08:00.' },
            intents: ['horario'],
            resolved_intents: ['horario'],
            tools: ['consultar_santidad'],
            usage: [{ prompt_tokens: 12, completion_tokens: 4, neurons: 2, latency_ms: 90 }],
            handoff: false
          }
        })
      }
      if (pathname.includes('/support/ai/preview/') && method === 'DELETE') return route.fulfill({ status: 204 })
      if (pathname.endsWith('/support/ai/connection')) return route.fulfill({ json: { available: true } })
      if (pathname.endsWith('/support/ai')) {
        return route.fulfill({
          json: {
            configured: true,
            enabled: false,
            circuit_open: false,
            models: ['@cf/ibm-granite/granite-4.0-h-micro'],
            settings: { enabled: false, contingency: false, fallback_model: '', model: '@cf/ibm-granite/granite-4.0-h-micro', limit: 10000 },
            requests: 0,
            prompt_tokens: 0,
            completion_tokens: 0,
            neurons: 0,
            budget: 0,
            latency_ms: 0,
            success: 0,
            errors: 0,
            invalid: 0,
            fallback: 0,
            human: 0,
            tools: 0,
            unresolved: 0
          }
        })
      }
      if (pathname.endsWith('/realtime-ticket')) return route.fulfill({ json: { ticket: 'demo-ticket' } })
      if (pathname.endsWith('/branches')) return route.fulfill({ json: [] })
      if (pathname.endsWith('/cases') && method === 'GET') {
        return route.fulfill({ json: { data: supportCase ? [supportCase] : [], last_page: 1 } })
      }
      if (pathname.endsWith('/cases') && method === 'POST') {
        assert.deepEqual(request.postDataJSON(), { order_number: 'PEDIDO-PRUEBA' })
        supportCase = {
          id: 1,
          name: 'Cliente web',
          initials: 'CW',
          source: 'web',
          branch: 'Sucursal de prueba',
          branch_id: 1,
          order: { number: 'PEDIDO-PRUEBA', total: '20.00', items: [{ id: 1, text: '1 × Producto' }] },
          mode: 'manual',
          status: 'pending',
          at: new Date().toISOString(),
          messages: []
        }
        return route.fulfill({ json: supportCase })
      }
      if (pathname.endsWith('/cases/1') && method === 'GET') return route.fulfill({ json: supportCase })
      if (pathname.endsWith('/cases/1') && method === 'DELETE') {
        supportCase = null
        return route.fulfill({ status: 204 })
      }
      if (pathname.endsWith('/cases/1/messenger-replies') && method === 'POST') {
        const photo = request.headers()['content-type'].startsWith('multipart/form-data')
        if (photo) {
          assert.match(request.postData(), /name="image"; filename="(carpeta|pegada)\.png"/)
          assert.doesNotMatch(request.postData(), /Hola Messenger/)
        } else assert.equal(request.postDataJSON().text, 'Hola Messenger')
        const reply = { id: 100 + supportCase.messages.length, author: 'agent', text: photo ? '' : 'Hola Messenger', messenger_state: 'accepted', at: new Date().toISOString() }
        supportCase.messages.push(reply)
        return route.fulfill({ status: 201, json: reply })
      }
      if (pathname.endsWith('/cases/1/whatsapp-replies') && method === 'POST') {
        if ((request.headers()['content-type'] || '').startsWith('multipart/form-data')) {
          assert.match(request.postData(), /name="image"; filename="adjunto\.png"/)
          assert.match(request.postData(), /Texto de la foto/)
          const reply = { id: 41, author: 'agent', author_initials: 'AR', author_name: 'Ángela Ruiz', text: 'Texto de la foto', whatsapp_state: 'accepted', at: new Date().toISOString() }
          supportCase.messages.push(reply)
          return route.fulfill({ status: 201, json: reply })
        }
        const body = request.postDataJSON()
        assert.equal(body.text, 'Respuesta desde Santidad')
        assert.match(body.request_id, /^[\da-f-]{36}$/)
        const reply = { id: 4, author: 'agent', author_initials: 'AR', author_name: 'Ángela Ruiz', text: body.text, whatsapp_state: 'accepted', at: new Date().toISOString() }
        supportCase.messages.push(reply)
        return route.fulfill({ status: 201, json: reply })
      }
      if (pathname.endsWith('/cases/1/messages') && method === 'POST') {
        const body = request.postDataJSON()
        assert.deepEqual(body, { author: 'note', text: 'Nota persistente' })
        const message = { ...body, id: 1, at: new Date().toISOString() }
        supportCase.messages.push(message)
        return route.fulfill({ status: 201, json: message })
      }
      await route.fulfill({ status: 404, json: {} })
    })
    await page.goto(`${base}/tests/fixtures/customer-support.html`)
    await page.getByText('En vivo', { exact: true }).waitFor()
    // Operador de sucursal NO ve las herramientas exclusivas del administrador
    assert.equal(await page.getByRole('button', { name: 'Catálogo del Bot', exact: true }).count(), 0)
    assert.equal(await page.getByRole('button', { name: 'Control de IA', exact: true }).count(), 0)
    assert.equal(await page.getByRole('button', { name: 'Probar demostración', exact: true }).count(), 0)
    assert.equal(await page.getByRole('button', { name: 'Nuevo caso', exact: true }).count(), 0)
    await page.getByText('Ir a otra página', { exact: true }).click()
    await page.getByRole('heading', { name: 'Otra página' }).waitFor()
    await page.getByText('Abrir Atención al cliente', { exact: true }).click()
    await page.getByText('En vivo', { exact: true }).waitFor()
    assert.equal(await page.locator('.conversation-item').count(), 0)
    await page.evaluate(() => window.fixtureSignInAsAdmin())
    await page.getByRole('button', { name: 'Probar demostración', exact: true }).click()
    assert.equal(await page.locator('.conversation-item').count(), 3)
    await page.locator('.conversation-item').filter({ hasText: 'Ana' }).click()
    assert.equal(await page.locator('.message-row:not(.outgoing) .customer-avatar').first().textContent(), 'AC')
    await page.locator('.message-row.outgoing .bot-avatar').waitFor()
    const response = page.getByRole('textbox', { name: 'Escribir respuesta', exact: true })
    assert.equal(await response.isDisabled(), true)
    await page.getByRole('button', { name: 'Atender yo', exact: true }).click()
    await response.fill('Borrador exclusivo de Ana')
    await page.locator('.conversation-item').filter({ hasText: 'Luis' }).click()
    assert.equal(await response.inputValue(), '')
    await page.locator('.conversation-item').filter({ hasText: 'Ana' }).click()
    assert.equal(await response.inputValue(), 'Borrador exclusivo de Ana')
    await page.getByRole('button', { name: 'Simular respuesta', exact: true }).click()
    await page.locator('.message-bubble').filter({ hasText: 'Borrador exclusivo de Ana' }).waitFor()
    await page.getByRole('button', { name: 'Nota interna', exact: true }).click()
    await page.getByRole('textbox', { name: 'Escribir nota interna', exact: true }).fill('Nota privada de ejemplo')
    await page.getByRole('button', { name: 'Añadir nota', exact: true }).click()
    assert.equal(await page.locator('.note-bubble').count(), 1)
    await page.getByRole('button', { name: 'Resolver', exact: true }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Resolver', exact: true }).click()
    assert.equal(await page.getByRole('textbox', { name: 'Escribir nota interna', exact: true }).isDisabled(), true)
    await page.getByRole('button', { name: 'Reabrir', exact: true }).click()
    await page.getByRole('button', { name: 'Activar bot', exact: true }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Activar bot', exact: true }).click()
    await page.getByRole('button', { name: 'Respuesta', exact: true }).click()
    assert.equal(await response.isDisabled(), true)
    await page.getByRole('button', { name: 'Ver detalles del pedido', exact: true }).click()
    await page.getByRole('dialog').getByText('EJEMPLO-WEB-01', { exact: true }).waitFor()
    await page.getByRole('button', { name: 'Cerrar detalles', exact: true }).click()
    await page.getByRole('dialog').waitFor({ state: 'hidden' })
    if (process.env.SUPPORT_SCREENSHOT_DIR) await page.screenshot({ path: path.join(process.env.SUPPORT_SCREENSHOT_DIR, 'atencion-desktop.png'), fullPage: true })
    await page.setViewportSize({ width: 390, height: 844 })
    await page.getByRole('button', { name: 'Volver a conversaciones', exact: true }).click()
    if (process.env.SUPPORT_SCREENSHOT_DIR) await page.screenshot({ path: path.join(process.env.SUPPORT_SCREENSHOT_DIR, 'bandeja.png') })
    const searchBox = page.getByRole('textbox', { name: 'Buscar cliente, vendedor, teléfono o pedido', exact: true })
    await searchBox.fill('\u202A+591\u00A07000-1234\u202C')
    await page.waitForFunction(() => document.querySelectorAll('.conversation-item').length === 1)
    await page.locator('.conversation-item').filter({ hasText: 'EJEMPLO-APP-02' }).waitFor()
    await searchBox.fill('+591 7000')
    await page.waitForFunction(() => document.querySelectorAll('.conversation-item').length === 1)
    await searchBox.fill('EJEMPLO-APP-02')
    await page.waitForFunction(() => document.querySelectorAll('.conversation-item').length === 1)
    await page.locator('.conversation-item').click()
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true)
    if (process.env.SUPPORT_SCREENSHOT_DIR) await page.screenshot({ path: path.join(process.env.SUPPORT_SCREENSHOT_DIR, 'atencion-mobile.png'), fullPage: true })
    await page.getByRole('button', { name: 'Salir de demostración', exact: true }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Salir', exact: true }).click()
    assert.equal(await page.locator('.conversation-item').count(), 0)

    await page.setViewportSize({ width: 1440, height: 1000 })
    await page.getByRole('button', { name: 'Nuevo caso', exact: true }).click()
    await page.getByLabel('Número de pedido web o app').fill('PEDIDO-PRUEBA')
    await page.getByRole('button', { name: 'Abrir caso', exact: true }).click()
    await page.getByRole('button', { name: 'Nota interna', exact: true }).click()
    await page.getByRole('textbox', { name: 'Escribir nota interna', exact: true }).fill('Nota persistente')
    await page.getByRole('button', { name: 'Añadir nota', exact: true }).click()
    await page.locator('.note-bubble').filter({ hasText: 'Nota persistente' }).waitFor()
    await page.reload()
    await page.locator('.conversation-item').filter({ hasText: 'Cliente web' }).click()
    await page.locator('.note-bubble').filter({ hasText: 'Nota persistente' }).waitFor()
    supportCase.messages.push({ id: 2, author: 'customer', text: 'Mensaje en vivo', at: new Date().toISOString() })
    const requestsWhileLive = []
    const recordLiveRequest = request => {
      if (request.method() === 'GET' && /\/api\/support\/(cases|summary)/.test(request.url())) requestsWhileLive.push(request.url())
    }
    page.on('request', recordLiveRequest)
    const { messages, ...chat } = supportCase
    await page.evaluate(change => {
      window.fixtureSocket.emit('support_messages', [change.id], { changes: [change, change] })
    }, { id: chat.id, case: { ...chat, preview: messages.at(-1) }, messages: [messages.at(-1)] })
    await page.locator('.message-bubble').filter({ hasText: 'Mensaje en vivo' }).waitFor()
    assert.equal(await page.locator('.message-bubble').filter({ hasText: 'Mensaje en vivo' }).count(), 1)
    assert.deepEqual(requestsWhileLive, [])
    page.off('request', recordLiveRequest)
    await page.evaluate(() => window.fixtureSocket.disconnect())
    supportCase.messages.push({ id: 3, author: 'customer', text: 'Mensaje al reconectar', at: new Date().toISOString() })
    await page.evaluate(() => window.fixtureSocket.connect())
    await page.locator('.message-bubble').filter({ hasText: 'Mensaje al reconectar' }).waitFor()
    supportCase.source = 'whatsapp'
    supportCase.customer_phone = '+59170000000'
    supportCase.order = null
    supportCase.bot_indicator = 'human'
    supportCase.bot_handoff_reason = 'Solicitó atención humana'
    await page.evaluate(() => window.fixtureSocket.emit('support_messages', [1]))
    await page.locator('.mode-bar').getByText('Atención humana', { exact: true }).waitFor()
    await page.locator('.mode-bar').getByText('Solicitó atención humana', { exact: true }).waitFor()
    await page.getByRole('button', { name: 'Respuesta', exact: true }).click()
    await page.getByRole('button', { name: 'Enviar por WhatsApp', exact: true }).waitFor()
    await page.getByRole('textbox', { name: 'Escribir respuesta', exact: true }).fill('Respuesta desde Santidad')
    await page.getByRole('button', { name: 'Enviar por WhatsApp', exact: true }).click()
    await page.locator('.message-bubble').filter({ hasText: 'Respuesta desde Santidad' }).getByText(/Aceptado por WhatsApp/).waitFor()
    await page.locator('.message-bubble').filter({ hasText: 'Respuesta desde Santidad' }).getByText('Ángela Ruiz', { exact: true }).waitFor()
    assert.equal(await page.locator('.message-row.outgoing .agent-avatar').textContent(), 'AR')
    await page.getByText('+59170000000', { exact: true }).waitFor()
    const imageBytes = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1CkAAAAASUVORK5CYII=', 'base64')
    const picker = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Adjuntar imagen' }).click()
    await (await picker).setFiles({ name: 'carpeta.png', mimeType: 'image/png', buffer: imageBytes })
    await page.getByRole('img', { name: 'Vista previa de la imagen' }).waitFor()
    await page.getByRole('button', { name: 'Quitar imagen' }).click()
    await page.getByRole('textbox', { name: 'Escribir respuesta', exact: true }).evaluate((input, bytes) => {
      const clipboardData = new DataTransfer()
      clipboardData.items.add(new File([new Uint8Array(bytes)], 'adjunto.png', { type: 'image/png' }))
      input.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }))
    }, [...imageBytes])
    await page.getByRole('img', { name: 'Vista previa de la imagen' }).waitFor()
    await page.getByRole('textbox', { name: 'Escribir respuesta', exact: true }).fill('Texto de la foto')
    await page.getByRole('button', { name: 'Enviar por WhatsApp', exact: true }).click()
    await page.locator('.message-bubble').filter({ hasText: 'Texto de la foto' }).getByText(/Aceptado por WhatsApp/).waitFor()
    await page.locator('.message-bubble').filter({ hasText: 'Texto de la foto' }).getByText('Ángela Ruiz', { exact: true }).waitFor()
    await page.getByRole('img', { name: 'Vista previa de la imagen' }).waitFor({ state: 'hidden' })
    supportCase.messages.push({ id: 5, author: 'whatsapp_app', text: 'Respuesta desde el celular', at: new Date().toISOString() })
    await page.evaluate(() => window.fixtureSocket.emit('support_messages', [1]))
    await page.locator('.message-row.outgoing').filter({ hasText: 'Respuesta desde el celular' })
      .getByText('Enviado desde WhatsApp Business', { exact: true }).waitFor()
    await page.waitForFunction(() => document.querySelector('.business-avatar img')?.naturalWidth > 0)
    supportCase.messages.push({
      id: 6,
      author: 'bot',
      at: new Date().toISOString(),
      text: '*Sucursales de Santidad Divina*\n\n' +
        '*📍 Central*\nDirección: Calle Principal 120\nHorario habitual: Lunes a sábado · 08:00 a 20:00\n\n' +
        '*📍 Ex Terminal*\nDirección: Av. del Mercado 260\nHorario habitual: Todos los días · 09:00 a 21:00\n\n' +
        '*📍 Norte*\nDirección: Av. del Parque 55\nHorario de hoy: 08:30–19:00'
    })
    await page.evaluate(() => window.fixtureSocket.emit('support_messages', [1]))
    const directory = page.locator('.bot-bubble').filter({ hasText: 'Sucursales de Santidad Divina' })
    await directory.getByText('📍 Ex Terminal', { exact: true }).waitFor()
    assert.equal(await directory.locator('p strong').count(), 4)
    if (process.env.SUPPORT_SCREENSHOT_DIR) {
      // A tall viewport leaves room for the entire message inside the scrolling chat.
      await page.setViewportSize({ width: 390, height: 1300 })
      await directory.screenshot({ path: path.join(process.env.SUPPORT_SCREENSHOT_DIR, 'directorio-sucursales.png') })
      await page.setViewportSize({ width: 1440, height: 1000 })
    }
    supportCase.messages.push({ id: 7, author: 'bot', text: 'Bienvenido', interactive: carousel, at: new Date().toISOString() })
    await page.evaluate(() => window.fixtureSocket.emit('support_messages', [1]))
    await page.locator('.wa-carousel section').nth(2).waitFor()
    assert.equal(await page.locator('.wa-carousel section span').count(), 6)
    await page.getByRole('textbox', { name: 'Escribir respuesta', exact: true }).fill('Borrador antes de navegar')
    await page.getByText('Ir a otra página', { exact: true }).click()
    const leaveDialog = page.getByRole('dialog').filter({ hasText: 'Hay borradores pendientes' })
    await leaveDialog.getByRole('button', { name: 'Quedarme', exact: true }).click()
    await leaveDialog.waitFor({ state: 'hidden' })
    assert.equal(await page.getByRole('textbox', { name: 'Escribir respuesta', exact: true }).inputValue(), 'Borrador antes de navegar')
    await page.getByText('Ir a otra página', { exact: true }).click()
    await leaveDialog.getByRole('button', { name: 'Salir', exact: true }).click()
    await page.getByRole('heading', { name: 'Otra página' }).waitFor()
    await page.evaluate(() => window.fixtureSignInAsAdmin())
    await page.getByText('Abrir Atención al cliente', { exact: true }).click()
    await page.getByRole('button', { name: 'Control de IA', exact: true }).click()
    const aiPanel = page.getByRole('dialog').filter({ hasText: 'Santidad AI · WhatsApp y Messenger' })
    await aiPanel.getByText('Bot con IA de Messenger').waitFor()
    await aiPanel.getByText('Consultar nombre y foto de Messenger').waitFor()
    await aiPanel.getByText('IA en pausa', { exact: true }).waitFor()
    assert.equal(await aiPanel.getByText('Ejemplos supervisados', { exact: true }).count(), 0)
    assert.equal(await aiPanel.getByRole('button', { name: 'Probar respuesta' }).count(), 0)
    await aiPanel.getByRole('button', { name: 'Probar conexión' }).click()
    await aiPanel.getByText('Cloudflare respondió.', { exact: true }).waitFor()
    await aiPanel.getByLabel('Mensaje de prueba').fill('Hola')
    await aiPanel.getByRole('button', { name: 'Enviar', exact: true }).click()
    await aiPanel.getByRole('button', { name: 'App para Android', exact: true }).click()
    await aiPanel.getByText('Enlace de prueba', { exact: true }).first().waitFor()
    await aiPanel.getByLabel('Mensaje de prueba').fill('Horario de Central')
    await aiPanel.getByRole('button', { name: 'Enviar', exact: true }).click()
    await aiPanel.locator('.bubble.reply').filter({ hasText: /^Central abre a las 08:00\.$/ }).waitFor()
    await aiPanel.getByText('Redactado con IA · 123 ms', { exact: true }).click()
    await aiPanel.getByText('Herramientas ejecutadas · consultar_santidad', { exact: true }).waitFor()
    await aiPanel.getByRole('listitem').filter({ hasText: /^Central abre a las 08:00\.$/ }).waitFor()
    await aiPanel.getByRole('button', { name: 'Reiniciar', exact: true }).click()
    await aiPanel.getByText('Escribe una consulta para empezar la conversación.').waitFor()
    await aiPanel.getByRole('button', { name: 'Cerrar', exact: true }).click()
    await aiPanel.waitFor({ state: 'hidden' })
    await page.locator('.conversation-item').filter({ hasText: 'Cliente web' }).click()
    await page.getByRole('button', { name: 'Enviar por WhatsApp', exact: true }).waitFor()
    const messengerMessage = { id: 30, author: 'customer', text: 'Foto por Messenger', images: ['/logo.png'], at: new Date().toISOString() }
    Object.assign(supportCase, { source: 'messenger', customer_phone: null, preview: messengerMessage, avatar: '/logo.png', bot_enabled: true })
    const menu = { id: 31, author: 'bot', text: 'Elige una opción', at: new Date().toISOString(),
      interactive: { type: 'messenger_carousel', elements: [
        ['Consultar producto', 'Ver sucursales', 'Ver horarios'], ['Ver promociones', 'Hablar Farmacéutico', 'Reclamos']
      ].map((labels, i) => ({ title: 'Grupo ' + i, subtitle: 'Elige una opción', buttons: labels.map(title => ({ payload: title, title })) })) } }
    menu.interactive.elements.push({ title: 'Santidad Divina en línea', subtitle: 'Accesos directos',
      buttons: ['Tienda en línea', 'App para Android', 'Ver Facebook'].map((title, i) => ({ type: 'web_url', title, url: 'https://example.org/' + i })) })
    const covers = ['consultas', 'atencion', 'en-linea']
    await page.route('https://assets.example.org/messenger/*', route => {
      const file = path.basename(route.request().url())
      return route.fulfill({ path: path.resolve(root, '../back/public/messenger', file), contentType: 'image/jpeg' })
    })
    menu.interactive.elements.forEach((item, i) => { item.image_url = 'https://assets.example.org/messenger/' + covers[i] + '.jpg' })
    supportCase.messages.push(messengerMessage, menu)
    const { messages: messengerMessages, ...messengerCase } = supportCase
    await page.evaluate(change => {
      window.fixtureSocket.emit('support_messages', [change.id], { changes: [change] })
    }, { id: messengerCase.id, case: messengerCase, messages: messengerMessages.slice(-2) })
    const panels = page.locator('.messenger-carousel .messenger-panel')
    await panels.nth(2).waitFor()
    const coversInChat = panels.locator('.messenger-cover')
    assert.equal(await coversInChat.count(), 3)
    await coversInChat.evaluateAll(images => Promise.all(images.map(image => image.decode())))
    assert.equal(await coversInChat.evaluateAll(images => images.every(img => img.naturalWidth === 1200 && img.naturalHeight === 630)), true)
    assert.deepEqual(await panels.nth(2).locator('a').evaluateAll(links => links.map(a => a.href)), ['https://example.org/0', 'https://example.org/1', 'https://example.org/2'])
    assert.equal(await panels.evaluateAll(items => items[1].offsetLeft > items[0].offsetLeft && items[0].offsetTop === items[1].offsetTop), true)
    for (const panel of await panels.all()) {
      assert.equal(await panel.locator('.messenger-action').evaluateAll(items => new Set(items.map(item => item.offsetTop)).size), 3)
    }
    await page.setViewportSize({ width: 390, height: 844 })
    await page.locator('.messenger-carousel').waitFor()
    await page.getByPlaceholder('Escribe un mensaje…').waitFor()
    for (const [width, height] of [[320, 568], [390, 440], [390, 844]]) {
      await page.setViewportSize({ width, height })
      await page.waitForFunction(() => {
        const send = document.querySelector('.send-btn').getBoundingClientRect()
        return send.right <= innerWidth && send.bottom <= innerHeight + 1 &&
          document.querySelector('.message-list').clientHeight > 100
      })
      assert.equal(await page.locator('.send-btn').evaluate(el => el.scrollWidth <= el.clientWidth + 1), true)
    }
    assert.equal(await page.locator('.messenger-carousel').evaluate(el => el.scrollWidth > el.clientWidth && el.clientWidth <= 390), true)
    await page.setViewportSize({ width: 1440, height: 1000 })
    await page.locator('.conversation-item').getByText('Messenger', { exact: true }).waitFor()
    await page.locator('.conversation-item .chat-list-avatar img').first().waitFor()
    await page.getByRole('button', { name: 'Activar bot', exact: true }).waitFor()
    const photo = page.getByRole('img', { name: 'Imagen enviada por Messenger' })
    await photo.waitFor()
    await photo.click()
    await page.getByRole('img', { name: 'Vista ampliada' }).waitFor()
    await page.getByRole('button', { name: 'Cerrar imagen' }).click()
    await page.getByRole('button', { name: 'Respuesta', exact: true }).click()
    const composer = page.getByRole('textbox', { name: 'Escribir respuesta', exact: true })
    await composer.fill('Hola Messenger')
    const messengerPicker = page.waitForEvent('filechooser')
    await page.getByRole('button', { name: 'Adjuntar imagen' }).click()
    await (await messengerPicker).setFiles({ name: 'carpeta.png', mimeType: 'image/png', buffer: imageBytes })
    const sendPhoto = page.getByRole('button', { name: 'Enviar foto por Messenger' })
    const accepted = page.locator('.message-bubble').filter({ hasText: 'Aceptado por Messenger' })
    await sendPhoto.click()
    await accepted.first().waitFor()
    assert.equal(await composer.inputValue(), 'Hola Messenger')
    await page.getByRole('button', { name: 'Enviar por Messenger', exact: true }).click()
    await accepted.filter({ hasText: 'Hola Messenger' }).waitFor()
    await composer.evaluate((input, bytes) => {
      const clipboardData = new DataTransfer()
      clipboardData.items.add(new File([new Uint8Array(bytes)], 'pegada.png', { type: 'image/png' }))
      input.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData }))
    }, [...imageBytes])
    await sendPhoto.click()
    await accepted.nth(2).waitFor()
    const deleteButton = page.getByRole('button', { name: 'Eliminar chat', exact: true })
    await deleteButton.click()
    const deleteDialog = page.getByRole('dialog').filter({ hasText: 'Esta acción es permanente.' })
    await deleteDialog.getByRole('button', { name: 'Cancelar', exact: true }).click()
    await deleteDialog.waitFor({ state: 'hidden' })
    await page.setViewportSize({ width: 390, height: 844 })
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), true)
    if (process.env.SUPPORT_SCREENSHOT_DIR) await page.screenshot({ path: path.join(process.env.SUPPORT_SCREENSHOT_DIR, 'chat.png') })
    await page.getByRole('button', { name: 'Acciones del chat' }).click()
    await page.getByRole('button', { name: 'Resolver', exact: true }).waitFor()
    await deleteButton.click()
    await deleteDialog.getByRole('button', { name: 'Eliminar chat', exact: true }).click()
    await page.getByText('Todavía no hay casos', { exact: true }).waitFor()
    assert.deepEqual(errors, [])
    console.log('OK: demostración, móvil, pedido, nota, mensajes en vivo y navegación con y sin borrador.')
  } finally {
    if (browser) await browser.close()
    await server.close()
  }
}
main().catch(error => { console.error(error); process.exitCode = 1 })
