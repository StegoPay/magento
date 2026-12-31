<?php
declare(strict_types=1);

namespace StegoPay\Cryptocurrency\Model;

use Magento\Checkout\Model\ConfigProviderInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;

/**
 * Checkout data for the payment method's renderer: whether to show the small "Powered by StegoPay" line under
 * "Cryptocurrency" (on by default in etc/config.xml; the merchant can set it to No, per store view).
 */
class ConfigProvider implements ConfigProviderInterface
{
    /** @var ScopeConfigInterface */
    private $config;

    public function __construct(ScopeConfigInterface $config)
    {
        $this->config = $config;
    }

    public function getConfig(): array
    {
        $v = $this->config->getValue('payment/stegopay/powered_by', 'store');
        return ['payment' => ['stegopay' => ['poweredBy' => $v === null || $v === '' ? true : (bool) (int) $v]]];
    }
}
