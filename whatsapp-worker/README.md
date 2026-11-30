# Santidad AI en Cloudflare

El código prepara el procesamiento externo de WhatsApp mediante eventos. La integración viene desactivada. Las pruebas locales simulan Meta y Cloudflare. La creación de recursos, el despliegue y la activación en producción son pasos posteriores.

## Actualizar la instalación existente

El Worker y las colas principal y de errores ya están provisionados. La actualización reutiliza sus bindings y los secretos compartidos. Mantén apagada la casilla **Usar IA en las respuestas automáticas** en Control de IA mientras verificas la instalación.

| Destino | Valor |
| --- | --- |
| Laravel: CLOUDFLARE_WORKER_URL | https://santidad-whatsapp-bot.invitacion-xv.workers.dev |
| Worker: SANTIDAD_API_URL | https://bsantidad.tuprogam.com/api/internal/whatsapp-ai/execute |
| Secreto compartido | Conserva el mismo valor en CLOUDFLARE_WORKER_SHARED_SECRET y SANTIDAD_SHARED_SECRET |
| Variables Laravel | WHATSAPP_AI_TRANSPORT=cloudflare_queue, AI_PROVIDER=cloudflare, AI_ENABLED=false, CLOUDFLARE_DISPATCH_TIMEOUT=2 |
| Ajustes por defecto del Worker | AI_ENABLED=false, AI_PRIMARY_MODEL=@cf/ibm-granite/granite-4.0-h-micro |

1. En whatsapp-worker ejecuta npm ci, npm run check, npm test y npm run build. Confirma en Cloudflare la versión que debes guardar para rollback.
2. Desde back, ejecuta php artisan migrate:status. Si está pendiente, aplica primero la migración 2026_11_24_000002_create_whatsapp_ai_events.php con php artisan migrate --path=database/migrations/2026_11_24_000002_create_whatsapp_ai_events.php. Este cambio del simulador no añade migraciones.
3. Publica el backend actualizado. Ejecuta php artisan config:cache si el servidor usa caché de configuración. Compila el frontend desde front con npm run build y publica su directorio dist según el procedimiento habitual.
4. Desde whatsapp-worker y en la cuenta existente, ejecuta npx wrangler deploy con AI_ENABLED=false. Conserva SANTIDAD_API_URL y SANTIDAD_SHARED_SECRET ya configurados.
5. Con la IA automática apagada, entra como administrador a **Control de IA → Simulador de WhatsApp**. Prueba «Horario de Central» y luego «¿Y mañana?». Repite con **Usar IA en esta prueba** apagado. El resultado muestra respuestas, motor, latencia, temas, herramientas y uso reportado. El simulador consulta el catálogo autorizado del entorno, y el historial de prueba permanece en la pestaña actual. El contexto expira tras 30 minutos de inactividad. Cada instancia del simulador inicia una sesión distinta.
6. Para validar las dos colas y Meta de extremo a extremo, usa un número de pruebas autorizado en un entorno aislado. Habilita la IA en el Worker de ese entorno y después en Control de IA. Comprueba un evento completado y la ausencia de dobles envíos. El simulador nunca entra a las colas. Las pruebas automatizadas del consumidor simulan el transporte y verifican confirmación y reintento después de perder la respuesta de finalización.
7. Para activar respuestas reales tras esa validación, publica el cambio de AI_ENABLED a "true" en el Worker de producción y marca **Usar IA en las respuestas automáticas**. Laravel usa los valores guardados del panel si ya existen.

Para detener las respuestas automáticas, desactiva la casilla o activa contingencia. Antes de restaurar una versión anterior, deja terminar los eventos en curso y revisa estados inciertos. Restaura la versión anterior del Worker desde Cloudflare y las compilaciones anteriores de Laravel y Quasar juntas. Conserva las tablas y las colas al restaurar el código. Los eventos cuyo envío a Meta quedó incierto requieren revisión humana antes de otro envío.

La publicación del evento mantiene su límite de 2 segundos. La simulación permite hasta 30 segundos entre Laravel y el Worker. Los callbacks comunes tienen un límite de 8 segundos y la finalización tiene hasta 35 segundos para los envíos existentes. Si se pierde su respuesta, la cola vuelve a reclamar el evento y Laravel conserva la reserva de envío. Una redirección HTTP se rechaza con redirect manual y nunca se reenvían las cabeceras firmadas al destino. [Peticiones de Workers](https://developers.cloudflare.com/workers/runtime-apis/request/) · [Reintentos de Queues](https://developers.cloudflare.com/queues/configuration/batching-retries/)

Las inferencias del simulador se cobran al mismo presupuesto de IA. Los tokens y las neuronas dependen del reporte del proveedor. Si el proveedor no informa neuronas, queda la reserva estimada. El simulador necesita una caché de Laravel accesible por el proceso que sirve la interfaz y por el proceso que recibe los callbacks.

En esta actualización pasaron 35 pruebas de Laravel del módulo, 15 pruebas del Worker y la prueba en Chrome. La suite general ejecutó 138 pruebas en SQLite y tuvo un fallo en ExampleTest porque la base en memoria carece de la tabla agencias. Las pruebas de esta actualización usan servicios simulados.

### Redacción verificada

Granite interpreta y, cuando hay datos aptos, redacta conectores y ordena referencias en una segunda inferencia. La redacción se valida en Cloudflare y otra vez en Laravel con los datos recalculados antes de enviar. El simulador distingue Redactado con IA, Interpretado con IA y Bot tradicional. Los hechos críticos se sustituyen en Laravel. Si el borrador incluye texto fuera de la gramática autorizada, usa la respuesta segura. Las respuestas interactivas, derivaciones y directorios largos conservan su formato verificado.

Para probar este cambio usa el Laravel local y publica el Worker en la cuenta existente con npm run check, npm test, npm run build y npx wrangler deploy desde whatsapp-worker. Mantén la IA automática apagada y activa Usar IA en esta prueba en el simulador. Prueba «Hola», «Hola, ¿está abierta la farmacia?», «¿Atienden a las 3 am?» y «¿Y dónde queda?». La selección compacta de una sucursal necesita horarios estructurados, incluidas excepciones. Un horario libre no confirma que esté abierta. Los modelos y el túnel se conservan. El cambio no tiene migraciones nuevas.

La proyección comercial conserva el orden de palabras permitidas y el contexto estructurado. Excluye palabras no reconocidas, números y el historial. Los nombres de producto y sucursal se resuelven en Laravel. La redacción tiene un rango de expresiones deliberadamente acotado, y el reconocimiento de preguntas fuera del vocabulario seguirá siendo limitado. Las pruebas locales simulan Granite. Después de actualizar el Worker, usa el detalle de cada respuesta del simulador para medir cuántas pruebas se redactaron con IA y comparar latencia, tokens y neuronas con la versión anterior.

Los cambios de redacción y memoria están en `WhatsAppAiDraft`, `WhatsAppAiContext`, `WhatsAppConversation`, `WhatsAppAiEvents`, `WhatsAppAiSimulator`, `WhatsAppSupportBot` y `WhatsAppAiInternalController`. La vista se actualiza en `SupportAiSimulator.vue`. El Worker comparte el flujo en `src/queue.ts`, `src/index.ts`, `src/prompts.ts` y `src/types.ts`. Las pruebas están en `SupportCaseTest.php`, `customer-support.smoke.cjs` y `tests/worker.test.ts`.

### Archivos de esta actualización

- Laravel: controladores WhatsAppAiController y WhatsAppAiInternalController, rutas de Atención al cliente, servicios AIIntentService, CloudflareWhatsAppDispatcher, WhatsAppAiEvents y WhatsAppSupportBot.
- Servicios nuevos de Laravel: CloudflareWhatsAppClient, WhatsAppAiContext, WhatsAppAiSimulator y WhatsAppReplyComposer.
- Quasar: SupportAiPanel.vue y el componente nuevo SupportAiSimulator.vue.
- Worker: src/index.ts, src/queue.ts, src/ai.ts, src/laravel.ts y src/tools.ts.
- Verificación: SupportCaseTest.php, worker.test.ts y customer-support.smoke.cjs.

## Arquitectura

Meta → webhook Laravel → productor firmado → Cloudflare Queues → consumidor push → Workers AI → herramientas Laravel → validación y envío a WhatsApp → Socket.IO existente.

Laravel confirma el mensaje antes de publicar una referencia opaca. Cloudflare procesa la IA mediante env.AI.run(). El consumidor recupera un contexto autorizado, solicita las consultas agrupadas y compone un mensaje breve con frases autorizadas y referencias a datos verificados. Laravel vuelve a generar los datos comerciales al enviar.

Cuando la integración está apagada o en contingencia, el bot tradicional responde después del webhook. Las tablas de eventos registran estado y propiedad del procesamiento. Se consultan al recibir un evento o una acción del administrador. Los reintentos ocurren en Cloudflare. El frontend actualiza métricas al abrir el panel o después de una acción.

## Dependencias y comprobación local

Usa Node.js 22.12 o posterior en Windows y PowerShell. Se comprobó Node 22.14.0 y Wrangler 4.168.0. El archivo package-lock.json fija las versiones instaladas. Wrangler, TypeScript, tsx y tipos de Node y Workers son dependencias de desarrollo. El servidor Santidad conserva sus dependencias PHP.

Desde la raíz del repositorio.

    cd whatsapp-worker
    npm ci
    npm run check
    npm test
    npm run build

El comando build empaqueta con wrangler deploy --dry-run. La prueba no crea colas ni publica recursos. Para desarrollo local puede usarse npm run dev. Los callbacks HTTPS requieren un backend de pruebas accesible.

## Recursos preparados

| Recurso | Configuración |
| --- | --- |
| Worker | santidad-whatsapp-bot |
| Cola principal | santidad-whatsapp-messages |
| Cola de errores | santidad-whatsapp-failed |
| Consumidor principal | Push, lote 1, espera de lote 0, concurrencia máxima 2 |
| Reintentos principales | 2, demora de 95 segundos para permitir vencer la propiedad anterior |
| Consumidor de errores | Push, concurrencia 1, respaldo local y hasta 2 reintentos |
| Binding de IA | AI |
| Binding productor | MESSAGES |

Wrangler validó los campos al empaquetar. La cuenta debe admitir estos recursos. Se puede elevar max_concurrency a 4 después de probar la capacidad de Laravel. [Configuración oficial](https://developers.cloudflare.com/queues/configuration/configure-queues/)

## Instalación inicial en otra cuenta

Los siguientes comandos son una guía para el administrador. Todavía requieren ejecución y configuración externa.

1. Instala Node y ejecuta npm ci dentro de whatsapp-worker.
2. Inicia sesión y verifica la cuenta.

       npx wrangler login
       npx wrangler whoami

3. Si tienes varias cuentas, añade account_id con la cuenta elegida a wrangler.jsonc. Confirma que tenga Workers AI y las cuotas que quieres usar.
4. Crea la cola principal y la cola de errores.

       npx wrangler queues create santidad-whatsapp-messages
       npx wrangler queues create santidad-whatsapp-failed

5. Revisa bindings y consumidores en wrangler.jsonc. Conserva AI_ENABLED en "false" durante la configuración inicial.
6. Genera una sola vez el secreto compartido. Este comando lo muestra en tu terminal local para copiarlo al entorno privado.

       php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"

   Guarda ese mismo valor en CLOUDFLARE_WORKER_SHARED_SECRET de Laravel y SANTIDAD_SHARED_SECRET de Cloudflare. Evita incluirlo en Git y capturas.
7. Despliega primero el Worker desactivado.

       npx wrangler deploy

   Anota la URL HTTPS que imprime. Registra los secretos. Cada comando solicita que pegues el valor.

       npx wrangler secret put SANTIDAD_SHARED_SECRET
       npx wrangler secret put SANTIDAD_API_URL

   SANTIDAD_API_URL debe ser la URL HTTPS completa del backend seguida por /api/internal/whatsapp-ai/execute. Por ejemplo, https://BACKEND.example/api/internal/whatsapp-ai/execute. El backend puede tener una URL distinta al frontend.
8. Despliega el código Laravel y la compilación de Quasar mediante tu procedimiento habitual. Desde la carpeta back, revisa y aplica la migración nueva.

       php artisan migrate:status
       php artisan migrate --path=database/migrations/2026_11_24_000002_create_whatsapp_ai_events.php

   La migración depende de las migraciones previas de Atención al cliente e IA. Añade whatsapp_ai_events, whatsapp_ai_nonces, whatsapp_ai_calls, la clave de deduplicación del mensaje y dos opciones del panel.
9. Configura el entorno privado del backend.

       WHATSAPP_BOT_ENABLED=true
       AI_ENABLED=false
       AI_PROVIDER=cloudflare
       WHATSAPP_AI_TRANSPORT=cloudflare_queue
       CLOUDFLARE_WORKER_URL=https://santidad-whatsapp-bot.TU_SUBDOMINIO.workers.dev
       CLOUDFLARE_WORKER_SHARED_SECRET=EL_MISMO_SECRETO
       CLOUDFLARE_DISPATCH_TIMEOUT=2
       CLOUDFLARE_AI_MODEL=@cf/ibm-granite/granite-4.0-h-micro
       CLOUDFLARE_AI_FALLBACK_MODEL=
       CLOUDFLARE_AI_DAILY_NEURONS=10000
       CLOUDFLARE_AI_RESERVE_NEURONS=100
       AI_MAX_MODEL_CALLS=3

   Conserva credenciales Meta y SUPPORT_SOCKET_SECRET existentes. El binding nativo sustituye las llamadas REST a Workers AI de este flujo. Los antiguos CLOUDFLARE_ACCOUNT_ID, CLOUDFLARE_API_TOKEN, AI_TIMEOUT, AI_MAX_OUTPUT_TOKENS, AI_PER_USER_PER_MINUTE y AI_CONCURRENCY del backend ya no gobiernan las inferencias externas. Las opciones del Worker están en Wrangler. Conserva valores privados antiguos hasta revisar si otro servicio los utiliza.

   Si el despliegue usa caché Laravel, actualízala después de guardar.

       php artisan config:cache

10. En Atención al cliente, abre Control de IA y pulsa Probar conexión. La prueba firma una petición al Worker, reserva consumo y ejecuta una inferencia ficticia en el binding. Laravel espera esta prueba manual. El webhook solo espera aceptación del evento.
11. Prueba una pregunta ficticia como "horario de sucursales". El simulador muestra temas interpretados y respuestas completas con información autorizada del entorno. El envío real se comprueba con una conversación de pruebas en el paso siguiente.
12. Revisa horarios, direcciones, canal de precio physical y autorización individual de productos. Cambia AI_ENABLED a "true" en Wrangler y despliega. Después activa Usar IA en las respuestas automáticas en el panel. Sus ajustes guardados prevalecen sobre los valores iniciales del .env.
13. Envía mensajes desde números de prueba autorizados. Verifica eventos completed y datos coincidentes con Santidad.
14. Prueba cuatro conversaciones simultáneas y mensajes consecutivos de un cliente. Verifica prioridad del último mensaje y aislamiento del contexto.
15. Activa contingencia desde el panel y verifica el bot tradicional. Prueba el modelo secundario en un entorno aislado.
16. Antes de activar el canal público, verifica HTTPS, secreto, firmas, dos colas, cuota y política comercial. Conserva la URL actual del webhook de Meta.
17. Para apagar de emergencia, activa contingencia o desactiva IA desde el panel. Los callbacks vuelven a comprobar esa preferencia antes del envío y pueden terminar con el bot local.
18. Para rollback, apaga IA y revisa eventos sending y unknown. Despliega la revisión anterior compatible y conserva las tablas hasta terminar esa revisión. Revertir la migración elimina el registro de eventos y consumo. Requiere una decisión explícita después de verificar envíos.

## Herramientas y datos

consultar_santidad agrupa hasta cuatro temas autorizados. Laravel conserva el mensaje original y extrae producto, presentación, marca, categoría, sucursal, cantidad y presupuesto con servicios existentes. El modelo recibe señales permitidas y presencia de producto o sucursal, junto a los temas anteriores. Esa proyección limita exposición de información personal.

| Temas | Servicios reutilizados |
| --- | --- |
| producto, disponibilidad, precio | Catálogo autorizado, existencias y precio vigente con promociones aplicables |
| sucursales, direccion, cercana | Directorio público y ubicaciones registradas |
| horario, abierta | Horarios, excepciones y medianoche en America/La_Paz |
| delivery, pagos | Información pública configurada |
| Atención humana y respaldo | Bot tradicional y estado del caso |

Hay hasta tres reservas de inferencia por evento entre interpretación principal, respaldo y presentación. La herramienta de presentación admite directo o cordial. Laravel inserta precios, stock y horarios actuales y revalida restricciones antes de enviar.

La memoria cifrada existente conserva producto, sucursal, presentación, preguntas pendientes y presupuesto. Las coordenadas permanecen en Laravel y el evento cifrado las conserva mientras se procesa. La cola contiene solo versión, UUID, tipo y fecha.

La búsqueda filtra hasta 100 candidatos y devuelve hasta 6 opciones autorizadas. Se revisaron índices existentes de nombre, activo, categoría, subcategoría y clasificación. Se conservan esos índices. LIKE con comodín inicial puede examinar filas aunque se limite el resultado. Mide su plan con datos reales antes de añadir índices. La política consulta las subcategorías una vez por petición.

El directorio usa caché de 60 segundos. Guardar o eliminar una Agencia mediante Eloquent invalida esa caché exclusiva. El comando de horarios usa Eloquent. Un cambio directo en SQL requiere invalidarla o esperar la expiración. Stock y precios se consultan en cada respuesta.

## Seguridad y fallos

HMAC-SHA256 firma método, ruta, timestamp, UUID y SHA256 del cuerpo. La tolerancia temporal es de 120 segundos. Laravel persiste la unicidad de UUID durante 5 minutos entre instancias Cloudflare. El productor registra su nonce en Laravel antes de publicar. Las comunicaciones de producción exigen HTTPS. Los endpoints privados aceptan acciones concretas y campos validados.

La propiedad del evento dura 90 segundos. Cada conversación permite un propietario vigente. Duplicados, mensajes antiguos y cambios a atención manual se descartan o se reintentan de manera acotada. Un rechazo de publicación 401, 403, 413, 422 o 429 permite respaldo local. Un timeout o 5xx queda unknown, porque Cloudflare podría haber aceptado. Repetir el mismo webhook permite republicar su UUID sin duplicar el mensaje.

El panel muestra eventos inciertos. Después de dos minutos, vencida la propiedad, Usar respaldo local revoca el evento externo de forma atómica. El bot revalida el último mensaje y el modo del caso. sending y resultados ambiguos de Meta requieren revisión antes de decidir otro envío.

Las transacciones reservan respuestas y actualizan resultados. Las llamadas a Cloudflare, Meta y Socket.IO ocurren fuera de esas transacciones. El mensaje se reserva en unknown antes de la red, evitando reenvíos ciegos si el proceso cae. Se comprueba el modo manual inmediatamente antes del envío. Persiste una ventana inevitable si un empleado toma el caso con una petición a Meta ya en curso.

## Costos y términos revisados

La documentación oficial se revisó el 24 de noviembre de 2026.

- Workers Free incluye 100 000 peticiones diarias y 10 ms de CPU por invocación. La espera de red se distingue de CPU. Mide el consumo real antes de ampliar concurrencia. [Workers](https://developers.cloudflare.com/workers/platform/pricing/)
- Queues Free incluye 10 000 operaciones diarias y retención de 24 horas. Una entrega suele usar escritura, lectura y eliminación. Reintentos y DLQ añaden operaciones. [Queues](https://developers.cloudflare.com/queues/platform/pricing/)
- Workers AI incluye 10 000 neuronas diarias compartidas por cuenta, reiniciadas a las 00:00 UTC. Santidad reserva 100 por llamada y ajusta si el binding informa consumo. Si faltan métricas, conserva la estimación. Otros proyectos comparten la cuota real. [Workers AI](https://developers.cloudflare.com/workers-ai/platform/pricing/)
- Ambos modelos figuran con function calling. Se validan formatos nativo y compatible de llamadas. Una interpretación inválida permite respaldo opcional o bot local. [Granite](https://developers.cloudflare.com/workers-ai/models/granite-4.0-h-micro/), [GPT-OSS](https://developers.cloudflare.com/workers-ai/models/gpt-oss-20b/)
- Cloudflare aplica sus términos y los del proveedor del modelo. IBM publica Granite bajo Apache 2.0. GPT-OSS tiene política de uso propia. La revisión técnica deja pendiente la verificación del responsable del negocio sobre usuarios finales, privacidad y uso autorizado antes de activar. [Cloudflare](https://www.cloudflare.com/service-specific-terms-developer-platform/), [Granite](https://github.com/ibm-granite/granite-4.0-language-models), [GPT-OSS](https://github.com/openai/gpt-oss/blob/main/USAGE_POLICY)
- Workers AI declara procesamiento sin retención en inferencias estándar y excluye entrenamiento con contenido del cliente. La cola conserva las referencias. Se mantienen los filtros farmacéuticos y la derivación profesional. [Uso de datos](https://developers.cloudflare.com/workers-ai/platform/data-usage/), [WhatsApp](https://whatsappbusiness.com/policy/)

Los umbrales locales 70%, 85% y 95% generan avisos internos en los registros Laravel cuando se reporta uso. El panel distingue neuronas reportadas y presupuesto estimado. La configuración conserva el plan contratado.

## Límites y verificaciones pendientes

- Las pruebas y el empaquetado son locales. Hace falta configurar y probar cuenta, binding y colas reales antes de afirmar disponibilidad en producción.
- La privacidad limita el modelo a señales e intenciones. Una pregunta libre fuera de esa proyección puede pedir aclaración o derivar al equipo. Los datos comerciales se componen con servicios deterministas.
- Las promociones se incorporan al precio vigente. La respuesta no negocia, reserva stock ni confirma pedidos.
- Las comparaciones más baratas y pequeñas se limitan a la misma familia de nombre, con tamaño o precio confirmado. Comparaciones libres y equivalencias farmacéuticas requieren atención humana.
- La publicación requiere un callback de autenticación. El timeout de dos segundos necesita una medición de latencia real. Su resultado incierto conserva un único propietario.
- Una caída total de Cloudflare después de aceptar un evento puede requerir esperar o una acción del administrador. La DLQ tampoco puede llamar a Laravel mientras esté inaccesible. Retención y reintentos son limitados.
- La entrega externa puede quedar incierta. El sistema prioriza revisar el estado antes de un posible duplicado. No ofrece entrega exactamente una vez entre Santidad y Meta.
- El límite local solo mide esta integración. Revisa el uso agregado de la cuenta Cloudflare.
- La caché debe compartirse entre procesos PHP del despliegue. El driver de archivos sirve en un único servidor. Múltiples servidores requieren una caché compartida existente.
- La limpieza de registros debe acompañar la retención del historial del módulo.

## Archivos y pruebas

El proyecto nuevo contiene src/index.ts, queue.ts, ai.ts, tools.ts, laravel.ts, security.ts, prompts.ts, types.ts, config.ts, pruebas, Wrangler, ejemplos privados y TypeScript.

El backend añade dispatcher, eventos, firmas, middleware, controlador interno y una migración. Ajusta webhook, bot, servicio IA, catálogo, política, directorio, configuración y rutas del módulo. AppServiceProvider registra la invalidación exclusiva de la caché del directorio. Quasar adapta el panel existente.

Desde back, ejecuta las pruebas del módulo.

    php vendor/phpunit/phpunit/phpunit --filter "SupportCaseTest|WhatsAppTestWebhookTest"

Desde front, con Playwright disponible y SUPPORT_CHROMIUM_PATH configurado, ejecuta la prueba de bandeja.

    node tests/customer-support.smoke.cjs

## Resultados de esta revisión

- Pruebas Laravel del módulo realizadas en SQLite en memoria con Meta y Cloudflare simulados. Pasaron 33 pruebas y 398 aserciones.
- Pruebas TypeScript del Worker. Pasaron 11 pruebas.
- Verificación TypeScript y empaquetado Wrangler mediante dry-run. Correctos.
- Prueba de navegador de Atención al cliente. Correcta.
- ESLint sobre SupportAiPanel.vue. Correcto.
- La suite general de Laravel ejecutada durante la revisión tuvo 134 pruebas, con un fallo de ExampleTest al abrir la tienda con SQLite vacío porque falta la tabla agencias. Las otras 133 pruebas pasaron en esa ejecución. Posteriormente se añadieron dos pruebas del módulo, incluidas en las 33 indicadas arriba.
- Las pruebas no enviaron mensajes reales ni crearon recursos externos. La configuración de producción sigue pendiente.

### Archivos nuevos del backend

- back/app/Http/Controllers/WhatsAppAiInternalController.php
- back/app/Http/Middleware/AuthenticateWhatsAppAi.php
- back/app/Services/CloudflareWhatsAppDispatcher.php
- back/app/Services/WhatsAppAiEvents.php
- back/app/Services/WhatsAppAiSignature.php
- back/database/migrations/2026_11_24_000002_create_whatsapp_ai_events.php

### Archivos existentes modificados

- back/.env.example
- back/config/services.php
- back/routes/api.php
- back/app/Http/Controllers/WhatsAppAiController.php
- back/app/Http/Controllers/WhatsAppTestWebhookController.php
- back/app/Providers/AppServiceProvider.php
- back/app/Services/AIIntentService.php
- back/app/Services/WhatsAppBranchDirectory.php
- back/app/Services/WhatsAppConversation.php
- back/app/Services/WhatsAppIntentDetector.php
- back/app/Services/WhatsAppProductCatalog.php
- back/app/Services/WhatsAppProductPolicy.php
- back/app/Services/WhatsAppSupportBot.php
- back/tests/Feature/SupportCaseTest.php
- front/src/features/customer-support/README.md
- front/src/features/customer-support/SupportAiPanel.vue
- front/tests/customer-support.smoke.cjs
