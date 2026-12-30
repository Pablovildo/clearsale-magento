<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Observer;

use Csfm\ClearSale\Model\Analysis;
use Csfm\ClearSale\Model\CheckoutCard;
use Csfm\ClearSale\Model\Config;
use Csfm\ClearSale\Model\Log;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

/**
 * Un cliente terminó de pagar: el pedido entra en la cola de análisis.
 */
class StartAnalysis implements ObserverInterface
{
    public const COOKIE = 'csfm_sid';

    private Config $config;
    private Analysis $analysis;
    private CheckoutCard $card;
    private Log $log;
    private State $appState;
    private CookieManagerInterface $cookies;
    private CookieMetadataFactory $cookieMetadata;

    public function __construct(
        Config $config,
        Analysis $analysis,
        CheckoutCard $card,
        Log $log,
        State $appState,
        CookieManagerInterface $cookies,
        CookieMetadataFactory $cookieMetadata
    ) {
        $this->config = $config;
        $this->analysis = $analysis;
        $this->card = $card;
        $this->log = $log;
        $this->appState = $appState;
        $this->cookies = $cookies;
        $this->cookieMetadata = $cookieMetadata;
    }

    public function execute(Observer $observer): void
    {
        $order = $observer->getData('order');
        $quote = $observer->getData('quote');
        if (!$order instanceof Order || !$quote instanceof Quote) {
            return;
        }
        $card = $this->card->take((int)$quote->getId());
        try {
            // En revisión de pago, Payway todavía no confirmó el cobro: el análisis espera.
            $states = [Order::STATE_PROCESSING, Order::STATE_COMPLETE, Order::STATE_PAYMENT_REVIEW];
            if (!in_array($order->getState(), $states, true)
                || !in_array($order->getPayment()->getMethod(), Config::PAYMENT_METHODS, true)
                || !$this->config->isReady((int)$order->getStoreId())
                || $this->appState->getAreaCode() === Area::AREA_ADMINHTML
            ) {
                return;
            }
            $session = (string)$this->cookies->getCookie(self::COOKIE);
            $isValid = (bool)preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/', $session);
            $this->analysis->start($order, $isValid ? $session : '', $card);
            if ($session !== '') {
                // La próxima compra empieza con otro identificador.
                $metadata = $this->cookieMetadata->createCookieMetadata()->setPath('/');
                $this->cookies->deleteCookie(self::COOKIE, $metadata);
            }
        } catch (\Throwable $e) {
            // El cliente ya pagó: un problema acá no puede romper la compra.
            $this->log->error((string)$order->getIncrementId(), 'no se pudo iniciar el análisis. ' . $e->getMessage());
        }
    }
}
