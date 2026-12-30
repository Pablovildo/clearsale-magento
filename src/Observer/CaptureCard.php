<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Observer;

use Csfm\ClearSale\Model\CheckoutCard;
use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Quote\Api\Data\PaymentInterface;
use Magento\Quote\Model\Quote\Payment;

/**
 * Titular y documento: primero los del formulario; después, si el módulo de Payway los informa, los confirmados.
 */
class CaptureCard implements ObserverInterface
{
    private CheckoutCard $card;

    public function __construct(CheckoutCard $card)
    {
        $this->card = $card;
    }

    public function execute(Observer $observer): void
    {
        if (is_array($observer->getData('card'))) {
            $this->card->confirm((int)$observer->getData('quote_id'), $observer->getData('card'));
            return;
        }
        $payment = $observer->getData('payment_model');
        $data = $observer->getData('data');
        $additional = $data instanceof DataObject ? $data->getData(PaymentInterface::KEY_ADDITIONAL_DATA) : null;
        if ($payment instanceof Payment && $payment->getQuote() && is_array($additional)) {
            $this->card->remember((int)$payment->getQuote()->getId(), $additional);
        }
    }
}
