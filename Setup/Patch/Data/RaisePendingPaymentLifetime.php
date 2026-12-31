<?php
/**
 * Raises Magento's Pending Payment order lifetime (Stores > Configuration > Sales > Sales > Orders Cron Settings) to
 * at least 1440 minutes. Magento's cron cancels unpaid Pending Payment orders after it (8 hours by default), while a
 * checkout link lasts 24 hours, so a late payment could land on a cancelled order.
 *
 * Runs once, on install or on the upgrade that brings it. Only raises: a value of 1440 or more is left alone, and the
 * merchant can change the setting afterwards. Written at the default scope (a new row when the shop never set it,
 * so it had Magento's 8 hours); a website or store-view value under 1440 is raised too, because the cron reads the
 * value per store view.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;

class RaisePendingPaymentLifetime implements DataPatchInterface
{
    const PATH = 'sales/orders/delete_pending_after';
    const MIN_MINUTES = 1440;

    /** @var ModuleDataSetupInterface */
    private $setup;

    public function __construct(ModuleDataSetupInterface $setup)
    {
        $this->setup = $setup;
    }

    public function apply()
    {
        $c = $this->setup->getConnection();
        $table = $this->setup->getTable('core_config_data');
        $rows = $c->fetchAll('SELECT config_id, scope, scope_id, value FROM `' . $table . '` WHERE path = ?', [self::PATH]);
        $hasDefault = false;
        foreach ($rows as $r) {
            if ($r['scope'] === 'default' && (int) $r['scope_id'] === 0) {
                $hasDefault = true;
            }
            if (!self::isLower($r['value'])) {
                continue;
            }
            $c->update($table, ['value' => (string) self::MIN_MINUTES], ['config_id = ?' => (int) $r['config_id']]);
        }
        if (!$hasDefault) {
            $c->insert($table, ['scope' => 'default', 'scope_id' => 0, 'path' => self::PATH, 'value' => (string) self::MIN_MINUTES]);
        }
        return $this;
    }

    /** Under 1440 minutes. Empty or not a number counts as lower: the cron reads it as 0 and cancels at once. */
    private static function isLower($value): bool
    {
        $v = trim((string) $value);
        return !is_numeric($v) || (float) $v < self::MIN_MINUTES;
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
