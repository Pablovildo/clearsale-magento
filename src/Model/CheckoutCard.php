<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

/**
 * Titular y documento del pago en curso.
 *
 * Payway los recibe pero no los guarda. Se conservan en memoria, dentro de la misma petición,
 * hasta saber si el pago se aprobó: un intento rechazado no deja datos en la base.
 */
class CheckoutCard
{
    /** @var array[] */
    private array $cards = [];

    /** Solo lee los campos permitidos: nunca el número completo ni el código de seguridad. */
    public function remember(int $quoteId, array $data): void
    {
        $holder = $this->text($data['card_holder_name'] ?? '');
        $this->cards[$quoteId] = [
            // Un número de tarjeta escrito por error como nombre no se guarda.
            'holder' => strlen((string)preg_replace('/\D/', '', $holder)) > 6 ? '' : $holder,
            'document' => substr((string)preg_replace('/[^0-9A-Za-z]/', '', $this->text($data['card_holder_doc_number'] ?? '')), 0, 20),
        ];
    }

    public function take(int $quoteId): array
    {
        $card = $this->cards[$quoteId] ?? [];
        unset($this->cards[$quoteId]);
        return $card;
    }

    /** @param mixed $value */
    private function text($value): string
    {
        return is_scalar($value) ? mb_substr(trim(strip_tags((string)$value)), 0, 150) : '';
    }
}
