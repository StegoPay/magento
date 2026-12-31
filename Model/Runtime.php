<?php
/**
 * Builds the module's settings, API client and Store from Magento's services.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order\Email\Sender\InvoiceSender;
use Magento\Sales\Model\Order\Email\Sender\OrderSender;
use Psr\Log\LoggerInterface;
use StegoPay\Cryptocurrency\Core\Client;

class Runtime
{
    const CODE = 'stegopay';
    const SECRET_FIELDS = ['live_api_key', 'live_webhook_secret', 'test_api_key', 'test_webhook_secret'];
    const PLAIN_FIELDS = ['test_mode', 'accept_late', 'api_base'];

    private $config;
    private $orders;
    private $resource;
    private $cache;
    private $logger;
    private $deployment;
    private $orderSender;
    private $invoiceSender;

    public function __construct(ScopeConfigInterface $config, OrderRepositoryInterface $orders,
                                ResourceConnection $resource, CacheInterface $cache, LoggerInterface $logger,
                                DeploymentConfig $deployment, OrderSender $orderSender,
                                InvoiceSender $invoiceSender)
    {
        $this->config = $config;
        $this->orders = $orders;
        $this->resource = $resource;
        $this->cache = $cache;
        $this->logger = $logger;
        $this->deployment = $deployment;
        $this->orderSender = $orderSender;
        $this->invoiceSender = $invoiceSender;
    }

    /** The module's settings (default scope), named as the shared logic expects them. */
    public function options(): array
    {
        // the keys come back decrypted: etc/config.xml declares them with the Encrypted backend model
        $o = [];
        foreach (array_merge(self::PLAIN_FIELDS, self::SECRET_FIELDS) as $k) {
            $o[$k] = (string) $this->config->getValue('payment/' . self::CODE . '/' . $k);
        }
        return $o;
    }

    public function client(array $s): Client
    {
        return new Client($s['api'], $s['key']);
    }

    public function store(): MagentoStore
    {
        $db = $this->resource->getConnection('sales');
        $orderSender = $this->orderSender;
        $invoiceSender = $this->invoiceSender;
        return new MagentoStore(
            $this->orders,
            $db,
            $this->resource->getTableName('stegopay_payment', 'sales'),
            $this->resource->getTableName('stegopay_claim', 'sales'),
            $this->cache,
            $this->logger,
            (string) $this->deployment->get('crypt/key'),
            function ($order) use ($orderSender, $invoiceSender): void {
                // the order email was held back when the order was placed
                if (!$order->getEmailSent()) {
                    $orderSender->send($order);
                }
                $invoice = $order->getPayment()->getCreatedInvoice();
                if ($invoice && !$invoice->getEmailSent()) {
                    $invoiceSender->send($invoice);
                }
            }
        );
    }
}
