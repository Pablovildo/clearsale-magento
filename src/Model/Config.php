<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Ajustes del módulo. Cada vista de tienda puede tener su cuenta.
 */
class Config
{
    /** Medios de pago que se analizan: Csfm_Payway y Prisma_Decidir, los dos de Payway. */
    public const PAYMENT_METHODS = ['csfm_payway', 'decidir'];

    private const PATH = 'csfm_clearsale/general/';

    private ScopeConfigInterface $scopeConfig;
    private EncryptorInterface $encryptor;
    private StoreManagerInterface $storeManager;

    public function __construct(
        ScopeConfigInterface $scopeConfig,
        EncryptorInterface $encryptor,
        StoreManagerInterface $storeManager
    ) {
        $this->scopeConfig = $scopeConfig;
        $this->encryptor = $encryptor;
        $this->storeManager = $storeManager;
    }

    public function get(string $field, ?int $storeId = null): string
    {
        return trim((string)$this->scopeConfig->getValue(self::PATH . $field, ScopeInterface::SCOPE_STORE, $storeId));
    }

    public function apiKey(?int $storeId = null): string
    {
        return $this->secret('api_key', $storeId);
    }

    public function clientSecret(?int $storeId = null): string
    {
        return $this->secret('client_secret', $storeId);
    }

    private function secret(string $field, ?int $storeId): string
    {
        $value = $this->get($field, $storeId);
        // Lo guardado está cifrado como versión:cifrado:datos. Lo definido en env.php o el entorno puede no estarlo.
        return preg_match('/^\d+:\d+:/', $value) ? trim($this->encryptor->decrypt($value)) : $value;
    }

    public function hasCredentials(?int $storeId = null): bool
    {
        return $this->apiKey($storeId) !== ''
            && $this->get('client_id', $storeId) !== ''
            && $this->clientSecret($storeId) !== '';
    }

    public function isReady(?int $storeId = null): bool
    {
        return $this->get('enabled', $storeId) === '1' && $this->hasCredentials($storeId);
    }

    public function isPassive(?int $storeId = null): bool
    {
        return $this->get('passive', $storeId) !== '0';
    }

    /** ClearSale usa los primeros 10 caracteres del ClientID como APP_ID. */
    public function appId(?int $storeId = null): string
    {
        $appId = $this->get('app_id', $storeId);
        return $appId !== '' ? $appId : substr($this->get('client_id', $storeId), 0, 10);
    }

    public function apiBase(?int $storeId = null): string
    {
        return $this->get('environment', $storeId) === 'production'
            ? 'https://integration.clear.sale'
            : 'https://sandbox.clear.sale';
    }

    /** ¿La clave es de alguna tienda de esta instalación? */
    public function isKnownApiKey(string $key): bool
    {
        foreach ($this->storeManager->getStores() as $store) {
            $own = $this->apiKey((int)$store->getId());
            if ($own !== '' && hash_equals($own, $key)) {
                return true;
            }
        }
        return false;
    }
}
