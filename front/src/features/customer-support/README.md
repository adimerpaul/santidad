# Atención al cliente

## Alcance actual

Ruta autenticada `/atencion-cliente`, accesible desde Operación. La bandeja usa `/api/support` y requiere la migración `2026_11_15_000001_create_support_cases.php`. Desde `back`, aplícala con `php artisan migrate --path=database/migrations/2026_11_15_000001_create_support_cases.php`.

- **Nuevo caso → Pedido online** abre el caso por número de pedido y toma el origen y la sucursal de la orden guardada. Un pedido tiene como máximo un caso. La sucursal de atención puede cambiar sin editar la orden.
- El administrador (usuario 1) ve todas las sucursales y registra consultas directas. Los casos sin sucursal aparecen en **Sin asignar** hasta que el administrador los asigne desde **Detalles de atención**. Los operadores consultan y modifican casos de su propia sucursal.
- Las notas y respuestas quedan en el historial. El modo bot es una preferencia persistida.
- `demo.js` contiene datos ficticios. Los borradores y los cambios de demostración viven en memoria mientras está abierta la pantalla.

## Webhook de prueba

En `back`, publica la ruta `/api/webhooks/whatsapp` en un servidor HTTPS accesible para Meta y aplica la migración `php artisan migrate --path=database/migrations/2026_11_15_000002_create_whatsapp_test_events_table.php`.

Configura en el entorno privado del backend estas tres variables:

- `WHATSAPP_VERIFY_TOKEN`: genera una clave aleatoria y usa ese mismo valor en **Identificador de verificación** de Meta.
- `WHATSAPP_APP_SECRET`: secreto de la aplicación que se muestra en su configuración básica de Meta. Laravel lo usa para verificar la firma de cada evento.
- `WHATSAPP_TEST_PHONE_NUMBER_ID`: **Phone Number ID** de **Paso 1. Probar**. Usa el identificador numérico, distinto del número visible y del identificador de la cuenta de mensajes.

Si se cachea la configuración de Laravel, regénérala después de definir las variables. En Meta, abre **Paso 2 → Configurar Webhooks**, pega la URL HTTPS y el identificador de verificación, pulsa **Verificar y guardar** y suscribe el campo `messages`.

El webhook valida la firma sobre el cuerpo original y registra en `whatsapp_test_events` el tipo, la hora, el identificador del número de prueba y una huella para deduplicar. Una prueba del panel con un identificador de ejemplo distinto puede recibir HTTP 200 sin dejar un registro.

Para mostrar mensajes de texto en la bandeja, aplica además `php artisan migrate --path=database/migrations/2026_11_16_000001_add_whatsapp_thread_key_to_support_cases.php` desde `back`. Luego envía un mensaje nuevo al número de prueba. Los mensajes se agrupan por remitente. El primer mensaje queda en **Sin asignar** para el administrador y, después de la asignación, el historial es visible para esa sucursal. Un mensaje nuevo reabre la conversación resuelta en modo manual. Los eventos antiguos solo contienen los datos de diagnóstico.

## Responder desde el número de prueba

Aplica `php artisan migrate --path=database/migrations/2026_11_16_000002_add_whatsapp_replies_to_support.php` desde `back`. Define `WHATSAPP_ACCESS_TOKEN` en el entorno privado de Laravel con un token de la misma app de Meta con permiso `whatsapp_business_messaging`. Si tu servidor usa la caché de configuración, regénérala. El identificador del número de prueba es el mismo que usa el webhook.

Desde el celular autorizado, manda un texto nuevo al número de prueba para guardar el destinatario y abrir la ventana de 24 horas. Asigna el caso a una sucursal y, en atención manual, pulsa **Enviar por WhatsApp**. La bandeja muestra si Meta aceptó el envío. Para confirmar la entrega de la prueba, abre el WhatsApp del celular. Las notas internas se guardan en Santidad.

## Actualización en vivo

Define un valor aleatorio de al menos 32 bytes para `SUPPORT_SOCKET_SECRET` en el entorno privado de Laravel y el mismo valor en el entorno del proceso Node de sockets. Conserva la URL existente `SOCKET_SERVER_URL` en Laravel. Reinicia Node y actualiza la caché de configuración de Laravel si tu despliegue la usa. El frontend usa la conexión Socket.IO de la interfaz. Esta parte no requiere migraciones.

El administrador recibe los avisos de todas las conversaciones. Cada sucursal recibe los avisos de sus casos. La bandeja carga los cambios cuando recibe un aviso y al reconectar. El botón **Actualizar** permite sincronizar manualmente.

## Asistente de WhatsApp

El asistente reutiliza el número configurado, el webhook, las conversaciones y los avisos en vivo. `WHATSAPP_TEST_PHONE_NUMBER_ID` conserva su nombre por compatibilidad y acepta el **Phone Number ID** activo. El token queda en `WHATSAPP_ACCESS_TOKEN`. Para coexistencia, suscribe `smb_message_echoes` junto a `messages` para que una respuesta desde WhatsApp Business aparezca en la bandeja y pause el bot. [Guía de coexistencia de Meta](https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-business-app-users)

En un entorno de prueba, desde `back`, revisa `php artisan migrate:status` y aplica las migraciones pendientes con `php artisan migrate`. La migración de Cloudflare añade la configuración y los ejemplos revisados de Atención al cliente. Configura el entorno privado de Laravel.

| Variable | Uso |
| --- | --- |
| `WHATSAPP_BOT_ENABLED` | `true` permite respuestas automáticas. El valor por defecto es `false`. Los casos manuales requieren **Activar bot** desde la bandeja. |
| `WHATSAPP_BOT_QUEUE` | `sync` ejecuta solo reglas locales después de responder al webhook. Usa `database` con un proceso permanente para trabajo en segundo plano. |
| `WHATSAPP_CONTEXT_HOURS` | 48 horas por defecto. Admite de 1 a 168 horas. |
| `WHATSAPP_CATALOG_PRICE_CHANNEL` | Vacía omite precios. `physical` permite cotizar el precio vigente de mostrador en la sucursal identificada. |
| `AI_ENABLED`, `AI_PROVIDER` | La IA viene apagada. Usa `AI_ENABLED=true` y `AI_PROVIDER=cloudflare` con `WHATSAPP_BOT_QUEUE=database` para habilitarla. |
| `CLOUDFLARE_ACCOUNT_ID`, `CLOUDFLARE_API_TOKEN` | ID de la cuenta y token de API con acceso de Workers AI para esa cuenta. Guárdalos en el entorno privado de Laravel. |
| `CLOUDFLARE_AI_MODEL`, `CLOUDFLARE_AI_FALLBACK_MODEL` | Principal `@cf/ibm-granite/granite-4.0-h-micro`. Respaldo opcional `@cf/openai/gpt-oss-20b`. |
| `CLOUDFLARE_AI_DAILY_NEURONS`, `CLOUDFLARE_AI_RESERVE_NEURONS` | Cupo local diario de 10 000 y reserva de 100 por llamada por defecto. El contador usa UTC y ajusta la reserva al consumo que reporta la API cuando está disponible. Revisa el consumo total de la cuenta en Cloudflare. |
| `CLOUDFLARE_AI_REFINE` | `false` por defecto. Con `true`, el modelo puede elegir entre tonos aprobados para respuestas con datos verificados. |
| `AI_TIMEOUT`, `AI_MAX_INPUT_TOKENS`, `AI_MAX_OUTPUT_TOKENS` | 4 segundos, 8192 y 256 por defecto. El límite de entrada aplica en bytes al cuerpo completo como cota conservadora. |
| `AI_PER_USER_PER_MINUTE`, `AI_CONCURRENCY` | 2 solicitudes por conversación y minuto y 2 solicitudes simultáneas por defecto. Usa una caché compartida entre procesos para mantener el límite global. |
| `WHATSAPP_PUBLIC_DELIVERY`, `WHATSAPP_PUBLIC_PAGOS` | Textos públicos aprobados para consultas sobre entregas y medios de pago. |

[API de Workers AI](https://developers.cloudflare.com/workers-ai/get-started/rest-api/) · [Uso y precios](https://developers.cloudflare.com/workers-ai/platform/pricing/)

Con `WHATSAPP_BOT_QUEUE=database`, ejecuta el proceso desde `back` con `php artisan queue:work whatsapp_support --queue=whatsapp-support --timeout=60`. Gestiona su arranque y reinicio con el supervisor de procesos del servidor. Recarga la configuración cacheada y reinicia el worker después de cambiarla. La tarea se almacena junto con el mensaje. La cola revisa el modo del caso, el último mensaje y la ventana de 24 horas antes del envío. Si llegan varios mensajes antes de que el proceso responda, se conserva el historial y se prioriza el último. Un envío sin confirmación queda en el historial para revisión.

### Horarios y catálogo

Registra horarios verificados mediante `php artisan whatsapp:branch-hours <ID_SUCURSAL> <ARCHIVO_JSON>`. Los días `1` a `7` corresponden a lunes a domingo. Cada sucursal tiene sus propias fechas de excepción. Un arreglo vacío para un feriado significa cierre programado ese día.

```json
{
  "weekly": {
    "1": [{"start": "08:00", "end": "20:00"}],
    "2": [{"start": "08:00", "end": "20:00"}],
    "3": [{"start": "08:00", "end": "20:00"}],
    "4": [{"start": "08:00", "end": "20:00"}],
    "5": [{"start": "20:00", "end": "04:00"}],
    "6": [{"start": "09:00", "end": "12:00"}, {"start": "15:00", "end": "20:00"}],
    "7": []
  },
  "exceptions": {"2026-12-25": []}
}
```

El bot usa la hora de Bolivia. Un cierre anterior a la apertura continúa al día siguiente, salvo que una excepción de ese día indique otro horario. Si solo existe texto libre, lo muestra como información registrada y evita afirmar si la sucursal está abierta. Un horario programado no verifica que la sucursal esté operando ni que haya empleados libres.

El catálogo queda cerrado al aplicar la migración. Clasifica cada producto revisado con `php artisan whatsapp:classify-product <ID_PRODUCTO> <CATEGORÍA>`. Categorías admitidas `non_regulated`, `otc`, `prescription`, `controlled` y `pending`. Para registrar un OTC, verifica la clasificación oficial y añade `--verified-otc`. Solo `non_regulated` permite consultas automáticas de catálogo. La política también bloquea las subcategorías de medicamentos controlados y otros indicios de restricción, aunque un producto tenga una clasificación incorrecta. El bot no tramita compras de medicamentos. Los pedidos de productos permitidos quedan como solicitudes para revisión humana. La política de Meta también aplica a respuestas del personal. [Política de mensajería de WhatsApp](https://whatsappbusiness.com/es-la/policy/)

### Ejemplos y operación

- «¿Está abierto?», «¿Qué sucursales tienen?» y «¿Dónde quedan?» → directorio de sucursales activas con direcciones y horarios. «¿Qué horario tiene Casco?» → muestra solo el horario de Casco. «¿Y mañana a las 3?» → conserva la sucursal y confirma a. m. o p. m. antes de consultar el horario.
- «¿Cuál me queda más cerca?» → permite compartir la ubicación para comparar distancias en línea recta. El chat guarda «Ubicación compartida» y la cola cifra las coordenadas necesarias durante el trabajo.
- «¿Tienen Umbrela de 50 ml?» → busca presentaciones autorizadas y comprueba el inventario de la sucursal elegida. La disponibilidad es informativa y no implica una reserva.
- «Quiero hablar con alguien de Ex Terminal» → pasa a atención manual. Si el caso estaba sin asignar y la sucursal es inequívoca, queda allí y se avisa por la conexión en vivo. La bandeja muestra el motivo interno.

Workers AI interpreta consultas elegibles a partir de señales permitidas y propone una acción. Laravel valida la acción, consulta los horarios, las direcciones, el stock y el precio vigente en Santidad, y genera la respuesta. Las consultas sensibles pasan al equipo. Si falla el proveedor o se alcanza un límite, el bot usa las reglas locales, pide aclaración o deriva. Antes de habilitar el canal público, revisa los términos de Cloudflare, del modelo y de Meta. [Funciones de Workers AI](https://developers.cloudflare.com/workers-ai/features/function-calling/traditional/) · [Uso de datos](https://developers.cloudflare.com/workers-ai/platform/data-usage/) · [Términos de Cloudflare](https://www.cloudflare.com/service-specific-terms-developer-platform/)

Después de configurar el entorno, ejecuta `php artisan config:cache` si tu despliegue usa caché de configuración y reinicia el proceso de la cola. En **Atención al cliente → Control de IA**, el administrador puede probar la conexión y previsualizar una respuesta sin enviar WhatsApp. También puede ejecutar `php artisan whatsapp:assistant probe` desde `back`. Los ejemplos sugeridos solo se usan después de la aprobación y aplican a la frase normalizada.

`php artisan whatsapp:assistant metrics` muestra los últimos estados agregados de los casos. `php artisan whatsapp:assistant prune` elimina la memoria conversacional y los límites de IA vencidos. El programador de Laravel ejecuta esa tarea diariamente. El historial de atención y los registros de deduplicación siguen la retención del sistema. Quedan pendientes la sincronización de estados de entrega, imágenes de producto, plantillas para fuera de la ventana de atención y el ingreso automático de pedidos de la web o la app.

## Validación local

En `back`, `php artisan test --filter='SupportCaseTest|WhatsAppTestWebhookTest'` verifica el asistente, los permisos por sucursal, el vínculo con pedidos y los webhooks en SQLite en memoria. Las llamadas a Meta y Cloudflare se simulan.

`node tests/customer-support.smoke.cjs` utiliza Playwright y las dependencias Vite/Quasar existentes. Inicia un servidor temporal, monta la página con una sesión ficticia y simula las respuestas de Laravel. Comprueba que se pueda abrir un caso por pedido, guardar una nota y recuperarla al volver a entrar. Cierra servidor y navegador al terminar.

Playwright debe estar disponible en el entorno (por ejemplo vía `NODE_PATH`). Puede indicarse un Chromium instalado mediante `SUPPORT_CHROMIUM_PATH`. Para capturas de escritorio y móvil, indicar una carpeta existente en `SUPPORT_SCREENSHOT_DIR`. No se agregaron dependencias al proyecto.
