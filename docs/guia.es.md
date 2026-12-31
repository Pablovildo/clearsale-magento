# Guía completa del módulo

**Español** · [English](guide.en.md) · [Português](guia.pt-BR.md)

Versión documentada: 0.3.3. Última actualización: 31 de diciembre de 2026.

## 1. Resumen

Este módulo conecta una tienda **Adobe Commerce 2.4.9** (la versión comercial de Magento) con ClearSale. Envía cada pedido cobrado con Payway Argentina para su análisis de fraude, lo retiene mientras no hay decisión y aplica el resultado.

**Estado:** listo para que un equipo técnico lo valide en una tienda de pruebas. **Todavía no se debe usar en producción**, porque faltan las pruebas de la [sección 9](#9-qué-está-probado-y-qué-falta).

Es un proyecto independiente. No es un producto oficial de ClearSale, de Payway ni de Adobe.

## 2. Alcance

- **Único medio de pago:** Payway Argentina, con cualquiera de estos dos módulos:
  - **[Payway para Adobe Commerce](https://github.com/Pablovildo/payway-magento)**, código `csfm_payway`. Usa la versión 0.1.3 o posterior. Es el recomendado: funciona con PHP 8.5 y puede esperar la decisión de ClearSale antes de cobrar.
  - **`Prisma_Decidir`**, código `decidir`, con o sin su complemento de promociones, `Prisma_DecidirPromotions`.
- Los pedidos con otros medios de pago no se envían.
- La calidad del análisis depende de los datos. El módulo envía los de la tarjeta, el comprador, los productos y el dispositivo. Si falta un dato opcional, se omite; no se inventa.

## 3. Cómo funciona

1. **El cliente navega.** El módulo carga los scripts de ClearSale y crea un identificador de sesión en la cookie `csfm_sid`.
2. **El cliente paga.** El formulario de Payway envía el titular y su documento. Este módulo los conserva en memoria durante esa petición. Con `csfm_payway`, los reemplaza por los que confirma Payway.
3. **Payway cobra.** Si rechaza el pago, Magento no crea el pedido y no se guarda nada. Si lo aprueba, el pedido entra en la cola de análisis.
4. **El pedido se retiene.** Fuera del modo pasivo, pasa enseguida a "En revisión".
5. **El pedido se envía.** Lo hace el cron de Magento, normalmente en menos de dos minutos.
6. **ClearSale decide.** La respuesta llega por webhook. Como respaldo, el módulo consulta a los 5, 15, 30 y 60 minutos, y luego cada hora durante unos siete días.
7. **El módulo aplica la decisión** y agrega un comentario al pedido.

### Antes o después del cobro

| Forma de cobro | Aprobado | Rechazado |
|---|---|---|
| `csfm_payway`, autorizar y cobrar después | Se cobra | Se anula la autorización y se cancela el pedido |
| `csfm_payway`, cobrar al comprar | Se libera el pedido | Sigue retenido. El comercio decide si reembolsa |
| `decidir` | Se libera el pedido | Sigue retenido. El comercio decide si reembolsa |

Si Payway no respondió al cobrar, `csfm_payway` deja el pedido en "Payment Review". El análisis empieza recién cuando se confirma el pago. En ese momento el pedido queda retenido. Si el pago se confirma a mano con "Get Payment Update", la retención puede tardar hasta diez minutos: no envíes el pedido antes.

### Resultado según la respuesta de ClearSale

| Códigos | Significado | Qué pasa con el pedido |
|---|---|---|
| `NVO`, `AMA`, `APG` | En análisis, o aprobado en la primera etapa y a la espera del pago | Sigue retenido |
| `APA`, `APM` | Aprobado | Vuelve al estado anterior |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Rechazado | Sigue retenido, como "No aprobado" |
| `CAN` | El cliente pidió cancelar | Igual que un rechazo |
| `ERR` | Error de integración | Sigue retenido y requiere revisión |

### Reglas de seguridad operativa

- **Retención de Magento:** se usa el estado `holded`. Mientras dura, el panel no permite crear envíos, facturas ni reembolsos. Se puede liberar con el botón **Unhold**.
- **Modo pasivo:** viene activado. Registra las decisiones sin cambiar ningún pedido.
- **Cambios manuales:** si una persona cambia el estado de un pedido retenido, el módulo no lo pisa. Si el pago de `csfm_payway` sigue autorizado sin cobrar, un comentario avisa que hay que cobrarlo o anularlo a mano.
- **Reembolsos:** el módulo nunca reembolsa un pago cobrado. Para reembolsar un pedido rechazado, primero hay que liberarlo con **Unhold**.
- **ClearSale no responde:** se reintenta después de 1, 5, 15, 60, 180, 360 y 720 minutos, unas 22 horas en total. Si todo falla, el pedido sigue retenido y queda un comentario.
- **Pedidos repetidos:** si ClearSale ya tenía el pedido porque se cortó un envío, se sigue consultando su estado. Si es de otra tienda, avisa que falta el prefijo y no acepta decisiones sobre él.
- **Cortes:** el pedido entra en la cola en el mismo guardado que lo crea. Si el proceso se corta, el cron lo retiene y lo envía unos cinco minutos después. Si la decisión no llegó a cobrar o anular en Payway, se repite cada cinco minutos, hasta 12 veces; después, un comentario pide cobrar o anular a mano.
- **Errores:** un problema del módulo no interrumpe la compra. Queda en el registro. Si el pedido no pudo entrar en la cola, se retiene y un comentario lo avisa.

## 4. Requisitos

- Adobe Commerce 2.4.9 con PHP 8.5. También admite PHP 8.4 y Magento Open Source 2.4.9.
- Uno de los dos módulos de Payway de la [sección 2](#2-alcance).
- El cron de Magento en funcionamiento.
- Un sitio público con HTTPS, para recibir el webhook.
- `ApiKey`, `ClientID` y `ClientSecret` de ClearSale.

### `Prisma_Decidir` y PHP 8.5

**La versión pública de `Prisma_Decidir` (1.2.0) no es compatible con PHP 8.5.** Se comprobó leyendo y analizando su código, sin ejecutarlo en una tienda:

- Declara solo PHP 7.3 o 7.4, así que Composer no la instala.
- Aunque se copie a mano, PHP 8.5 emite avisos de código obsoleto en `Config.php`, en `Info.php`, en su módulo de promociones y en su SDK. Magento convierte esos avisos en errores, y el medio de pago puede fallar.

Con PHP 8.5, usa `csfm_payway`. Si prefieres `Prisma_Decidir`, pide a Payway una versión compatible y comprueba que mantenga el código `decidir` y los mismos datos del pago. Si cambian, hay que adaptar `Observer/CaptureCard.php` y `Model/PaywayPayment.php`.

### Particularidades de Adobe Commerce

- **Adobe Commerce en la nube:** agrega el módulo al repositorio del proyecto, en `app/code`, y habilítalo en `app/etc/config.php`. No se puede copiar directamente al servidor.
- **PHP 8.5:** Adobe publicó el parche [AC-17975](https://experienceleague.adobe.com/en/docs/commerce-operations/tools/quality-patches-tool/patches-available-in-qpt/v1-1-83/ac-17975) para errores de 2.4.9 con esa versión. Consulta con tu equipo si corresponde aplicarlo.
- **Pedidos asíncronos (`AsyncOrder`):** viene desactivado. No lo actives para Payway: el pedido se procesaría fuera de la compra y se perderían el titular, el DNI y el fingerprint.
- **Tarjetas de regalo, puntos y crédito de la tienda:** a ClearSale se le informa como pago solo lo cobrado con la tarjeta.

## 5. Instalación

1. Si hay otro módulo de ClearSale, desactívalo para no enviar los pedidos dos veces.
2. Descomprime el ZIP en la raíz de Magento. Los archivos quedan en `app/code/Csfm/ClearSale`.
3. Ejecuta estos comandos:

```bash
bin/magento module:enable Csfm_ClearSale
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

4. Abre **Stores > Configuration > Sales > ClearSale**.
5. Elige el ambiente de pruebas, carga las credenciales y activa el envío. Al guardar se comprueba la conexión.
6. Entrega a ClearSale la URL del webhook que muestra la pantalla.
7. Mantén el modo pasivo durante las primeras pruebas.

Para generar el ZIP desde el repositorio, ejecuta `bin/build.sh`. El archivo queda en `dist/`.

### Ajustes

Todos se pueden definir por sitio web o por vista de tienda.

| Ajuste | Uso | Valor inicial |
|---|---|---|
| Enviar pedidos a ClearSale | Al apagarlo no entran pedidos nuevos; los que estaban en curso terminan su análisis | No |
| Ambiente | Pruebas o producción | Pruebas |
| ApiKey, ClientID, ClientSecret | Credenciales de ClearSale. La ApiKey y el ClientSecret se guardan cifrados | Vacío |
| APP_ID del fingerprint | Identificador que usan los scripts | Primeros 10 caracteres del ClientID |
| Región de análisis | `USA` o `BRA`. La cuenta usada en las pruebas de Argentina funciona con `USA` | `USA` |
| Modo pasivo | Registra sin cambiar pedidos. Los que ya estaban retenidos se liberan o rechazan igual | Sí |
| Documento del comprador | DNI del titular, `taxvat` del cliente o `vat_id` de la facturación | DNI del titular |
| Prefijo del pedido | Imprescindible si varias tiendas, o una tienda y su copia de pruebas, comparten cuenta | Vacío |

Las credenciales también se pueden cargar por línea de comandos con `bin/magento config:sensitive:set`.

## 6. Webhook

ClearSale debe enviar las decisiones a:

```
POST https://TU-DOMINIO/clearsale/webhook/status
```

Si las URL de la tienda incluyen el código de la vista, usa la dirección exacta que muestra la pantalla de ajustes.

```http
Content-Type: application/json
clearsale-apikey: LA_API_KEY_DE_LA_CUENTA

{"ID": "000000123", "Status": "APA", "Score": "12.5"}
```

| Respuesta | Motivo |
|---|---|
| 200 | Decisión recibida |
| 400 | Falta el `ID` o el estado no es válido |
| 401 | La clave falta o es incorrecta |
| 404 | El pedido no existe, no se analizó o es de otra cuenta |
| 409 | El pedido todavía se está enviando, o esta tienda no lo envió |

Si hay un firewall o una CDN, permite esa ruta y no la guardes en caché.

## 7. Datos que se envían

| Grupo | Datos |
|---|---|
| Pedido | Número, fecha, correo, totales, envío, moneda e IP |
| Comprador | Nombre, correo, documento, dirección y teléfono de facturación y de envío |
| Productos | SKU, nombre, precio cobrado, cantidad y categoría |
| Pago | Fecha, importe, medio e ID de la operación de Payway |
| Tarjeta | BIN, últimos 4 dígitos, titular, vencimiento, marca, cuotas y ticket |
| Dispositivo | Identificador de sesión del fingerprint |

Detalles importantes:

- **Moneda:** se envían los importes en la moneda base de la tienda, que es la que cobra el módulo de Payway.
- **Cuotas:** con promociones se envía la cantidad real, no el código del plan. Por ejemplo, el plan 13 son 3 cuotas.
- **Documento:** va con los datos de facturación. En los de envío, solo si recibe la misma persona.
- **Provincia y código postal:** son obligatorios para ClearSale. Si faltan, se envían `XX` y `00000000`.
- **Teléfonos argentinos:** se quitan los prefijos 54, 9, 0 y 15, y se separa el código de área. Los de cuatro dígitos van junto con el número, porque ClearSale admite tres.
- **IP:** se usa la dirección que vio el servidor o el último proxy, no la que puede escribir el comprador. Cloudflare se reconoce solo. Con otra CDN, incluida Fastly en Adobe Commerce en la nube, comprueba que el servidor reciba la IP real del comprador.
- **Tipo de tarjeta:** el débito también se informa como tarjeta. Falta confirmar con ClearSale si prefiere otro tipo.

### Privacidad y seguridad

- Este módulo no lee ni guarda el número completo de la tarjeta ni el CVV.
- El titular y el documento se guardan cifrados hasta que ClearSale acepta el pedido. Si responde con un error, se conservan para poder reenviarlo. Si no se puede enviar, se borran a los siete días.
- El BIN, los últimos 4 dígitos y el vencimiento son los que guarda el módulo de Payway; este módulo no los copia.
- El cliente ve "En revisión" o "No aprobado" en su cuenta, no la palabra fraude.
- Los registros y los comentarios ocultan credenciales y correos.
- La tienda debe informar en su política de privacidad que comparte datos con ClearSale.
- Con la restricción de cookies de Magento activada, el fingerprint espera a que el cliente acepte.
- La política CSP del módulo permite solo `https://device.clearsale.com.br`.

## 8. Uso diario y problemas frecuentes

Cada pedido pagado con Payway muestra un bloque **ClearSale** con el análisis, la decisión y el puntaje. El botón **Enviar a ClearSale o actualizar** consulta el estado o envía un pedido que falta. Requiere un permiso propio, dentro de los de pedidos. Los errores están en `var/log/clearsale.log`.

| Situación | Qué revisar |
|---|---|
| El pedido no se envía | Que el envío esté activado y el cron funcione. Los pedidos creados en el panel no se envían solos |
| "El navegador no lo entregó" | Bloqueadores, consentimiento de cookies o una compra fuera de la tienda web |
| "Con error" | El comentario del pedido indica el motivo. Corrígelo y usa el botón |
| La decisión no llega | La URL y la clave del webhook. La consulta periódica debería traerla igual |
| Faltan titular y DNI | La compra se hizo por GraphQL o con un checkout que no los envía, o pasaron siete días sin envío |

**Antes de desactivar el módulo**, resuelve los pedidos en "En revisión". Al desactivarlo se detienen los envíos y las consultas. Los pedidos retenidos se pueden liberar igual con **Unhold**.

## 9. Qué está probado y qué falta

Pruebas del 30 y 31 de diciembre de 2026 con PHP 8.5 y el código de Magento Open Source 2.4.9, la base de Adobe Commerce. El código propio de Adobe Commerce requiere una licencia y no se pudo usar.

| Área | Estado |
|---|---|
| Compilación de Magento y archivos XML | Correcta |
| Datos del pedido, retención, decisiones, reintentos, duplicados y webhook | 107 comprobaciones con las clases de Magento y respuestas simuladas, sin base de datos |
| Los dos módulos juntos: retención, decisión, cobro, anulación y fallas intermedias | 69 comprobaciones simuladas, hechas durante una auditoría. No están en el repositorio |
| Los dos módulos juntos, al azar | Unas 50.000 compras simuladas con cortes, respuestas perdidas y errores en puntos al azar. Sin cobros perdidos ni dobles con la versión final. No están en el repositorio |
| Login, envío y consulta | Probado con el sandbox real de ClearSale y un pedido de ejemplo, con Magento 2.4.8 y PHP 8.3 |
| Fingerprint | Probado en navegador, con los scripts de ClearSale simulados |
| Tienda Adobe Commerce instalada: base de datos, panel y cron | **Sin probar** |
| Compra real con `csfm_payway` | **Sin probar.** Los dos módulos compilan juntos y su integración se probó con datos simulados |
| Compra real con `Prisma_Decidir` | **Sin probar.** Se integró leyendo el código de su versión 1.2.0 |
| Versiones anteriores a 2.4.9 | Sin soporte |
| Producción | **Sin probar** |

### Lista de validación

- [ ] Instalación junto con uno de los módulos de Payway.
- [ ] Con `csfm_payway` en modo autorizar: la aprobación cobra y el rechazo anula.
- [ ] Instalación en una tienda de pruebas con Adobe Commerce 2.4.9 y PHP 8.5.
- [ ] Compra aprobada con Payway: ClearSale recibe BIN, últimos 4 dígitos, titular, DNI, vencimiento y cuotas.
- [ ] Compra con una promoción en cuotas: llega la cantidad real.
- [ ] Pago rechazado: no se crea ni se envía el pedido.
- [ ] El fingerprint llega a ClearSale con el mismo `SessionID` que el pedido.
- [ ] El pedido retenido se libera al aprobar y queda "No aprobado" al rechazar.
- [ ] ClearSale envía el webhook a un sitio público y el pedido cambia de estado.
- [ ] El sistema de gestión o de envíos del comercio respeta los pedidos retenidos.
- [ ] ClearSale confirma el servidor de producción: `integration.clear.sale` o `integration.clearsale.com.br`.
- [ ] ClearSale confirma el `APP_ID` y cómo tratar las tarjetas de débito.
- [ ] Revisión de código y de seguridad por otra persona.

## 10. Límites conocidos

- **Productos descargables:** el cliente puede bajarlos apenas paga, antes de la decisión.
- **Checkout por GraphQL o aplicaciones propias:** se envía el pedido, pero sin titular, DNI ni fingerprint si la aplicación no los entrega.
- **Envío a varias direcciones:** no se analiza de forma automática. Se puede enviar con el botón del pedido.
- **Recargo financiero:** va en el total del pedido, sin detalle aparte.
- **Idioma:** el panel y los comentarios están solo en español.

## 11. Para desarrolladores

| Archivo en `src/` | Responsabilidad |
|---|---|
| `Observer/CaptureCard.php` | Titular y documento del formulario de Payway |
| `Observer/StartAnalysis.php` | Anota el pedido al guardarlo, y lo retiene al terminar la compra o al confirmarse el pago |
| `Model/Analysis.php` | Retención, envío, reintentos, consultas y decisión |
| `Model/OrderMapper.php` | Convierte el pedido al formato de ClearSale |
| `Model/PaywayPayment.php` | Datos de tarjeta que guarda el módulo de Payway |
| `Model/Client.php` | Comunicación con la API |
| `Model/Records.php` | Tabla `csfm_analysis` |
| `Controller/Webhook/Status.php` | Recepción de decisiones |
| `ViewModel/Fingerprint.php`, `view/frontend/web/js/fingerprint.js` | Scripts y sesión del dispositivo |

El fingerprint no usa RequireJS, por lo que está pensado para Luma y para Hyvä. Para ajustar los datos, usa un plugin de Magento sobre `Csfm\ClearSale\Model\OrderMapper::map`. ClearSale responde error 500 si recibe un campo personalizado que no conoce.

Las pruebas no necesitan una tienda instalada:

```bash
MAGENTO_PATH=/ruta/a/magento php tests/run.php
```

Usa una copia sin compilar, es decir, sin `generated/metadata`.
