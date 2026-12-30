<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Observer;

use Csfm\ClearSale\Model\Analysis;
use Csfm\ClearSale\Model\Log;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Sales\Model\Order;

/**
 * Se confirmó un pago pendiente: el pedido se retiene ya, sin esperar al cron.
 */
class PaymentConfirmed implements ObserverInterface
{
    private Analysis $analysis;
    private Log $log;

    public function __construct(Analysis $analysis, Log $log)
    {
        $this->analysis = $analysis;
        $this->log = $log;
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getData('order');
        if (!$order instanceof Order) {
            return;
        }
        try {
            $this->analysis->paymentConfirmed((int)$order->getId());
        } catch (\Throwable $e) {
            // El cron lo vuelve a intentar.
            $this->log->error((string)$order->getIncrementId(), 'no se pudo retener. ' . $e->getMessage());
        }
    }
}
