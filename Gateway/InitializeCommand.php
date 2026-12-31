<?php
/**
 * Runs when the order is placed: the order waits in Pending Payment and no order email goes out yet. The customer is
 * then sent to the hosted checkout (Controller\Checkout\Redirect); the order email follows once it is paid.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Gateway;

use Magento\Payment\Gateway\CommandInterface;
use Magento\Sales\Model\Order;

class InitializeCommand implements CommandInterface
{
    public function execute(array $commandSubject)
    {
        $stateObject = $commandSubject['stateObject'];
        $order = $commandSubject['payment']->getPayment()->getOrder();
        $order->setCanSendNewEmailFlag(false);
        $stateObject->setState(Order::STATE_PENDING_PAYMENT);
        $stateObject->setStatus(Order::STATE_PENDING_PAYMENT);
        $stateObject->setIsNotified(false);
        return null;
    }
}
