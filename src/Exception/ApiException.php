<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Exception;

class ApiException extends \RuntimeException
{
    /** @var bool */
    private $retryable;

    public function __construct(string $message, int $code, bool $retryable)
    {
        parent::__construct($message, $code);
        $this->retryable = $retryable;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    /** ClearSale respondió que no tomó el pedido. Sin respuesta, o con un error suyo, no se sabe. */
    public function isRefused(): bool
    {
        return $this->getCode() >= 400 && $this->getCode() < 500 && $this->getCode() !== 408;
    }

    public function isDuplicate(): bool
    {
        return stripos($this->getMessage(), 'already exists') !== false;
    }
}
