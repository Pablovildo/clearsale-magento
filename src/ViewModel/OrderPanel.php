<?php
declare(strict_types=1);

namespace Csfm\ClearSale\ViewModel;

use Csfm\ClearSale\Model\Analysis;
use Csfm\ClearSale\Model\Config;
use Csfm\ClearSale\Model\Records;
use Csfm\ClearSale\Model\Status;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Framework\App\RequestInterface;

/**
 * Datos del bloque "ClearSale" en el pedido del panel.
 */
class OrderPanel implements ArgumentInterface
{
    private RequestInterface $request;
    private OrderRepositoryInterface $orders;
    private Records $records;
    private UrlInterface $url;
    private AuthorizationInterface $authorization;

    public function __construct(
        RequestInterface $request,
        OrderRepositoryInterface $orders,
        Records $records,
        UrlInterface $url,
        AuthorizationInterface $authorization
    ) {
        $this->request = $request;
        $this->orders = $orders;
        $this->records = $records;
        $this->url = $url;
        $this->authorization = $authorization;
    }

    public function isVisible(): bool
    {
        $method = $this->orders->get($this->orderId())->getPayment()->getMethod();
        return in_array($method, Config::PAYMENT_METHODS, true);
    }

    /** @return string[] Etiqueta => valor */
    public function rows(): array
    {
        $record = $this->records->find($this->orderId());
        if (!$record) {
            return [(string)__('Análisis') => (string)__('Sin enviar')];
        }
        $states = [
            Analysis::WAITING => __('Esperando la confirmación del pago'),
            Analysis::QUEUED => __('En cola'),
            Analysis::SENT => __('Esperando la decisión'),
            Analysis::DONE => __('Terminado'),
            Analysis::FAILED => __('Con error'),
            Analysis::SKIPPED => __('No enviado: pedido cancelado'),
        ];
        $rows = [
            (string)__('Análisis') => (string)($states[$record['state']] ?? $record['state']),
            (string)__('Decisión') => $record['code'] ? Status::label($record['code']) . " ({$record['code']})" : '',
            (string)__('Puntaje') => (string)$record['score'],
            (string)__('ID en ClearSale') => (string)$record['reference'],
            (string)__('Fingerprint') => $record['has_fingerprint'] ? (string)__('Sí') : (string)__('El navegador no lo entregó'),
        ];
        return array_filter($rows, 'strlen');
    }

    public function canSync(): bool
    {
        return $this->authorization->isAllowed('Csfm_ClearSale::sync');
    }

    public function syncUrl(): string
    {
        return $this->url->getUrl('csfm_clearsale/order/sync', ['order_id' => $this->orderId()]);
    }

    private function orderId(): int
    {
        return (int)$this->request->getParam('order_id');
    }
}
