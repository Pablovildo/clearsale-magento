<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

use Psr\Log\LoggerInterface;

/**
 * Registro en var/log/clearsale.log, sin credenciales ni correos.
 */
class Log
{
    private LoggerInterface $logger;
    private Config $config;

    public function __construct(LoggerInterface $logger, Config $config)
    {
        $this->logger = $logger;
        $this->config = $config;
    }

    public function warning(string $order, string $message, ?int $storeId = null): void
    {
        $this->logger->warning("Pedido $order: " . $this->redact($message, $storeId));
    }

    public function error(string $order, string $message, ?int $storeId = null): void
    {
        $this->logger->error("Pedido $order: " . $this->redact($message, $storeId));
    }

    public function redact(string $message, ?int $storeId = null): string
    {
        $secrets = [
            $this->config->apiKey($storeId),
            $this->config->get('client_id', $storeId),
            $this->config->clientSecret($storeId),
        ];
        $message = str_replace(array_filter($secrets), '***', $message);
        // ClearSale puede repetir un correo en sus mensajes de validación.
        return (string)preg_replace('/[^\s@|"]+@[^\s@|"]+/', '***', $message);
    }
}
