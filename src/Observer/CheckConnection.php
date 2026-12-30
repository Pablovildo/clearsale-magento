<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Observer;

use Csfm\ClearSale\Exception\ApiException;
use Csfm\ClearSale\Model\Client;
use Csfm\ClearSale\Model\Config;
use Csfm\ClearSale\Model\Log;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Comprueba las credenciales al guardar los ajustes.
 */
class CheckConnection implements ObserverInterface
{
    private Config $config;
    private Client $client;
    private Log $log;
    private ManagerInterface $messages;
    private StoreManagerInterface $stores;

    public function __construct(
        Config $config,
        Client $client,
        Log $log,
        ManagerInterface $messages,
        StoreManagerInterface $stores
    ) {
        $this->config = $config;
        $this->client = $client;
        $this->log = $log;
        $this->messages = $messages;
        $this->stores = $stores;
    }

    public function execute(Observer $observer): void
    {
        if ($observer->getData('store')) {
            $storeId = (int)$this->stores->getStore($observer->getData('store'))->getId();
        } elseif ($observer->getData('website')) {
            $storeId = (int)$this->stores->getWebsite($observer->getData('website'))->getDefaultStore()->getId();
        } else {
            $storeId = 0; // Ámbito general.
        }
        if (!$this->config->isReady($storeId)) {
            return;
        }
        try {
            $this->client->token($storeId, true);
            $this->messages->addSuccessMessage(__('ClearSale: conexión correcta.'));
        } catch (ApiException $e) {
            $this->messages->addErrorMessage('ClearSale: ' . $this->log->redact($e->getMessage(), $storeId));
        }
    }
}
