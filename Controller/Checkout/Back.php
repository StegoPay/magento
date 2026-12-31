<?php
/**
 * The customer left the hosted checkout without paying: give them their cart back. The unpaid order stays in
 * Pending Payment (Magento's cron cancels it after the Pending Payment lifetime); a payment that still arrives for it
 * is applied, or put on hold if the order was cancelled meanwhile.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Controller\Checkout;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Message\ManagerInterface;
use Magento\Sales\Model\Order;
use StegoPay\Cryptocurrency\Model\Runtime;

class Back implements HttpGetActionInterface
{
    private $session;
    private $redirects;
    private $messages;

    public function __construct(CheckoutSession $session, RedirectFactory $redirects, ManagerInterface $messages)
    {
        $this->session = $session;
        $this->redirects = $redirects;
        $this->messages = $messages;
    }

    public function execute()
    {
        $order = $this->session->getLastRealOrder();
        if ($order && $order->getId() && $order->getPayment()->getMethod() === Runtime::CODE
            && $order->getState() === Order::STATE_PENDING_PAYMENT) {
            $this->session->restoreQuote();
            $this->messages->addNoticeMessage(__('Order #%1 was not paid. Your cart is back: you can check out again.', $order->getIncrementId()));
        }
        return $this->redirects->create()->setPath('checkout/cart');
    }
}
