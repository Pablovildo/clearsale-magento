# Antifraude ClearSale para Adobe Commerce 2.4.9

**Guía completa · Complete guide · Guia completo:** [Español](docs/guia.es.md) · [English](docs/guide.en.md) · [Português](docs/guia.pt-BR.md)

Módulo para Adobe Commerce 2.4.9 (Magento) que envía a ClearSale los pedidos cobrados con **Payway Argentina** y aplica su decisión en la tienda. Es un proyecto independiente, no un producto oficial de ClearSale, Payway ni Adobe.

**Estado: 0.3.3, en desarrollo.** Compila y pasa sus pruebas en memoria con PHP 8.5 y Magento Open Source 2.4.9, la base de Adobe Commerce. El sandbox de ClearSale acepta sus pedidos. Falta probarlo en una tienda Adobe Commerce instalada: no usar en producción.

**Módulo de Payway recomendado:** [Payway para Adobe Commerce](https://github.com/Pablovildo/payway-magento), que funciona con PHP 8.5. También reconoce `Prisma_Decidir`, pero su versión pública (1.2.0) [no es compatible con PHP 8.5](docs/guia.es.md#prisma_decidir-y-php-85).

## Qué hace

- Carga el fingerprint y el mapper en la tienda, y envía el mismo `SessionID` con el pedido.
- Envía BIN, últimos 4 dígitos, titular, DNI, vencimiento, marca, cuotas reales y ticket. No lee el número completo ni el CVV.
- Retiene el pedido con la retención propia de Magento mientras no hay decisión, y reintenta si ClearSale no responde.
- Recibe la decisión por webhook, con una consulta periódica de respaldo.
- Con el módulo de Payway recomendado, puede cobrar recién cuando ClearSale aprueba y anular si rechaza.
- No pisa cambios hechos a mano ni reembolsa por su cuenta.

## Requisitos

- Adobe Commerce o Magento Open Source 2.4.9, con PHP 8.5. También admite PHP 8.4.
- Un módulo de Payway: [Payway para Adobe Commerce](https://github.com/Pablovildo/payway-magento) o `Prisma_Decidir`.
- El cron de Adobe Commerce en funcionamiento.
- `ApiKey`, `ClientID` y `ClientSecret` de ClearSale.

## Instalación

Genera el ZIP con `bin/build.sh`, descomprímelo en la raíz de Magento y ejecuta:

```bash
bin/magento module:enable Csfm_ClearSale
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

Después abre **Stores > Configuration > Sales > ClearSale**, carga las credenciales de sandbox y entrega a ClearSale la URL del webhook. Empieza en **modo pasivo**: registra las decisiones sin cambiar los pedidos.

## Pruebas

No necesitan una tienda instalada ni usan una base de datos. Solo hace falta el código de Magento con sus dependencias:

```bash
MAGENTO_PATH=/ruta/a/magento php tests/run.php
```

Usa una copia sin compilar, es decir, sin `generated/metadata`.
