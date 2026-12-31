<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Controller\Webhook;

use Csfm\ClearSale\Model\Analysis;
use Csfm\ClearSale\Model\Config;
use Csfm\ClearSale\Model\Records;
use Csfm\ClearSale\Model\Status as ClearSaleStatus;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Sales\Model\ResourceModel\Order as OrderResource;
use Magento\Sales\Model\OrderFactory;

/**
 * Recibe las decisiones de ClearSale: POST /clearsale/webhook/status
 */
class Status implements HttpPostActionInterface, CsrfAwareActionInterface
{
    private Http $request;
    private JsonFactory $jsonFactory;
    private Config $config;
    private Records $records;
    private Analysis $analysis;
    private OrderFactory $orderFactory;
    private OrderResource $orderResource;

    public function __construct(
        Http $request,
        JsonFactory $jsonFactory,
        Config $config,
        Records $records,
        Analysis $analysis,
        OrderFactory $orderFactory,
        OrderResource $orderResource
    ) {
        $this->request = $request;
        $this->jsonFactory = $jsonFactory;
        $this->config = $config;
        $this->records = $records;
        $this->analysis = $analysis;
        $this->orderFactory = $orderFactory;
        $this->orderResource = $orderResource;
    }

    public function execute()
    {
        $key = (string)$this->request->getHeader('clearsale-apikey');
        if ($key === '' || !$this->config->isKnownApiKey($key)) {
            return $this->reply(401, 'Clave no válida.');
        }

        $body = json_decode((string)$this->request->getContent(), true);
        $reference = $body['ID'] ?? null;
        $code = $body['Status'] ?? null;
        if (!is_scalar($reference) || !is_string($code) || ClearSaleStatus::group($code) === null) {
            return $this->reply(400, 'ID o Status no válido.');
        }

        $record = $this->records->findByReference((string)$reference);
        if (!$record || !$this->isOwner($key, (int)$record['order_id'])) {
            return $this->reply(404, 'Pedido no encontrado.');
        }

        $score = $body['Score'] ?? '';
        $score = is_scalar($score) ? mb_substr(strip_tags((string)$score), 0, 20) : '';
        if (!$this->analysis->receive((int)$record['order_id'], $code, $score)) {
            // Todavía se procesa el envío: la consulta periódica recogerá la decisión.
            return $this->reply(409, 'Pedido en proceso de envío, o no enviado por esta tienda.');
        }
        return $this->reply(200, 'ok');
    }

    /** Con varias cuentas, cada clave solo decide sobre los pedidos de su tienda. */
    private function isOwner(string $key, int $orderId): bool
    {
        $order = $this->orderFactory->create();
        $this->orderResource->load($order, $orderId);
        return $order->getId() && hash_equals($this->config->apiKey((int)$order->getStoreId()), $key);
    }

    private function reply(int $code, string $message): Json
    {
        return $this->jsonFactory->create()->setHttpResponseCode($code)->setData(['message' => $message]);
    }

    /** La clave de la cabecera reemplaza al form_key. */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }
}
