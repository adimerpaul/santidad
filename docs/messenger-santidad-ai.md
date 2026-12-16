# Messenger en Atención al cliente

## Preparación

Publica las tres portadas de `back/public/messenger/` junto con Laravel. Comprueba que `/messenger/consultas.jpg`, `/messenger/atencion.jpg` y `/messenger/en-linea.jpg` abran por HTTPS sin iniciar sesión en el dominio del backend o en el CDN configurado en `ASSET_URL`. El menú omite la portada si falta el archivo local. Los mensajes antiguos conservan su diseño.

Antes de publicar los botones, abre **Configuración de Messenger API** en Meta.

1. En **Configurar webhooks → Campos de webhook**, mantén `messages` y activa `messaging_postbacks`.
2. En **Generar identificadores de acceso**, abre las suscripciones de **Farmacias Santidad Divina** y confirma ambos campos. Conserva las demás suscripciones existentes.
3. Actualiza el backend y publica el frontend para ver el carrusel en Atención al cliente. Si Messenger ya funcionaba, este cambio conserva el token de página, la URL, el Worker y las variables existentes. No añade migraciones.
4. Con una cuenta de prueba y el bot activo, envía «Hola» desde Messenger. Pulsa **Ver sucursales** y verifica que la selección aparezca una sola vez en Atención al cliente. Prueba **Consultar producto** y **Ver horarios**. Desliza hasta la segunda tarjeta y comprueba **Ver promociones**. Prueba **Hablar Farmacéutico** o **Reclamos** al final porque cambian a modo manual.
5. La tercera tarjeta abre la tienda, Google Play y la página vinculada mediante `MESSENGER_PAGE_ID`. El cliente pulsa **Seguir** en Facebook. Estos enlaces abren destinos externos y no generan una respuesta del bot.

Las respuestas rápidas llegan en `messages`. Los botones del carrusel usan [messaging_postbacks](https://developers.facebook.com/docs/messenger-platform/reference/webhook-events/messaging_postbacks/). Si los textos llegan pero falta la selección, comprueba las suscripciones tanto en la aplicación como en la página y revisa los errores recientes de entrega de Meta. Para los precios se sigue usando `WHATSAPP_CATALOG_PRICE_CHANNEL=physical` y la política de productos autorizados.

## Instalación inicial

1. Publicar el backend con la migración nueva y ejecutar desde `back` los comandos siguientes.

   ```sh
   php artisan migrate --force --path=database/migrations/2026_12_14_000001_enable_messenger_ai_settings.php
   php artisan config:cache
   ```

2. Compilar desde `front` con `npm run build` y publicar el resultado con el procedimiento habitual.
3. En Atención al cliente → Control de IA, comprobar que los dos controles de Messenger están apagados. Usar **Probar conexión** para verificar Cloudflare. El modelo, los límites, el respaldo de contingencia y los contadores se comparten con WhatsApp.

## Prueba de acceso público

1. Revisar [Permisos y funciones de la aplicación](https://developers.facebook.com/apps/1888574495833190/use_cases/customize/?business_id=1488742376474131&use_case_enum=FACEBOOK_MESSAGING). El estado **Listo para prueba** no confirma acceso al público.
2. Con la IA de Messenger aún apagada, pedir a una persona sin rol en la aplicación ni en la página que escriba una consulta ficticia a la página. Comprobar que se abre el caso y que recibe en Messenger una respuesta manual enviada desde Santidad dentro de 24 horas. Una respuesta automática de Business Suite no demuestra que el canal de Santidad funcione.
3. Si solo funcionan las cuentas con rol, revisar la publicación, el acceso de `pages_messaging`, la tarea de mensajería del responsable del token y la suscripción de la página. Completar la revisión o verificación que indique Meta para el acceso requerido. [Niveles de acceso](https://developers.facebook.com/documentation/business-messaging/messenger-platform/overview).
4. Para mostrar nombre y foto a usuarios externos revisar por separado [Business Asset User Profile Access](https://developers.facebook.com/docs/messenger-platform/identity/user-profile). El control de perfiles solicita el nombre y la foto al llegar un mensaje, como máximo una vez al día por caso. Al apagarlo cesan las consultas y se oculta la foto. Los nombres ya guardados permanecen en el historial.

## Activación y prueba

Desactivar únicamente los saludos y automatizaciones de Messenger que dupliquen respuestas. Activar **Bot con IA de Messenger** y guardar. Mantener la contingencia apagada para usar Cloudflare. Este control afecta a todos los casos nuevos y resueltos que reciban otro mensaje. En un caso manual usar **Activar bot** para los próximos mensajes.

- Probar «Hola», seleccionar horarios y preguntar por un producto autorizado con foto HTTPS. Verificar precio y sucursal contra el catálogo. Probar una presentación con varias opciones.
- Usar **Hablar con alguien** y verificar que el siguiente mensaje quede para el equipo. Probar también **Atender yo** mientras se procesa una respuesta. Una solicitud ya transmitida a Meta no se puede retirar desde aquí.
- Las imágenes de clientes se derivan al personal. Las selecciones de botones y las consultas sensibles se procesan con reglas locales. Las preguntas abiertas usan el flujo compartido de Cloudflare cuando está disponible.
- Si un envío queda sin confirmar, comprobar Messenger antes de reenviar. Si un evento queda pendiente, revisar Control de IA antes de usar el respaldo local.

## Volver a atención manual

Apagar **Bot con IA de Messenger** y guardar. En conversaciones que aún aparezcan en modo bot, pulsar **Atender yo**. Restaurar los saludos anteriores de Messenger si corresponde. Para revertir la versión, restaurar el frontend y backend anteriores con el interruptor apagado. La migración es aditiva y se puede conservar para evitar borrar datos.
