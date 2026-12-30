<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Controller\Adminhtml\Order;

use Csfm\ClearSale\Model\Analysis;
use Csfm\ClearSale\Model\Config;
use Csfm\ClearSale\Model\Log;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Sales\Api\OrderRepositoryInterface;

/**
 * Botón "Enviar a ClearSale o actualizar" del pedido.
 */
class Sync extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Csfm_ClearSale::sync';

    private OrderRepositoryInterface $orders;
    private Analysis $analysis;
    private Config $config;
    private Log $log;

    public function __construct(
        Context $context,
        OrderRepositoryInterface $orders,
        Analysis $analysis,
        Config $config,
        Log $log
    ) {
        parent::__construct($context);
        $this->orders = $orders;
        $this->analysis = $analysis;
        $this->config = $config;
        $this->log = $log;
    }

    public function execute()
    {
        $orderId = (int)$this->getRequest()->getParam('order_id');
        try {
            $order = $this->orders->get($orderId);
            if (!in_array($order->getPayment()->getMethod(), Config::PAYMENT_METHODS, true)
                || !$this->config->hasCredentials((int)$order->getStoreId())
            ) {
                $this->messageManager->addErrorMessage(__('Solo se analizan pedidos pagados con Payway y con las credenciales de ClearSale cargadas.'));
            } else {
                $this->messageManager->addNoticeMessage($this->analysis->sync($order));
            }
        } catch (\Exception $e) {
            $this->messageManager->addErrorMessage('ClearSale: ' . $this->log->redact($e->getMessage()));
        }
        return $this->resultRedirectFactory->create()->setPath('sales/order/view', ['order_id' => $orderId]);
    }
}
