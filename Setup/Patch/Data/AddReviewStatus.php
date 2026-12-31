<?php
/**
 * The order status "Crypto payment: check needed", on Magento's On Hold state: orders the merchant should look at
 * (short payments, changed totals, late payments when those aren't accepted). Unhold returns them to where they were.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class AddReviewStatus implements DataPatchInterface
{
    /** @var ModuleDataSetupInterface */
    private $setup;

    public function __construct(ModuleDataSetupInterface $setup)
    {
        $this->setup = $setup;
    }

    public function apply()
    {
        $c = $this->setup->getConnection();
        $c->insertOnDuplicate($this->setup->getTable('sales_order_status'),
            ['status' => 'stegopay_review', 'label' => 'Crypto payment: check needed'], ['label']);
        $c->insertOnDuplicate($this->setup->getTable('sales_order_status_state'),
            ['status' => 'stegopay_review', 'state' => 'holded', 'is_default' => 0, 'visible_on_front' => 1], ['visible_on_front']);
        return $this;
    }

    public static function getDependencies()
    {
        return [];
    }

    public function getAliases()
    {
        return [];
    }
}
