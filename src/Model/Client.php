<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

use Csfm\ClearSale\Exception\ApiException;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\HTTP\Client\CurlFactory;

/**
 * Cliente de la API de ClearSale.
 */
class Client
{
    private const TIMEOUT = 20;

    private Config $config;
    private CurlFactory $curlFactory;
    private CacheInterface $cache;
    private EncryptorInterface $encryptor;

    public function __construct(
        Config $config,
        CurlFactory $curlFactory,
        CacheInterface $cache,
        EncryptorInterface $encryptor
    ) {
        $this->config = $config;
        $this->curlFactory = $curlFactory;
        $this->cache = $cache;
        $this->encryptor = $encryptor;
    }

    /**
     * @return array Primer OrderStatus de la respuesta
     * @throws ApiException
     */
    public function send(array $order, int $storeId): array
    {
        return $this->authorized('order/send', ['Orders' => [$order]], $storeId);
    }

    /**
     * @return array Primer OrderStatus de la respuesta
     * @throws ApiException
     */
    public function get(string $reference, int $storeId): array
    {
        return $this->authorized('order/get', ['Orders' => [$reference]], $storeId);
    }

    /** @throws ApiException */
    public function token(?int $storeId, bool $renew = false): string
    {
        // Al cambiar de cuenta o ambiente, el token anterior deja de servir.
        $key = 'csfm_token_' . hash('sha256', implode('|', [
            $this->config->apiBase($storeId),
            $this->config->apiKey($storeId),
            $this->config->get('client_id', $storeId),
            $this->config->clientSecret($storeId),
        ]));
        $cached = $renew ? '' : (string)$this->cache->load($key);
        if ($cached !== '') {
            return $this->encryptor->decrypt($cached);
        }

        try {
            $data = $this->request('auth/login', ['Login' => [
                'ApiKey' => $this->config->apiKey($storeId),
                'ClientId' => $this->config->get('client_id', $storeId),
                'ClientSecret' => $this->config->clientSecret($storeId),
            ]], $storeId);
        } catch (ApiException $e) {
            // El comercio puede corregir las credenciales: el envío se reintenta.
            throw new ApiException('Login: ' . $e->getMessage(), $e->getCode(), true);
        }

        $token = $data['Token']['Value'] ?? '';
        if (!is_string($token) || $token === '') {
            throw new ApiException('Login: respuesta sin token', 0, true);
        }
        $expires = strtotime((string)($data['Token']['ExpirationDate'] ?? ''));
        $ttl = min(86400, ($expires ? $expires - time() : 3600) - 300);
        if ($ttl > 0) {
            $this->cache->save($this->encryptor->encrypt($token), $key, [], $ttl);
        }
        return $token;
    }

    private function authorized(string $path, array $body, int $storeId): array
    {
        $attempt = function (bool $renew) use ($path, $body, $storeId): array {
            return $this->request($path, [
                'ApiKey' => $this->config->apiKey($storeId),
                'LoginToken' => $this->token($storeId, $renew),
                'AnalysisLocation' => $this->location($storeId),
            ] + $body, $storeId);
        };
        try {
            $data = $attempt(false);
        } catch (ApiException $e) {
            if (!in_array($e->getCode(), [401, 403], true)) {
                throw $e;
            }
            $data = $attempt(true); // Token vencido: un solo reintento con uno nuevo.
        }

        $status = $data['Orders'][0] ?? null;
        if (!is_array($status) || empty($status['Status'])) {
            throw new ApiException('Respuesta sin estado del pedido', 0, true);
        }
        return $status;
    }

    private function request(string $path, array $body, ?int $storeId): array
    {
        $curl = $this->curlFactory->create();
        $curl->setTimeout(self::TIMEOUT);
        // El cliente de las primeras versiones de Magento 2.4 no entiende las respuestas HTTP/2.
        $curl->setOption(CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_1_1);
        $curl->setHeaders([
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
            'analysisLocation' => $this->location($storeId),
        ]);
        try {
            $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION);
            $curl->post($this->config->apiBase($storeId) . '/api/' . $path, $json);
        } catch (\Exception $e) {
            throw new ApiException($e->getMessage(), 0, true);
        }

        $code = (int)$curl->getStatus();
        $data = json_decode((string)$curl->getBody(), true);
        if ($code < 200 || $code >= 300) {
            $retryable = $code >= 500 || in_array($code, [401, 403, 408, 429], true);
            throw new ApiException("HTTP $code " . $this->errorText($data), $code, $retryable);
        }
        return is_array($data) ? $data : [];
    }

    private function location(?int $storeId): string
    {
        return $this->config->get('location', $storeId) ?: 'USA';
    }

    /**
     * Une Message y ModelState en un texto corto.
     *
     * @param mixed $data
     */
    private function errorText($data): string
    {
        $parts = [];
        if (is_array($data)) {
            array_walk_recursive($data, static function ($value) use (&$parts): void {
                if (is_string($value)) {
                    $parts[] = $value;
                }
            });
        }
        return mb_substr(trim(strip_tags(implode(' | ', $parts))), 0, 500);
    }
}
