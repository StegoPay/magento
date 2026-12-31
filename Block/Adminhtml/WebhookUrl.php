<?php
/**
 * Shows the store's webhook URL in the payment settings.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Block\Adminhtml;

use Magento\Config\Block\System\Config\Form\Field;
use Magento\Framework\Data\Form\Element\AbstractElement;
use Magento\Framework\UrlInterface;

class WebhookUrl extends Field
{
    protected function _getElementHtml(AbstractElement $element)
    {
        $store = $this->_storeManager->getDefaultStoreView();
        $base = $store ? $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true) : '';
        return '<code style="user-select:all">' . $this->escapeHtml($base . 'cryptocurrency/webhook') . '</code>';
    }

    protected function _isInheritCheckboxRequired(AbstractElement $element)
    {
        return false;
    }
}
