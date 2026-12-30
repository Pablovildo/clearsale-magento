<?php
declare(strict_types=1);

namespace Csfm\ClearSale\ViewModel;

use Csfm\ClearSale\Model\Config;
use Csfm\ClearSale\Observer\StartAnalysis;
use Magento\Catalog\Helper\Data as CatalogHelper;
use Magento\Cookie\Helper\Cookie as CookieHelper;
use Magento\Framework\App\Request\Http;
use Magento\Framework\View\Element\Block\ArgumentInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Fingerprint y mapper de ClearSale en la tienda.
 *
 * El SessionID se crea en el navegador para que una página en caché
 * no reparta el mismo identificador entre varios clientes.
 */
class Fingerprint implements ArgumentInterface
{
    /** Páginas según la tabla List of Page Types de ClearSale. */
    private const PAGES = [
        'cms_index_index' => 'home',
        'catalog_category_view' => 'category',
        'catalog_product_view' => 'product',
        'catalogsearch_result_index' => 'search',
        'checkout_cart_index' => 'cart',
        'checkout_index_index' => 'checkout',
        'checkout_onepage_success' => 'purchaseconfirmation',
        'customer_account_login' => 'create-account',
        'customer_account_create' => 'create-account',
        'customer_account_index' => 'edit-account',
        'customer_account_edit' => 'edit-account',
        'customer_account_forgotpassword' => 'password-reset',
    ];

    private Config $config;
    private Http $request;
    private CatalogHelper $catalog;
    private CookieHelper $cookie;
    private StoreManagerInterface $stores;

    public function __construct(
        Config $config,
        Http $request,
        CatalogHelper $catalog,
        CookieHelper $cookie,
        StoreManagerInterface $stores
    ) {
        $this->config = $config;
        $this->request = $request;
        $this->catalog = $catalog;
        $this->cookie = $cookie;
        $this->stores = $stores;
    }

    public function isActive(): bool
    {
        return $this->config->isReady() && $this->config->appId() !== '';
    }

    public function appId(): string
    {
        return $this->config->appId();
    }

    public function cookieName(): string
    {
        return StartAnalysis::COOKIE;
    }

    /** Sitio que el cliente debe haber aceptado, o vacío si la tienda no pide consentimiento de cookies. */
    public function consentWebsite(): string
    {
        return $this->cookie->isCookieRestrictionModeEnabled() ? (string)$this->stores->getStore()->getWebsiteId() : '';
    }

    public function page(): string
    {
        return self::PAGES[$this->request->getFullActionName()] ?? '';
    }

    public function description(): string
    {
        $product = $this->page() === 'product' ? $this->catalog->getProduct() : null;
        return $product
            ? 'name=' . str_replace(',', ' ', (string)$product->getName()) . ', sku=' . $product->getSku()
            : '';
    }
}
