<?php
/**
 * After the order is placed: start (or reuse) its crypto payment and send the customer to the hosted checkout.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Controller\Checkout;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\UrlInterface;
use Magento\Sales\Model\Order;
use StegoPay\Cryptocurrency\Core\Logic;
use StegoPay\Cryptocurrency\Model\Runtime;

class Redirect implements HttpGetActionInterface
{
    private $session;
    private $runtime;
    private $redirects;
    private $messages;
    private $url;

    public function __construct(CheckoutSession $session, Runtime $runtime, RedirectFactory $redirects,
                                ManagerInterface $messages, UrlInterface $url)
    {
        $this->session = $session;
        $this->runtime = $runtime;
        $this->redirects = $redirects;
        $this->messages = $messages;
        $this->url = $url;
    }

    public function execute()
    {
        $result = $this->redirects->create();
        $order = $this->session->getLastRealOrder();
        if (!$order || !$order->getId() || $order->getPayment()->getMethod() !== Runtime::CODE) {
            return $result->setPath('checkout/cart');
        }
        $s = Logic::settings($this->runtime->options());
        $store = $this->runtime->store();
        try {
            $checkout = Logic::startPayment((int) $order->getId(), [
                'success' => $this->url->getUrl('checkout/onepage/success', ['_secure' => true]),
                'cancel' => $this->url->getUrl('cryptocurrency/checkout/back', ['_secure' => true]),
            ], $s, $this->runtime->client($s), $store, time());
            return $result->setUrl($checkout);
        } catch (\RuntimeException $e) {
            // no checkout could be made: give the customer the cart back; an order that never got a payment is cancelled
            if ($order->getState() === Order::STATE_PENDING_PAYMENT) {
                if ($store->lastPayment((int) $order->getId()) === null) {
                    $order->cancel();
                    $order->addCommentToStatusHistory('Crypto checkout could not be started: ' . $e->getMessage());
                    $order->save();
                }
                $this->session->restoreQuote();
            }
            $this->messages->addErrorMessage($e->getMessage());
            return $result->setPath('checkout/cart');
        }
    }
}
