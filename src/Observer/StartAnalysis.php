<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Observer;

use Csfm\ClearSale\Model\Analysis;
use Csfm\ClearSale\Model\CheckoutCard;
use Csfm\ClearSale\Model\Config;
use Csfm\ClearSale\Model\Log;
use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Model\Quote;
use Magento\Sales\Model\Order;

/**
 * Un cliente terminó de pagar: el pedido entra en la cola de análisis.
 *
 * Escucha tres momentos de la compra. Antes de guardar marca el pedido, para no confundirlo con otros
 * que se guardan. Al guardarlo lo anota en la misma transacción. Al terminar la compra lo retiene.
 */
class StartAnalysis implements ObserverInterface
{
    public const COOKIE = 'csfm_sid';

    /** Marca en memoria: el pedido viene de una compra y todavía no se anotó. */
    private const FLAG = 'csfm_clearsale_new';

    /** Margen para que la compra termine sola antes de que el cron tome el pedido. */
    private const DELAY = 300;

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
        $name = $observer->getEvent() ? (string)$observer->getEvent()->getName() : '';
        if ($name === 'sales_model_service_quote_submit_before') {
            $observer->getData('order')->setData(self::FLAG, true);
        } elseif ($name === 'sales_order_save_after') {
            $this->register($observer->getData('order'));
        } else {
            $this->start($observer);
        }
    }

    private function register(Order $order): void
    {
        if (!$order->getData(self::FLAG)) {
            return;
        }
        $order->unsetData(self::FLAG);
        try {
            if ($this->isEligible($order)) {
                $this->analysis->register($order, $this->session(), $this->card->get((int)$order->getQuoteId()), self::DELAY);
            }
        } catch (DeadlockException | LockWaitException $e) {
            throw $e; // La base ya deshizo la transacción: seguir guardaría un pedido incompleto.
        } catch (\Throwable $e) {
            // Se vuelve a intentar al terminar la compra.
            $this->log->error((string)$order->getIncrementId(), 'no se pudo anotar. ' . $e->getMessage());
        }
    }

    private function isEligible(Order $order): bool
    {
        // En revisión de pago, Payway todavía no confirmó el cobro: el análisis espera.
        $states = [Order::STATE_PROCESSING, Order::STATE_COMPLETE, Order::STATE_PAYMENT_REVIEW];
        return in_array($order->getState(), $states, true)
            && in_array($order->getPayment()->getMethod(), Config::PAYMENT_METHODS, true)
            && $this->config->isReady((int)$order->getStoreId())
            && $this->appState->getAreaCode() !== Area::AREA_ADMINHTML;
    }

    /** SessionID del navegador, o vacío si no es válido. */
    private function session(): string
    {
        $session = (string)$this->cookies->getCookie(self::COOKIE);
        return preg_match('/^[a-f0-9]{8}(-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $session) ? $session : '';
    }

    private function start(Observer $observer): void
    {
        $order = $observer->getData('order');
        $quote = $observer->getData('quote');
        if (!$order instanceof Order || !$quote instanceof Quote) {
            return;
        }
        $card = $this->card->take((int)$quote->getId());
        try {
            if (!$this->isEligible($order)) {
                return;
            }
            $this->analysis->start($order, $this->session(), $card);
            if ((string)$this->cookies->getCookie(self::COOKIE) !== '') {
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
