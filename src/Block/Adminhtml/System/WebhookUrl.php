<?php
declare(strict_types=1);

namespace Csfm\ClearSale\Block\Adminhtml\System;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\UrlInterface;

class WebhookUrl extends Field
{
    protected function _getElementHtml(AbstractElement $element): string
    {
        $store = $this->_storeManager->getStore($this->getRequest()->getParam('store') ?: $this->_storeManager->getDefaultStoreView());
        $url = $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true) . 'clearsale/webhook/status';
        return '<code>' . $this->escapeHtml($url) . '</code>';
    }

    protected function _renderScopeLabel(AbstractElement $element): string
    {
        return '';
    }
}
