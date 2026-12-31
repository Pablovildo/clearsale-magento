<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

/**
 * IP del comprador.
 *
 * El comprador puede escribir la cabecera X-Forwarded-For. Cada proxy agrega al final la dirección
 * que vio: por eso se lee desde el final y se saltan los proxies conocidos.
 */
class BuyerIp
{
    /** Direcciones de Cloudflare: https://www.cloudflare.com/ips/ */
    private const CLOUDFLARE = [
        '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
        '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
        '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
        '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
        '2a06:98c0::/29', '2c0f:f248::/32',
    ];

    /** Última dirección pública que no es de un proxy conocido. Si no hay, la que guardó Magento. */
    public static function find(string $remote, string $forwarded): string
    {
        $chain = array_map('trim', explode(',', $forwarded));
        $chain[] = $remote;
        $public = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
        foreach (array_reverse($chain) as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, $public) !== false && !self::isCloudflare($ip)) {
                return $ip;
            }
        }
        return $remote;
    }

    private static function isCloudflare(string $address): bool
    {
        $ip = inet_pton($address);
        foreach (self::CLOUDFLARE as $range) {
            [$network, $bits] = explode('/', $range);
            $network = inet_pton($network);
            if (strlen($network) !== strlen($ip)) {
                continue;
            }
            $bytes = intdiv((int)$bits, 8);
            $mask = (0xff << (8 - (int)$bits % 8)) & 0xff;
            if (strncmp($ip, $network, $bytes) === 0
                && (ord($ip[$bytes]) & $mask) === (ord($network[$bytes]) & $mask)
            ) {
                return true;
            }
        }
        return false;
    }
}
