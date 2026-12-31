# Complete module guide

[Español](guia.es.md) · **English** · [Português](guia.pt-BR.md)

Documented version: 0.3.3. Last updated: December 31, 2026.

## 1. Summary

This module connects an **Adobe Commerce 2.4.9** store (the commercial version of Magento) to ClearSale. It sends every order charged with Payway Argentina for fraud analysis, holds it until there is a decision, and applies the result.

**Status:** ready for a technical team to validate on a test store. **Do not use it in production yet**, because the tests in [section 9](#9-what-is-tested-and-what-is-missing) are still pending.

This is an independent project. It is not an official product of ClearSale, Payway or Adobe.

## 2. Scope

- **Only payment method:** Payway Argentina, with either of these two modules:
  - **[Payway for Adobe Commerce](https://github.com/Pablovildo/payway-magento)**, code `csfm_payway`. Use version 0.1.3 or later. This is the recommended one: it works with PHP 8.5 and can wait for the ClearSale decision before charging.
  - **`Prisma_Decidir`**, code `decidir`, with or without its promotions add-on, `Prisma_DecidirPromotions`.
- Orders paid with other methods are not sent.
- The quality of the analysis depends on the data. The module sends card, buyer, product and device data. If an optional value is missing, it is left out; nothing is made up.

## 3. How it works

1. **The customer browses.** The module loads the ClearSale scripts and creates a session identifier in the `csfm_sid` cookie.
2. **The customer pays.** The Payway form sends the cardholder and their ID document. This module keeps them in memory during that request. With `csfm_payway`, it replaces them with the ones Payway confirms.
3. **Payway charges.** If it declines the payment, Magento does not create the order and nothing is stored. If it approves, the order enters the analysis queue.
4. **The order is held.** Outside passive mode, it moves right away to "En revisión" (under review).
5. **The order is sent.** The Magento cron does this, usually in under two minutes.
6. **ClearSale decides.** The answer arrives by webhook. As a backup, the module asks after 5, 15, 30 and 60 minutes, then every hour for about seven days.
7. **The module applies the decision** and adds a comment to the order.

### Before or after the charge

| Charging mode | Approved | Rejected |
|---|---|---|
| `csfm_payway`, authorize and charge later | The card is charged | The authorization is voided and the order is canceled |
| `csfm_payway`, charge at purchase | The order is released | It stays on hold. The merchant decides whether to refund |
| `decidir` | The order is released | It stays on hold. The merchant decides whether to refund |

If Payway did not answer when charging, `csfm_payway` leaves the order in "Payment Review". The analysis only starts once the payment is confirmed. At that moment the order is put on hold. If the payment is confirmed by hand with "Get Payment Update", the hold can take up to ten minutes: do not ship the order before then.

### Result for each ClearSale answer

| Codes | Meaning | What happens to the order |
|---|---|---|
| `NVO`, `AMA`, `APG` | Under analysis, or approved in the first stage and waiting for payment | Stays on hold |
| `APA`, `APM` | Approved | Returns to its previous status |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Rejected | Stays on hold, as "No aprobado" (not approved) |
| `CAN` | The customer asked to cancel | Same as a rejection |
| `ERR` | Integration error | Stays on hold and needs review |

### Operating rules

- **Magento hold:** the module uses the `holded` state. While it lasts, the admin does not allow shipments, invoices or refunds. It can be released with the **Unhold** button.
- **Passive mode:** on by default. It records decisions without changing any order.
- **Manual changes:** if a person changes the status of a held order, the module does not override it. If the `csfm_payway` payment is still authorized but not charged, a comment says it must be charged or voided by hand.
- **Refunds:** the module never refunds a charged payment. To refund a rejected order, release it first with **Unhold**.
- **ClearSale does not answer:** it retries after 1, 5, 15, 60, 180, 360 and 720 minutes, about 22 hours in total. If everything fails, the order stays on hold with a comment.
- **Repeated orders:** if ClearSale already had the order because a submission was cut off, the module keeps asking for its status. If it belongs to another store, it warns that the prefix is missing and does not accept decisions for it.
- **Interruptions:** the order enters the queue in the same save that creates it. If the process is cut off, the cron holds it and sends it about five minutes later. If the decision did not get to charge or void in Payway, it is repeated every five minutes, up to 12 times; after that, a comment asks you to charge or void by hand.
- **Errors:** a problem in the module does not interrupt the purchase. It is written to the log. If the order could not enter the queue, it is held and a comment says so.

## 4. Requirements

- Adobe Commerce 2.4.9 with PHP 8.5. PHP 8.4 and Magento Open Source 2.4.9 are also accepted.
- One of the two Payway modules listed in [section 2](#2-scope).
- A working Magento cron.
- A public site with HTTPS, to receive the webhook.
- ClearSale `ApiKey`, `ClientID` and `ClientSecret`.

### `Prisma_Decidir` and PHP 8.5

**The public version of `Prisma_Decidir` (1.2.0) is not compatible with PHP 8.5.** This was checked by reading and analyzing its code, without running it in a store:

- It declares only PHP 7.3 or 7.4, so Composer does not install it.
- Even if copied by hand, PHP 8.5 raises deprecation notices in `Config.php`, `Info.php`, its promotions module and its SDK. Magento turns those notices into errors, and the payment method may fail.

With PHP 8.5, use `csfm_payway`. If you prefer `Prisma_Decidir`, ask Payway for a compatible version and check that it keeps the `decidir` code and the same payment data. If they change, `Observer/CaptureCard.php` and `Model/PaywayPayment.php` must be adapted.

### Adobe Commerce specifics

- **Adobe Commerce on cloud:** add the module to the project repository, in `app/code`, and enable it in `app/etc/config.php`. It cannot be copied straight to the server.
- **PHP 8.5:** Adobe published patch [AC-17975](https://experienceleague.adobe.com/en/docs/commerce-operations/tools/quality-patches-tool/patches-available-in-qpt/v1-1-83/ac-17975) for 2.4.9 errors on that version. Ask your team whether it applies.
- **Asynchronous orders (`AsyncOrder`):** off by default. Do not turn it on for Payway: the order would be processed outside the purchase, and the cardholder, DNI and fingerprint would be lost.
- **Gift cards, reward points and store credit:** only the amount charged to the card is reported to ClearSale as the payment.

## 5. Installation

1. If there is another ClearSale module, disable it so orders are not sent twice.
2. Unzip the file in the Magento root. The files end up in `app/code/Csfm/ClearSale`.
3. Run these commands:

```bash
bin/magento module:enable Csfm_ClearSale
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

4. Open **Stores > Configuration > Sales > ClearSale**.
5. Choose the test environment, enter the credentials and turn on sending. Saving checks the connection.
6. Give ClearSale the webhook URL shown on that screen.
7. Keep passive mode on during the first tests.

To build the ZIP from the repository, run `bin/build.sh`. The file is written to `dist/`.

### Settings

All of them can be set per website or per store view. The screen is in Spanish.

| Setting | Use | Initial value |
|---|---|---|
| Enviar pedidos a ClearSale (send orders) | When off, no new orders enter; those in progress finish their analysis | No |
| Ambiente (environment) | Test or production | Test |
| ApiKey, ClientID, ClientSecret | ClearSale credentials. The ApiKey and the ClientSecret are stored encrypted | Empty |
| APP_ID del fingerprint | Identifier used by the scripts | First 10 characters of the ClientID |
| Región de análisis (analysis region) | `USA` or `BRA`. The account used for the Argentina tests works with `USA` | `USA` |
| Modo pasivo (passive mode) | Records without changing orders. Orders already on hold are still released or rejected | Yes |
| Documento del comprador (buyer document) | Cardholder DNI, customer `taxvat` or billing `vat_id` | Cardholder DNI |
| Prefijo del pedido (order prefix) | Essential if several stores, or a store and its test copy, share an account | Empty |

Credentials can also be set from the command line with `bin/magento config:sensitive:set`.

## 6. Webhook

ClearSale must send decisions to:

```
POST https://YOUR-DOMAIN/clearsale/webhook/status
```

If the store URLs include the store view code, use the exact address shown on the settings screen.

```http
Content-Type: application/json
clearsale-apikey: THE_ACCOUNT_API_KEY

{"ID": "000000123", "Status": "APA", "Score": "12.5"}
```

| Response | Reason |
|---|---|
| 200 | Decision received |
| 400 | The `ID` is missing or the status is not valid |
| 401 | The key is missing or wrong |
| 404 | The order does not exist, was not analyzed or belongs to another account |
| 409 | The order is still being sent, or this store did not send it |

If there is a firewall or a CDN, allow that path and do not cache it.

## 7. Data sent

| Group | Data |
|---|---|
| Order | Number, date, email, totals, shipping, currency and IP |
| Buyer | Name, email, document, billing and shipping address and phone |
| Products | SKU, name, price charged, quantity and category |
| Payment | Date, amount, method and Payway transaction ID |
| Card | BIN, last 4 digits, holder, expiry, brand, installments and ticket |
| Device | Fingerprint session identifier |

Important details:

- **Currency:** amounts are sent in the store's base currency, which is what the Payway module charges.
- **Installments:** with promotions, the real number is sent, not the plan code. For example, plan 13 means 3 installments.
- **Document:** it goes with the billing data. In the shipping data, only if the same person receives the order.
- **State and postal code:** ClearSale requires them. If missing, `XX` and `00000000` are sent.
- **Argentine phones:** the prefixes 54, 9, 0 and 15 are removed and the area code is separated. Four-digit area codes stay with the number, because ClearSale accepts three.
- **IP:** the address seen by the server or by the last proxy is used, not one the buyer can write. Cloudflare is recognized automatically. With another CDN, including Fastly on Adobe Commerce Cloud, check that the server receives the buyer's real IP.
- **Card type:** debit is also reported as a card. ClearSale still has to confirm whether it prefers another type.

### Privacy and security

- This module does not read or store the full card number or the CVV.
- The cardholder and document are stored encrypted until ClearSale accepts the order. If it answers with an error, they are kept so the order can be sent again. If it cannot be sent, they are deleted after seven days.
- The BIN, last 4 digits and expiry are the ones stored by the Payway module; this module does not copy them.
- Customers see "En revisión" (under review) or "No aprobado" (not approved) in their account, not the word fraud.
- Logs and comments hide credentials and email addresses.
- The store must state in its privacy policy that it shares data with ClearSale.
- With Magento's cookie restriction mode on, the fingerprint waits for the customer to accept.
- The module's CSP policy allows only `https://device.clearsale.com.br`.

## 8. Daily use and common problems

Every order paid with Payway shows a **ClearSale** block with the analysis, the decision and the score. The **Enviar a ClearSale o actualizar** (send or refresh) button asks for the status or sends a missing order. It needs its own permission, among the order permissions. Errors are in `var/log/clearsale.log`.

| Situation | What to check |
|---|---|
| The order is not sent | That sending is on and the cron works. Orders created in the admin are not sent automatically |
| "El navegador no lo entregó" (no fingerprint) | Blockers, cookie consent or a purchase made outside the web store |
| "Con error" (error) | The order comment gives the reason. Fix it and use the button |
| The decision does not arrive | The webhook URL and key. The periodic check should still bring it |
| Cardholder and DNI are missing | The purchase used GraphQL or a checkout that does not send them, or seven days passed without a submission |

**Before disabling the module**, resolve the orders under "En revisión". Disabling it stops submissions and checks. Held orders can still be released with **Unhold**.

## 9. What is tested and what is missing

Tests from December 30 and 31, 2026 with PHP 8.5 and the code of Magento Open Source 2.4.9, the base of Adobe Commerce. Adobe Commerce's own code requires a license and could not be used.

| Area | Status |
|---|---|
| Magento compilation and XML files | Correct |
| Order data, hold, decisions, retries, duplicates and webhook | 107 checks with Magento's classes and simulated answers, without a database |
| Both modules together: hold, decision, charge, void and failures in between | 69 simulated checks, made during an audit. They are not in the repository |
| Both modules together, at random | About 50,000 simulated purchases with interruptions, lost answers and errors at random points. No lost or double charges with the final version. They are not in the repository |
| Login, submission and status check | Tested with the real ClearSale sandbox and a sample order, on Magento 2.4.8 and PHP 8.3 |
| Fingerprint | Tested in a browser, with simulated ClearSale scripts |
| Installed Adobe Commerce store: database, admin and cron | **Not tested** |
| Real purchase with `csfm_payway` | **Not tested.** Both modules compile together and their integration was tested with simulated data |
| Real purchase with `Prisma_Decidir` | **Not tested.** It was integrated by reading the code of version 1.2.0 |
| Versions before 2.4.9 | Not supported |
| Production | **Not tested** |

### Validation list

- [ ] Installation together with one of the Payway modules.
- [ ] With `csfm_payway` in authorize mode: an approval charges and a rejection voids.
- [ ] Installation on a test store with Adobe Commerce 2.4.9 and PHP 8.5.
- [ ] Approved Payway purchase: ClearSale receives BIN, last 4 digits, holder, DNI, expiry and installments.
- [ ] Purchase with an installment promotion: the real number arrives.
- [ ] Declined payment: the order is neither created nor sent.
- [ ] The fingerprint reaches ClearSale with the same `SessionID` as the order.
- [ ] A held order is released on approval and becomes "No aprobado" on rejection.
- [ ] ClearSale sends the webhook to a public site and the order changes status.
- [ ] The merchant's ERP or shipping system respects held orders.
- [ ] ClearSale confirms the production server: `integration.clear.sale` or `integration.clearsale.com.br`.
- [ ] ClearSale confirms the `APP_ID` and how to treat debit cards.
- [ ] Code and security review by another person.

## 10. Known limits

- **Downloadable products:** the customer can download them as soon as they pay, before the decision.
- **GraphQL checkout or custom apps:** the order is sent, but without cardholder, DNI or fingerprint if the app does not provide them.
- **Shipping to multiple addresses:** not analyzed automatically. It can be sent with the order button.
- **Financing surcharge:** included in the order total, without a separate line.
- **Language:** the admin screens and comments are in Spanish only.

## 11. For developers

| File in `src/` | Responsibility |
|---|---|
| `Observer/CaptureCard.php` | Cardholder and document from the Payway form |
| `Observer/StartAnalysis.php` | Queues the order when it is saved, and holds it when the purchase ends or the payment is confirmed |
| `Model/Analysis.php` | Hold, submission, retries, checks and decision |
| `Model/OrderMapper.php` | Converts the order to the ClearSale format |
| `Model/PaywayPayment.php` | Card data stored by the Payway module |
| `Model/Client.php` | API communication |
| `Model/Records.php` | `csfm_analysis` table |
| `Controller/Webhook/Status.php` | Receives decisions |
| `ViewModel/Fingerprint.php`, `view/frontend/web/js/fingerprint.js` | Device scripts and session |

The fingerprint does not use RequireJS, so it is designed for both Luma and Hyvä. To adjust the data, use a Magento plugin on `Csfm\ClearSale\Model\OrderMapper::map`. ClearSale answers with error 500 if it receives a custom field it does not know.

The tests do not need an installed store:

```bash
MAGENTO_PATH=/path/to/magento php tests/run.php
```

Use a copy that is not compiled, that is, without `generated/metadata`.
