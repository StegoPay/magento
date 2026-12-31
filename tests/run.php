<?php
/**
 * Tests without Magento: the shared logic against fakes, then the Magento adapter against stand-ins for Magento's
 * order repository, orders, DB connection (in-memory SQLite built from etc/db_schema.xml), cache and logger.
 * Run: php tests/run.php
 */

error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { throw new ErrorException($str, 0, $no, $file, $line); });

foreach (['Money', 'ApiError', 'Client', 'Store', 'Logic'] as $f) {
    require __DIR__ . '/../Core/' . $f . '.php';
}
require __DIR__ . '/../Model/MagentoStore.php';

require __DIR__ . '/core.php';
require __DIR__ . '/adapter.php';
require __DIR__ . '/setup.php';

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
