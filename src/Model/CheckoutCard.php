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

    public function remember(int $quoteId, array $data): void
    {
        $this->cards[$quoteId] = $this->read($data);
    }

    /** Reemplaza los datos del formulario por los que confirmó Payway. Lo que Payway no informa se conserva. */
    public function confirm(int $quoteId, array $data): void
    {
        $this->cards[$quoteId] = array_filter($this->read($data), 'strlen') + ($this->cards[$quoteId] ?? []);
    }

    /** Solo lee los campos permitidos: nunca el número completo ni el código de seguridad. */
    private function read(array $data): array
    {
        $holder = $this->text($data['card_holder_name'] ?? '');
        return [
            // Un número de tarjeta escrito por error como nombre no se guarda.
            'holder' => strlen((string)preg_replace('/\D/', '', $holder)) > 6 ? '' : $holder,
            'document' => substr((string)preg_replace('/[^0-9A-Za-z]/', '', $this->text($data['card_holder_doc_number'] ?? '')), 0, 20),
        ];
    }

    public function get(int $quoteId): array
    {
        return $this->cards[$quoteId] ?? [];
    }

    /** Lee los datos y los olvida. */
    public function take(int $quoteId): array
    {
        $card = $this->get($quoteId);
        unset($this->cards[$quoteId]);
        return $card;
    }

    /** @param mixed $value */
    private function text($value): string
    {
        return is_scalar($value) ? mb_substr(trim(strip_tags((string)$value)), 0, 150) : '';
    }
}
