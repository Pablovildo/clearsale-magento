<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

use Magento\Sales\Api\Data\OrderPaymentInterface;

/**
 * Lee del pago lo que guardó Csfm_Payway o Prisma_Decidir y lo pasa al formato de ClearSale.
 */
class PaywayPayment
{
    private const CREDIT_CARD = 1;
    private const OTHER_CARD = 4;

    /** Códigos de medio de pago de Payway con tabla propia en ClearSale. */
    private const CARD_TYPES = [
        1 => 3, 31 => 3, 114 => 3, // Visa: crédito, débito y prepaga
        104 => 2, 105 => 2, 116 => 2, 118 => 2, 133 => 2, 142 => 2, // Mastercard
        106 => 2, 136 => 2, // Maestro
        8 => 1, 135 => 1, // Diners
        65 => 5, 111 => 5, // American Express
    ];

    /** @param array $card Titular y documento capturados en el checkout */
    public function map(OrderPaymentInterface $payment, array $card, string $date): array
    {
        $info = (array)$payment->getAdditionalInformation();
        $response = json_decode((string)$payment->getCcDebugResponseBody(), true);
        $response = is_array($response) ? $response : [];
        $bin = $this->digits($response['bin'] ?? $info['bin'] ?? '');

        $data = [
            'Date' => $date,
            'Amount' => round((float)$payment->getBaseAmountOrdered(), 4),
            'Type' => self::CREDIT_CARD,
            'QtyInstallments' => $this->installments($info),
            'CardBin' => substr($bin, 0, 6),
            'CardEndNumber' => substr($this->digits($info['last_four_digits'] ?? $payment->getCcLast4()), -4),
            'CardType' => $this->cardType((int)($response['payment_method_id'] ?? $info['payment_method_id'] ?? $info['cc_type'] ?? 0), $bin),
            'CardExpirationDate' => $this->expiration($info['cc_exp_month'] ?? '', $info['cc_exp_year'] ?? ''),
            'CardHolderName' => (string)($card['holder'] ?? ''),
            'Nsu' => (string)($info['ticket'] ?? $response['status_details']['ticket'] ?? ''),
        ];
        return array_filter($data, static function ($value): bool {
            return $value !== '' && $value !== 0;
        });
    }

    /** Payway usa códigos para algunos planes (13 = 3 cuotas): vale la cantidad real de la promoción. */
    private function installments(array $info): int
    {
        $plan = json_decode((string)($info['rule_detail'] ?? ''), true);
        return (int)($plan['fee_period'] ?? $info['installments'] ?? 0);
    }

    private function cardType(int $methodId, string $bin): int
    {
        if (isset(self::CARD_TYPES[$methodId])) {
            return self::CARD_TYPES[$methodId];
        }
        if ($methodId > 0 || $bin === '') {
            return self::OTHER_CARD;
        }
        if ($bin[0] === '4') {
            return 3;
        }
        if (preg_match('/^3[47]/', $bin)) {
            return 5;
        }
        return preg_match('/^(5[1-5]|2[2-7])/', $bin) ? 2 : self::OTHER_CARD;
    }

    /**
     * Vencimiento en formato MM/AAAA, o cadena vacía.
     *
     * @param mixed $month
     * @param mixed $year
     */
    private function expiration($month, $year): string
    {
        $month = str_pad($this->digits($month), 2, '0', STR_PAD_LEFT);
        $year = $this->digits($year);
        $year = strlen($year) === 2 ? '20' . $year : $year;
        return preg_match('/^(0[1-9]|1[0-2])$/', $month) && strlen($year) === 4 ? "$month/$year" : '';
    }

    /** @param mixed $value */
    private function digits($value): string
    {
        return is_scalar($value) ? (string)preg_replace('/\D/', '', (string)$value) : '';
    }
}
