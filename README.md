# Antifraude ClearSale para Magento 2

**Guía completa · Complete guide · Guia completo:** [Español](docs/guia.es.md) · [English](docs/guide.en.md) · [Português](docs/guia.pt-BR.md)

Módulo de Magento 2 que envía a ClearSale los pedidos cobrados con **Payway Argentina** y aplica su decisión en la tienda. Es un proyecto independiente, no un producto oficial de ClearSale, Payway ni Adobe.

**Estado: 0.1.0, en desarrollo.** Compila con Magento Open Source 2.4.8, su lógica pasa las pruebas en memoria y el sandbox de ClearSale acepta sus pedidos. Falta probarlo en una tienda instalada: no usar en producción.

## Qué hace

- Carga el fingerprint y el mapper en la tienda, y envía el mismo `SessionID` con el pedido.
- Envía BIN, últimos 4 dígitos, titular, DNI, vencimiento, marca, cuotas reales y ticket. No lee el número completo ni el CVV.
- Retiene el pedido con la retención propia de Magento mientras no hay decisión, y reintenta si ClearSale no responde.
- Recibe la decisión por webhook, con una consulta periódica de respaldo.
- No pisa cambios hechos a mano ni reembolsa por su cuenta.

## Requisitos

- Magento 2.4 y PHP 7.4 o superior.
- El módulo de Payway para Magento (`Prisma_Decidir`). [Revisa sus versiones compatibles](docs/guia.es.md#4-requisitos).
- El cron de Magento en funcionamiento.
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
