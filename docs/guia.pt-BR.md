# Guia completo do módulo

[Español](guia.es.md) · [English](guide.en.md) · **Português**

Versão documentada: 0.3.3. Última atualização: 31 de dezembro de 2026.

## 1. Resumo

Este módulo conecta uma loja **Adobe Commerce 2.4.9** (a versão comercial do Magento) à ClearSale. Ele envia cada pedido cobrado com a Payway Argentina para análise de fraude, retém o pedido enquanto não há decisão e aplica o resultado.

**Estado:** pronto para que uma equipe técnica valide em uma loja de testes. **Ainda não deve ser usado em produção**, porque faltam os testes da [seção 9](#9-o-que-foi-testado-e-o-que-falta).

É um projeto independente. Não é um produto oficial da ClearSale, da Payway nem da Adobe.

## 2. Escopo

- **Único meio de pagamento:** Payway Argentina, com qualquer um destes dois módulos:
  - **[Payway para Adobe Commerce](https://github.com/Pablovildo/payway-magento)**, código `csfm_payway`. Use a versão 0.1.3 ou posterior. É o recomendado: funciona com PHP 8.5 e pode esperar a decisão da ClearSale antes de cobrar.
  - **`Prisma_Decidir`**, código `decidir`, com ou sem seu complemento de promoções, `Prisma_DecidirPromotions`.
- Pedidos com outros meios de pagamento não são enviados.
- A qualidade da análise depende dos dados. O módulo envia os do cartão, do comprador, dos produtos e do dispositivo. Se falta um dado opcional, ele é omitido; nada é inventado.

## 3. Como funciona

1. **O cliente navega.** O módulo carrega os scripts da ClearSale e cria um identificador de sessão no cookie `csfm_sid`.
2. **O cliente paga.** O formulário da Payway envia o titular e seu documento. Este módulo os mantém em memória durante essa requisição. Com `csfm_payway`, são substituídos pelos que a Payway confirma.
3. **A Payway cobra.** Se recusa o pagamento, o Magento não cria o pedido e nada é guardado. Se aprova, o pedido entra na fila de análise.
4. **O pedido é retido.** Fora do modo passivo, passa imediatamente para "En revisión" (em revisão).
5. **O pedido é enviado.** O cron do Magento faz isso, normalmente em menos de dois minutos.
6. **A ClearSale decide.** A resposta chega por webhook. Como reserva, o módulo consulta após 5, 15, 30 e 60 minutos, e depois a cada hora durante cerca de sete dias.
7. **O módulo aplica a decisão** e adiciona um comentário ao pedido.

### Antes ou depois da cobrança

| Forma de cobrança | Aprovado | Recusado |
|---|---|---|
| `csfm_payway`, autorizar e cobrar depois | É cobrado | A autorização é anulada e o pedido é cancelado |
| `csfm_payway`, cobrar na compra | O pedido é liberado | Continua retido. A loja decide se reembolsa |
| `decidir` | O pedido é liberado | Continua retido. A loja decide se reembolsa |

Se a Payway não respondeu na cobrança, o `csfm_payway` deixa o pedido em "Payment Review". A análise só começa quando o pagamento é confirmado. Nesse momento o pedido fica retido. Se o pagamento for confirmado à mão com "Get Payment Update", a retenção pode levar até dez minutos: não envie o pedido antes disso.

### Resultado conforme a resposta da ClearSale

| Códigos | Significado | O que acontece com o pedido |
|---|---|---|
| `NVO`, `AMA`, `APG` | Em análise, ou aprovado na primeira etapa e aguardando o pagamento | Continua retido |
| `APA`, `APM` | Aprovado | Volta ao status anterior |
| `RPM`, `RPA`, `RPP`, `SUS`, `FRD` | Recusado | Continua retido, como "No aprobado" (não aprovado) |
| `CAN` | O cliente pediu o cancelamento | Igual a uma recusa |
| `ERR` | Erro de integração | Continua retido e precisa de revisão |

### Regras de segurança operacional

- **Retenção do Magento:** é usado o estado `holded`. Enquanto dura, o painel não permite criar envios, faturas nem reembolsos. Pode ser liberado com o botão **Unhold**.
- **Modo passivo:** vem ativado. Registra as decisões sem alterar nenhum pedido.
- **Alterações manuais:** se uma pessoa muda o status de um pedido retido, o módulo não sobrescreve. Se o pagamento do `csfm_payway` continuar autorizado sem cobrança, um comentário avisa que é preciso cobrá-lo ou anulá-lo à mão.
- **Reembolsos:** o módulo nunca reembolsa um pagamento cobrado. Para reembolsar um pedido recusado, primeiro é preciso liberá-lo com **Unhold**.
- **A ClearSale não responde:** há novas tentativas após 1, 5, 15, 60, 180, 360 e 720 minutos, cerca de 22 horas no total. Se tudo falha, o pedido continua retido e fica um comentário.
- **Pedidos repetidos:** se a ClearSale já tinha o pedido porque um envio foi interrompido, o módulo continua consultando seu status. Se é de outra loja, avisa que falta o prefixo e não aceita decisões sobre ele.
- **Interrupções:** o pedido entra na fila no mesmo salvamento que o cria. Se o processo for interrompido, o cron o retém e o envia cerca de cinco minutos depois. Se a decisão não chegou a cobrar ou anular na Payway, ela é repetida a cada cinco minutos, até 12 vezes; depois, um comentário pede para cobrar ou anular à mão.
- **Erros:** um problema do módulo não interrompe a compra. Fica no registro. Se o pedido não pôde entrar na fila, ele é retido e um comentário avisa.

## 4. Requisitos

- Adobe Commerce 2.4.9 com PHP 8.5. Também aceita PHP 8.4 e Magento Open Source 2.4.9.
- Um dos dois módulos da Payway da [seção 2](#2-escopo).
- O cron do Magento em funcionamento.
- Um site público com HTTPS, para receber o webhook.
- `ApiKey`, `ClientID` e `ClientSecret` da ClearSale.

### `Prisma_Decidir` e PHP 8.5

**A versão pública do `Prisma_Decidir` (1.2.0) não é compatível com PHP 8.5.** Isso foi verificado lendo e analisando seu código, sem executá-lo em uma loja:

- Declara apenas PHP 7.3 ou 7.4, por isso o Composer não a instala.
- Mesmo copiada manualmente, o PHP 8.5 emite avisos de código obsoleto em `Config.php`, em `Info.php`, em seu módulo de promoções e em seu SDK. O Magento converte esses avisos em erros, e o meio de pagamento pode falhar.

Com PHP 8.5, use o `csfm_payway`. Se preferir o `Prisma_Decidir`, peça à Payway uma versão compatível e confira se ela mantém o código `decidir` e os mesmos dados do pagamento. Se mudarem, é preciso adaptar `Observer/CaptureCard.php` e `Model/PaywayPayment.php`.

### Particularidades do Adobe Commerce

- **Adobe Commerce na nuvem:** adicione o módulo ao repositório do projeto, em `app/code`, e habilite-o em `app/etc/config.php`. Não é possível copiá-lo diretamente para o servidor.
- **PHP 8.5:** a Adobe publicou o patch [AC-17975](https://experienceleague.adobe.com/en/docs/commerce-operations/tools/quality-patches-tool/patches-available-in-qpt/v1-1-83/ac-17975) para erros da 2.4.9 com essa versão. Consulte sua equipe para saber se deve ser aplicado.
- **Pedidos assíncronos (`AsyncOrder`):** vem desativado. Não o ative para a Payway: o pedido seria processado fora da compra e se perderiam o titular, o DNI e o fingerprint.
- **Vales-presente, pontos e crédito da loja:** à ClearSale é informado como pagamento apenas o valor cobrado no cartão.

## 5. Instalação

1. Se houver outro módulo da ClearSale, desative-o para não enviar os pedidos duas vezes.
2. Descompacte o ZIP na raiz do Magento. Os arquivos ficam em `app/code/Csfm/ClearSale`.
3. Execute estes comandos:

```bash
bin/magento module:enable Csfm_ClearSale
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
bin/magento cache:flush
```

4. Abra **Stores > Configuration > Sales > ClearSale**.
5. Escolha o ambiente de testes, preencha as credenciais e ative o envio. Ao salvar, a conexão é verificada.
6. Entregue à ClearSale a URL do webhook exibida na tela.
7. Mantenha o modo passivo durante os primeiros testes.

Para gerar o ZIP a partir do repositório, execute `bin/build.sh`. O arquivo fica em `dist/`.

### Configurações

Todas podem ser definidas por site ou por visão de loja. A tela está em espanhol.

| Configuração | Uso | Valor inicial |
|---|---|---|
| Enviar pedidos a ClearSale | Ao desligar, não entram pedidos novos; os que estavam em andamento terminam a análise | Não |
| Ambiente | Testes ou produção | Testes |
| ApiKey, ClientID, ClientSecret | Credenciais da ClearSale. A ApiKey e o ClientSecret são guardados criptografados | Vazio |
| APP_ID del fingerprint | Identificador usado pelos scripts | Primeiros 10 caracteres do ClientID |
| Región de análisis (região) | `USA` ou `BRA`. A conta usada nos testes da Argentina funciona com `USA` | `USA` |
| Modo pasivo (modo passivo) | Registra sem alterar pedidos. Os que já estavam retidos são liberados ou recusados da mesma forma | Sim |
| Documento del comprador | DNI do titular, `taxvat` do cliente ou `vat_id` da cobrança | DNI do titular |
| Prefijo del pedido (prefixo) | Indispensável se várias lojas, ou uma loja e sua cópia de testes, compartilham a conta | Vazio |

As credenciais também podem ser definidas pela linha de comando com `bin/magento config:sensitive:set`.

## 6. Webhook

A ClearSale deve enviar as decisões para:

```
POST https://SEU-DOMINIO/clearsale/webhook/status
```

Se as URLs da loja incluem o código da visão, use o endereço exato exibido na tela de configurações.

```http
Content-Type: application/json
clearsale-apikey: A_API_KEY_DA_CONTA

{"ID": "000000123", "Status": "APA", "Score": "12.5"}
```

| Resposta | Motivo |
|---|---|
| 200 | Decisão recebida |
| 400 | Falta o `ID` ou o status não é válido |
| 401 | A chave falta ou está incorreta |
| 404 | O pedido não existe, não foi analisado ou é de outra conta |
| 409 | O pedido ainda está sendo enviado, ou esta loja não o enviou |

Se houver um firewall ou uma CDN, libere essa rota e não a guarde em cache.

## 7. Dados enviados

| Grupo | Dados |
|---|---|
| Pedido | Número, data, e-mail, totais, frete, moeda e IP |
| Comprador | Nome, e-mail, documento, endereço e telefone de cobrança e de entrega |
| Produtos | SKU, nome, preço cobrado, quantidade e categoria |
| Pagamento | Data, valor, meio e ID da operação da Payway |
| Cartão | BIN, últimos 4 dígitos, titular, validade, bandeira, parcelas e ticket |
| Dispositivo | Identificador de sessão do fingerprint |

Detalhes importantes:

- **Moeda:** os valores são enviados na moeda base da loja, que é a cobrada pelo módulo da Payway.
- **Parcelas:** com promoções, é enviada a quantidade real, não o código do plano. Por exemplo, o plano 13 são 3 parcelas.
- **Documento:** vai com os dados de cobrança. Nos de entrega, somente se a mesma pessoa recebe.
- **Província e CEP:** são obrigatórios para a ClearSale. Se faltam, são enviados `XX` e `00000000`.
- **Telefones argentinos:** são removidos os prefixos 54, 9, 0 e 15, e o código de área é separado. Os de quatro dígitos vão junto com o número, porque a ClearSale aceita três.
- **IP:** é usado o endereço visto pelo servidor ou pelo último proxy, não o que o comprador pode escrever. A Cloudflare é reconhecida automaticamente. Com outra CDN, incluindo a Fastly no Adobe Commerce na nuvem, verifique se o servidor recebe o IP real do comprador.
- **Tipo de cartão:** o débito também é informado como cartão. Falta confirmar com a ClearSale se prefere outro tipo.

### Privacidade e segurança

- Este módulo não lê nem guarda o número completo do cartão nem o CVV.
- O titular e o documento são guardados criptografados até a ClearSale aceitar o pedido. Se ela responder com um erro, são mantidos para permitir o reenvio. Se não for possível enviar, são apagados após sete dias.
- O BIN, os últimos 4 dígitos e a validade são os guardados pelo módulo da Payway; este módulo não os copia.
- O cliente vê "En revisión" (em revisão) ou "No aprobado" (não aprovado) em sua conta, não a palavra fraude.
- Os registros e os comentários ocultam credenciais e e-mails.
- A loja deve informar em sua política de privacidade que compartilha dados com a ClearSale.
- Com a restrição de cookies do Magento ativada, o fingerprint espera o cliente aceitar.
- A política CSP do módulo permite apenas `https://device.clearsale.com.br`.

## 8. Uso diário e problemas frequentes

Cada pedido pago com a Payway mostra um bloco **ClearSale** com a análise, a decisão e a pontuação. O botão **Enviar a ClearSale o actualizar** (enviar ou atualizar) consulta o status ou envia um pedido que falta. Exige uma permissão própria, dentro das de pedidos. Os erros ficam em `var/log/clearsale.log`.

| Situação | O que verificar |
|---|---|
| O pedido não é enviado | Se o envio está ativado e o cron funciona. Pedidos criados no painel não são enviados automaticamente |
| "El navegador no lo entregó" (sem fingerprint) | Bloqueadores, consentimento de cookies ou uma compra fora da loja web |
| "Con error" (com erro) | O comentário do pedido indica o motivo. Corrija e use o botão |
| A decisão não chega | A URL e a chave do webhook. A consulta periódica deveria trazê-la mesmo assim |
| Faltam titular e DNI | A compra foi feita por GraphQL ou com um checkout que não os envia, ou passaram sete dias sem envio |

**Antes de desativar o módulo**, resolva os pedidos em "En revisión". Ao desativá-lo, param os envios e as consultas. Os pedidos retidos ainda podem ser liberados com **Unhold**.

## 9. O que foi testado e o que falta

Testes de 30 e 31 de dezembro de 2026 com PHP 8.5 e o código do Magento Open Source 2.4.9, a base do Adobe Commerce. O código próprio do Adobe Commerce exige licença e não pôde ser usado.

| Área | Estado |
|---|---|
| Compilação do Magento e arquivos XML | Correta |
| Dados do pedido, retenção, decisões, novas tentativas, duplicados e webhook | 107 verificações com as classes do Magento e respostas simuladas, sem banco de dados |
| Os dois módulos juntos: retenção, decisão, cobrança, anulação e falhas intermediárias | 69 verificações simuladas, feitas durante uma auditoria. Não estão no repositório |
| Os dois módulos juntos, ao acaso | Cerca de 50.000 compras simuladas com interrupções, respostas perdidas e erros em pontos aleatórios. Sem cobranças perdidas nem duplicadas com a versão final. Não estão no repositório |
| Login, envio e consulta | Testado com o sandbox real da ClearSale e um pedido de exemplo, com Magento 2.4.8 e PHP 8.3 |
| Fingerprint | Testado em navegador, com os scripts da ClearSale simulados |
| Loja Adobe Commerce instalada: banco de dados, painel e cron | **Não testado** |
| Compra real com `csfm_payway` | **Não testado.** Os dois módulos compilam juntos e sua integração foi testada com dados simulados |
| Compra real com `Prisma_Decidir` | **Não testado.** Foi integrado lendo o código da versão 1.2.0 |
| Versões anteriores à 2.4.9 | Sem suporte |
| Produção | **Não testado** |

### Lista de validação

- [ ] Instalação junto com um dos módulos da Payway.
- [ ] Com `csfm_payway` no modo autorizar: a aprovação cobra e a recusa anula.
- [ ] Instalação em uma loja de testes com Adobe Commerce 2.4.9 e PHP 8.5.
- [ ] Compra aprovada com a Payway: a ClearSale recebe BIN, últimos 4 dígitos, titular, DNI, validade e parcelas.
- [ ] Compra com uma promoção parcelada: chega a quantidade real.
- [ ] Pagamento recusado: o pedido não é criado nem enviado.
- [ ] O fingerprint chega à ClearSale com o mesmo `SessionID` do pedido.
- [ ] O pedido retido é liberado ao aprovar e fica "No aprobado" ao recusar.
- [ ] A ClearSale envia o webhook a um site público e o pedido muda de status.
- [ ] O sistema de gestão ou de envios da loja respeita os pedidos retidos.
- [ ] A ClearSale confirma o servidor de produção: `integration.clear.sale` ou `integration.clearsale.com.br`.
- [ ] A ClearSale confirma o `APP_ID` e como tratar os cartões de débito.
- [ ] Revisão de código e de segurança por outra pessoa.

## 10. Limites conhecidos

- **Produtos para download:** o cliente pode baixá-los assim que paga, antes da decisão.
- **Checkout por GraphQL ou aplicativos próprios:** o pedido é enviado, mas sem titular, DNI nem fingerprint se o aplicativo não os fornece.
- **Envio para vários endereços:** não é analisado automaticamente. Pode ser enviado com o botão do pedido.
- **Acréscimo financeiro:** vai no total do pedido, sem detalhe separado.
- **Idioma:** o painel e os comentários estão apenas em espanhol.

## 11. Para desenvolvedores

| Arquivo em `src/` | Responsabilidade |
|---|---|
| `Observer/CaptureCard.php` | Titular e documento do formulário da Payway |
| `Observer/StartAnalysis.php` | Registra o pedido ao salvá-lo e o retém ao terminar a compra ou ao confirmar o pagamento |
| `Model/Analysis.php` | Retenção, envio, novas tentativas, consultas e decisão |
| `Model/OrderMapper.php` | Converte o pedido para o formato da ClearSale |
| `Model/PaywayPayment.php` | Dados de cartão guardados pelo módulo da Payway |
| `Model/Client.php` | Comunicação com a API |
| `Model/Records.php` | Tabela `csfm_analysis` |
| `Controller/Webhook/Status.php` | Recebimento de decisões |
| `ViewModel/Fingerprint.php`, `view/frontend/web/js/fingerprint.js` | Scripts e sessão do dispositivo |

O fingerprint não usa RequireJS, por isso foi pensado para Luma e para Hyvä. Para ajustar os dados, use um plugin do Magento sobre `Csfm\ClearSale\Model\OrderMapper::map`. A ClearSale responde com erro 500 se recebe um campo personalizado que não conhece.

Os testes não precisam de uma loja instalada:

```bash
MAGENTO_PATH=/caminho/do/magento php tests/run.php
```

Use uma cópia não compilada, ou seja, sem `generated/metadata`.
