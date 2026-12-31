<?php
/**
 * The data patch that raises Magento's Pending Payment order lifetime, against MgDb (SQLite) with Magento's
 * core_config_data table.
 */

foreach (['Magento\Framework\Setup\ModuleDataSetupInterface' => 'interface ModuleDataSetupInterface { public function getConnection(); public function getTable($tableName); }',
          'Magento\Framework\Setup\Patch\DataPatchInterface' => 'namespace Magento\Framework\Setup\Patch; interface PatchInterface { public static function getDependencies(); public function getAliases(); public function apply(); } interface DataPatchInterface extends PatchInterface {}']
         as $name => $code) {
    if (!interface_exists($name)) {
        eval(strpos($code, 'namespace') === 0 ? $code : 'namespace Magento\Framework\Setup; ' . $code);
    }
}
require_once __DIR__ . '/../Setup/Patch/Data/RaisePendingPaymentLifetime.php';

use StegoPay\Cryptocurrency\Setup\Patch\Data\RaisePendingPaymentLifetime;

/** Magento's core_config_data (config_id, scope, scope_id, path, value; unique scope + scope_id + path), with $rows. */
function mgConfig(array $rows = []): MgDb
{
    $db = new MgDb();
    $db->pdo->exec('CREATE TABLE core_config_data (config_id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL DEFAULT "default",
                    scope_id INTEGER NOT NULL DEFAULT 0, path TEXT NOT NULL DEFAULT "general", value TEXT, UNIQUE (scope, scope_id, path))');
    foreach ($rows as $r) {
        $db->insert('core_config_data', array_combine(['scope', 'scope_id', 'path', 'value'], $r));
    }
    return $db;
}

function mgPatch(MgDb $db): RaisePendingPaymentLifetime
{
    $setup = new class($db) implements Magento\Framework\Setup\ModuleDataSetupInterface {
        private $db;
        public function __construct($db) { $this->db = $db; }
        public function getConnection() { return $this->db; }
        public function getTable($tableName) { return $tableName; }
    };
    return new RaisePendingPaymentLifetime($setup);
}

/** path => [[scope, scope_id, value], ...] in a stable order */
function mgRows(MgDb $db): array
{
    $out = [];
    foreach ($db->pdo->query('SELECT scope, scope_id, path, value FROM core_config_data ORDER BY path, scope, scope_id') as $r) {
        $out[$r['path']][] = [$r['scope'], (int) $r['scope_id'], $r['value']];
    }
    return $out;
}

const PENDING = 'sales/orders/delete_pending_after';

t('mg setup: a data patch with no dependencies; it writes Magento\'s own setting, 1440 minutes (a checkout link\'s 24 h)', function () {
    $p = mgPatch(mgConfig());
    eq($p instanceof Magento\Framework\Setup\Patch\DataPatchInterface, true);
    eq([RaisePendingPaymentLifetime::getDependencies(), $p->getAliases()], [[], []]);
    eq([RaisePendingPaymentLifetime::PATH, RaisePendingPaymentLifetime::MIN_MINUTES], [PENDING, 1440]);
});

t('mg setup: never set (Magento\'s 8 hours) -> 1440 at the default scope', function () {
    $db = mgConfig([['default', 0, 'web/secure/base_url', 'https://shop.example/']]);
    eq(mgPatch($db)->apply() instanceof RaisePendingPaymentLifetime, true);
    eq(mgRows($db), [PENDING => [['default', 0, '1440']], 'web/secure/base_url' => [['default', 0, 'https://shop.example/']]]);
});

t('mg setup: set lower by the merchant (or empty, which makes the cron cancel at once) -> raised to 1440, same row', function () {
    foreach (['480', '60', '0', '', null, ' 600 ', 'abc', '1439.5'] as $v) {
        $db = mgConfig([['default', 0, PENDING, $v]]);
        mgPatch($db)->apply();
        eq(mgRows($db), [PENDING => [['default', 0, '1440']]], var_export($v, true));
    }
});

t('mg setup: already 1440 or higher -> left alone', function () {
    foreach (['1440', '2880', '10080', ' 4320 '] as $v) {
        $db = mgConfig([['default', 0, PENDING, $v]]);
        mgPatch($db)->apply();
        eq(mgRows($db), [PENDING => [['default', 0, $v]]], $v);
    }
});

t('mg setup: a lower website or store-view value would still cancel there -> raised; higher ones kept; default added', function () {
    $db = mgConfig([['websites', 1, PENDING, '480'], ['stores', 2, PENDING, '3000'], ['stores', 3, PENDING, '120']]);
    mgPatch($db)->apply();
    eq(mgRows($db), [PENDING => [['default', 0, '1440'], ['stores', 2, '3000'], ['stores', 3, '1440'], ['websites', 1, '1440']]]);
});

t('mg setup: running it again changes nothing; a merchant\'s later change is theirs', function () {
    $db = mgConfig([['default', 0, PENDING, '480']]);
    mgPatch($db)->apply();
    mgPatch($db)->apply();
    eq(mgRows($db), [PENDING => [['default', 0, '1440']]]);
    $db->pdo->exec("UPDATE core_config_data SET value = '2880'");
    mgPatch($db)->apply();
    eq(mgRows($db), [PENDING => [['default', 0, '2880']]]);
});
