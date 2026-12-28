=== VeezDelivery – Envíos y Despachos para WooCommerce ===
Contributors: veezdelivery
Donate link: https://veez.cl
Tags: veez, veez delivery, veezdelivery, envios, despachos
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
WC requires at least: 5.0
WC tested up to: 9.3
Stable tag: 2.3.2
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html

Veez (Veez Delivery / VeezDelivery): Envíos y despachos express multi-país con tarifas en tiempo real, validación fiscal por país, Mis destinatarios, organizaciones y seguimiento GPS.

== Description ==

**VeezDelivery** (también conocido como **Veez** o **Veez Delivery**) es el plugin oficial de logística express, envíos y despachos automatizados con cálculo de tarifas en tiempo real para WooCommerce en Chile y Latinoamérica.

Con **Veez** (**VeezDelivery**), conecta tu tienda online directamente con la red de repartidores y conductores más rápida. Optimiza tus conversiones calculando tarifas dinámicas en tiempo real en el checkout según peso y distancia, automatiza el despacho de paquetes al confirmar el pago, valida el RUT chileno con algoritmo Módulo 11 (compatible con Checkout Clásico y Bloques Gutenberg), y brinda a tus clientes seguimiento GPS en tiempo real y código PIN de entrega segura.

### Características Principales

* **Cotización de Tarifas en Tiempo Real**: Calcula el valor del envío y tiempos de entrega estimados en el checkout según la ubicación de tu bodega de despacho y la dirección del cliente.
* **Despacho Automático de Repartidores**: Emite solicitudes de despacho automáticas a la flota de Veez / VeezDelivery cuando un pedido entra al estado configurado (ej: Procesando o Pagado).
* **Validación de RUT Chileno (Módulo 11)**: Formateo automático (con puntos y guion) y verificación matemática del RUT compatible de forma nativa con el Checkout Clásico y Bloques Gutenberg (React 18).
* **Compatibilidad Total con HPOS**: Soporte oficial y declarado para el almacenamiento de pedidos de alto rendimiento de WooCommerce (High-Performance Order Storage).
* **Código PIN de Entrega Segura**: Genera un código PIN de verificación único para cada despacho para una entrega verificada sin fraudes ni suplantaciones.
* **Seguimiento GPS en Vivo**: Inserta enlaces interactivos de rastreo en tiempo real en los detalles de compra y notificaciones por correo para que el cliente siga la ruta del repartidor en el mapa.
* **Modo Pruebas / Sandbox Integrado**: Realiza simulaciones completas de cotización y compras de prueba sin incurrir en costos de envío ni notificar a repartidores reales.
* **Visor de Logs del Sistema**: Monitorea peticiones a la API, eventos de webhooks y sincronizaciones de pedidos directamente desde el panel de administración de WooCommerce.
* **Sincronización Bidireccional Segura**: Actualización inmediata de estados de entrega mediante Webhooks REST cifrados y conciliación automática en segundo plano cada 30 minutos vía WP-Cron.
* **Nuevo Estado de Pedido "Entregado"**: Registra el estado nativo `wc-delivered` en WooCommerce para marcar automáticamente las órdenes completadas con éxito por el conductor.

### Idiomas y Localización Nativa para Chile (es_CL)

El plugin incluye soporte nativo completo de traducción e internacionalización:
* **Español de Chile (`es_CL`)**: Diseñado especialmente para el comercio electrónico en Chile con terminología local (RUT con validación Módulo 11, comunas y regiones chilenas, bodegas físicas de despacho, chofer/repartidor y código PIN de entrega).
* **Español estándar (`es_ES`)**: Para tiendas y administradores de habla hispana en general.
* **Inglés (`en_US`)**: Para tiendas y desarrolladores internacionales.

---

### English Summary (Resumen en Inglés)

**VeezDelivery** (also known as **Veez** or **Veez Delivery**) is the official express shipping and on-demand courier dispatch plugin for WooCommerce in Chile. It calculates real-time shipping rates at checkout, validates Chilean RUT with the Modulo 11 algorithm, automates courier dispatch upon payment confirmation, provides live GPS tracking, and generates unique Delivery PIN codes for secure parcel handover. HPOS compatible and includes sandbox mode for testing. Full native support for Chilean Spanish (`es_CL`).

== Declaración de Servicios Externos ==

Este plugin se comunica directamente con la plataforma logística en la nube de Veez / VeezDelivery (https://veez.cl) mediante endpoints REST seguros (https://api.veez.cl/api/v1) para cotizar tarifas en tiempo real, geocodificar direcciones y solicitar repartidores automáticamente.

**Datos transmitidos a Veez / VeezDelivery:**
* Dirección de destino, comuna/ciudad, región y coordenadas para cálculo de ruta y tarifa.
* Peso total del carrito, dimensiones y detalle de productos para validar límites de carga de los vehículos.
* Nombre del destinatario, teléfono de contacto y RUT para verificación de entrega.
* Dirección de origen (bodega física de la tienda) y número de referencia del pedido WooCommerce.

**Datos recibidos desde Veez / VeezDelivery:**
* Servicios de envío disponibles, tarifas dinámicas y tiempos estimados de entrega.
* Asignación de conductor, detalles del vehículo, cambios de estado y enlace de seguimiento GPS en vivo.
* Código PIN de entrega de seguridad para validar la recepción conforme.

**Términos de servicio y privacidad:**
* [Términos del Servicio](https://veez.cl/terminos)
* [Política de Privacidad](https://veez.cl/privacidad)

**Reportes opcionales de errores técnicos (Sentry — Opt-in):**
De forma estrictamente opcional (desactivado por defecto), el administrador puede habilitar el envío de reportes técnicos anónimos de errores del plugin a Sentry (https://sentry.io) desde los ajustes de integración para acelerar el diagnóstico de fallos. Solo se transmiten mensajes de error técnico, versión de WordPress/WooCommerce/PHP y nombre del endpoint afectado; nunca se envían datos personales de clientes ni claves API.
* [Política de Privacidad de Sentry](https://sentry.io/privacy/)

== Installation ==

1. Sube la carpeta `veezdelivery-shipping-for-woocommerce` al directorio `/wp-content/plugins/` de tu sitio WordPress, o instala directamente el archivo `.zip` desde **Plugins** > **Añadir nuevo** > **Subir plugin**.
2. Activa el plugin a través del menú **Plugins** en WordPress.
3. Ve a **WooCommerce** > **Ajustes** > **Integración** > **VeezDelivery**.
4. Introduce tu **API Key pública global** (`vz_acc_...`) y el **API Secret único** de esta conexión (`vz_sec_live_...` para producción o `vz_sec_test_...` para pruebas) obtenidos desde el panel de comercio de Veez / VeezDelivery (https://veez.cl). *(También compatible temporalmente con claves legado `vz_live_...` / `vz_test_...`.)*
5. Dirígete a **WooCommerce** > **Ajustes** > **Envío** > **Zonas de envío**, añade o edita una zona e incorpora el método de envío **VeezDelivery – Envíos Express**.
6. Selecciona la bodega física de despacho correspondiente y guarda los cambios.

== Frequently Asked Questions ==

= ¿Qué es Veez / VeezDelivery? =
Veez (VeezDelivery) es una plataforma tecnológica de logística express y delivery en Chile que permite realizar envíos inmediatos y programados para tiendas de comercio electrónico, conectando comercios con una flota distribuida de repartidores.

= ¿Cómo buscar e instalar Veez en WordPress? =
Puedes encontrar el plugin buscando **veez**, **veez delivery** o **veezdelivery** en el buscador de plugins de tu panel de WordPress (**Plugins** > **Añadir nuevo**) o en el directorio de WordPress.org.

= ¿El plugin está traducido a Español de Chile (es_CL)? =
Sí, 100%. El plugin incluye los archivos de traducción oficiales compilados `languages/veezdelivery-shipping-for-woocommerce-es_CL.mo` y `veezdelivery-shipping-for-woocommerce-es_CL.po`. Al instalar el plugin en cualquier tienda WooCommerce configurada en Español de Chile (`es_CL`), toda la interfaz de administración, ajustes de bodega, estados de despacho, notas de pedido y campos de checkout se mostrarán automáticamente en español chileno.

= ¿Cómo obtengo mis credenciales de API de Veez? =
Puedes generar tu clave API pública global (`vz_acc_...`) y un API Secret único por conexión (`vz_sec_live_...` o `vz_sec_test_...`) directamente desde tu panel de comercio en https://veez.cl en la sección de integraciones y desarrolladores.

= ¿Cómo se calculan las tarifas en tiempo real? =
Al momento en que el cliente ingresa su dirección en el checkout, el plugin envía el peso de los productos y la distancia desde tu bodega de despacho a los servidores de Veez, devolviendo de inmediato las opciones de transporte disponibles y su costo exacto.

= ¿Funciona la validación de RUT chileno con bloques Gutenberg? =
Sí. El validador incluye compatibilidad nativa con React 18 y el sistema de eventos del Checkout de Bloques de WooCommerce, formateando automáticamente con puntos y guion y validando el dígito verificador mediante el algoritmo Módulo 11.

= ¿Es compatible con WooCommerce HPOS? =
Sí. El plugin cuenta con compatibilidad oficial declarada para las tablas de pedidos de alto rendimiento (HPOS) de WooCommerce.

= ¿Qué es el Código PIN de Entrega? =
Es un código de seguridad único generado al momento del despacho. El cliente lo visualiza en su comprobante y correos de compra, y debe entregárselo al repartidor al recibir el paquete para verificar la entrega conforme.

= ¿Cómo funciona el Modo Sandbox / Pruebas? =
Al activar el Modo Test en los ajustes de integración, el plugin utiliza la API Sandbox de Veez. Esto permite probar cotizaciones en el carrito y simular compras completas sin generar cargos reales ni notificar a conductores en calle.

== Screenshots ==

1. Configuración global de la integración con credenciales de API, selector Sandbox y visor de logs del sistema.
2. Configuración de zona de envío con selección de bodega de origen y tipos de vehículo habilitados.
3. Validación en tiempo real del RUT chileno en el checkout y cotización de envío express.
4. Interfaz de seguimiento para el cliente con enlace al mapa GPS en vivo y Código PIN de Entrega.

== Changelog ==

= 2.3.2 =
* Modelo unificado de credenciales: Soporte completo para clave API pública global (`vz_acc_...`) + API Secret único por conexión (`vz_sec_live_...` / `vz_sec_test_...`), manteniendo compatibilidad temporal con claves legado (`vz_live_...` / `vz_test_...`).
* Seguridad en webhooks y sincronización: Verificación HMAC-SHA256 (`X-Veez-Signature`) en tiempo constante (con respaldo Bearer excluyendo siempre claves públicas `vz_acc_*`), exclusión de todos los estados terminales en WP-Cron y etiquetas alineadas en ajustes.
* Resiliencia y compatibilidad HTTP/1.1: Actualización del cliente API a HTTP/1.1, reintento automático único en peticiones `GET` idempotentes ante errores 5xx transitorios de infraestructura y parseo de mensajes de error de nivel superior devueltos por el gateway.

= 2.3.1 =
* Motor `checksumAlgorithm` 100% dinámico sin países hardcodeados: Validación y formateo de documentos personales y empresariales guiados íntegramente por el bloque `country_rules` sincronizado desde la organización en VeezDelivery, junto con soporte de clases de envío (`shipping_classes`) y tarifas elegibles (`eligible`).

= 2.3.0 =
* Soporte Multi-País Dinámico: Sincronización automática de reglas fiscales y geográficas (`country_rules`) desde el perfil de organización sin necesidad de actualizar el plugin al habilitar nuevos países, manteniendo prioridad estricta de validación Módulo 11 para RUT chileno y reglas nativas por país.
* Mis Destinatarios y Organizaciones: Integración nativa con el directorio `/api/v1/recipients` y soporte multi-empresa (`organization_id`) compatible con Checkout Clásico, Bloques Gutenberg y HPOS.
* Alineación API REST v1.4: Actualización integral de cabeceras de telemetría, contratos de cotización, despacho y sincronización de bodegas.

= 2.1.9 =
* Cobertura Oficial de Vehículos: Se centralizan los límites máximos de distancia en la configuración oficial de vehículos de la plataforma (respetando la intersección de vehículos habilitados por zona y bodega).

= 2.1.8 =
* Cobertura por Distancia Máxima: Nueva opción **Distancia Máxima de Cobertura (km)** por zona de envío para ocultar automáticamente las tarifas de Veez en el checkout cuando el destino supera el límite configurado (en intersección con las reglas de cada bodega).

= 2.1.7 =
* Visibilidad de Tiempo Estimado: Nueva opción **Mostrar Tiempo Estimado** por zona de envío para elegir si se muestran o no los minutos estimados (ej: `~75 min`) junto a cada tarifa en el carrito y checkout.

= 2.1.6 =
* Invalidación automática por API Key: Detecta cambios de API Key o modo (Live/Sandbox) mediante huella criptográfica (`sha256`), purga cachés y bodegas anteriores de todas las zonas de envío, sincroniza inmediatamente las bodegas de la nueva cuenta y muestra un aviso persistente hasta reconfigurar las zonas.
* Sincronización confiable: Al expirar el caché (12h) o ejecutarse el cron se consulta primero la API (usando `wp_options` solo como respaldo ante fallos de red) y se incorpora un botón manual **Sincronizar bodegas** en Ajustes > Integración > VeezDelivery.
* Limpieza al desinstalar: Nuevo `uninstall.php` que elimina credenciales, cachés, snapshots y opciones de zona de VeezDelivery al desinstalar el plugin, conservando el historial de metadatos de pedidos.

= 2.1.5 =
* Motor Bidireccional de Mapeo de Estados: Soporte en webhooks entrantes para `internal_status`, `substatus` y códigos canónicos de entrega fallida (`failure_reason_code`) persistidos en metadatos del pedido.
* Privacidad: Eliminada la exposición del teléfono del repartidor en notas y metadatos del pedido (cumplimiento de privacidad).

= 2.1.4 =
* Observabilidad Completa (Opt-in): Soporte nativo en Sentry para Logs estructurados, Distributed Tracing (`sentry-trace`), Application Metrics (`veez.wc.api.requests` / `duration_ms`) y PHP Excimer Profiling sin dependencias externas.
* Mejora UX: Mensajes de activación de conexión simplificados y claros en Ajustes > Integración > VeezDelivery.

= 2.1.3 =
* Conexiones por Sitio Web (Multi-Hosting): Envío automático de cabeceras `X-Store-Url`, `X-Platform` y `X-Plugin-Version` en todas las llamadas a la API para identificar cada tienda WordPress como una conexión independiente.
* Activación Inmediata: Handshake automático (`POST /api/v1/merchants/connections/activate`) al guardar credenciales en Ajustes > Integración > VeezDelivery, activando el sitio al instante y mostrando el estado de conexión en pantalla.

= 2.1.2 =
* Corrección en Ajustes de Integración: Se eliminó el `<form>` anidado del botón "Limpiar Logs" que cerraba prematuramente el formulario principal de WooCommerce (`#mainform`), corrigiendo la alineación y el guardado del botón "Guardar cambios".
* Mejora UX: Ajuste en la etiqueta del ajuste "Reportes de Errores" y espaciado inferior del visor de logs.

= 2.1.1 =
* Observabilidad (Opt-in): Integración liviana y aislada de reportes técnicos de errores a Sentry (cero dependencias externas, desactivada por defecto en Ajustes > Integración > VeezDelivery, sin PII).
* Estabilidad: Captura de errores de conexión API, respuestas HTTP 5xx, JSON inválido y errores fatales aislados al directorio del plugin.

= 2.1.0 =
* Idioma y Enfoque: Documentación y textos 100% enfocados en español para Chile y Latinoamérica, con optimización SEO para búsquedas de "veez", "veez delivery" y "veezdelivery".
* Catálogos de Traducción: Soporte Gettext completo para Español de Chile (`es_CL`), Español estándar (`es_ES`) e Inglés (`en_US`).
* Arquitectura Modular: Modularización del núcleo del plugin en servicios desacoplados y traits especializados para máximo rendimiento y estabilidad.
* Despacho Automático: Emisión de solicitudes desacoplada en `VeezDelivery_Order_Dispatcher`.
* Estado de Pedido: Registro y transición nativa al nuevo estado personalizado "Entregado" (`wc-delivered`).
* Estándares: Compatibilidad total con HPOS y estándares oficiales de desarrollo de WordPress.org.

= 2.0.2 =
* HPOS: Compatibilidad oficial declarada con High-Performance Order Storage de WooCommerce.
* Seguridad: Verificación estricta de capacidades (`manage_woocommerce`) en la gestión de logs.
* Terminología: Unificación del término "Código PIN de Entrega" en comprobantes, notas y correos.
* Optimización: Versionado dinámico de scripts para control de caché en navegadores.

= 2.0.1 =
* Validación de RUT chileno (Módulo 11) en tiempo real para Checkout Clásico y Bloques Gutenberg.
* Persistencia de bodegas físicas de origen por cada zona de envío.

= 2.0.0 =
* Lanzamiento inicial público con cálculo de tarifas en tiempo real, despacho automático y webhooks bidireccionales.

== Upgrade Notice ==

= 2.3.2 =
* Mejora de estabilidad con cliente HTTP/1.1, reintento automático único para lecturas GET ante 5xx transitorios y mejor diagnóstico de mensajes de error de la API.

= 2.3.1 =
* Motor matemático `checksumAlgorithm` 100% dinámico sin países fijos, soporte de clases de envío (`shipping_classes`) y tarifas elegibles (`eligible`).

= 2.3.0 =
* Soporte multi-país dinámico (country_rules), integración con Mis destinatarios y organizaciones sobre API REST v1.4, manteniendo validación nativa Módulo 11 para Chile.

= 2.1.9 =
* Cobertura Oficial de Vehículos: Se centralizan los límites máximos de distancia en la configuración oficial de vehículos de la plataforma (respetando la intersección de vehículos habilitados por zona y bodega).

= 2.1.8 =
* Cobertura por Distancia Máxima: Nueva opción **Distancia Máxima de Cobertura (km)** por zona de envío para ocultar automáticamente las tarifas de Veez en el checkout cuando el destino supera el límite configurado (en intersección con las reglas de cada bodega).

= 2.1.7 =
Agrega opción por zona de envío para mostrar u ocultar el tiempo estimado en minutos junto a la tarifa en el carrito y checkout.

= 2.1.6 =
Invalida automáticamente bodegas y cachés al cambiar de API Key o modo Live/Sandbox, agrega botón manual "Sincronizar bodegas" y limpieza completa al desinstalar el plugin.

= 2.1.2 =
Corrige el botón "Guardar cambios" y su alineación en Ajustes > Integración > VeezDelivery.

= 2.1.1 =
Agrega reportes técnicos de errores opcionales (opt-in) con Sentry para diagnóstico rápido sin dependencias externas.

= 2.1.0 =
Actualización recomendada: Enfoque 100% en español, optimización de búsqueda para Veez / Veez Delivery, arquitectura modular y nuevo estado "Entregado".
