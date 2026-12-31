<?php
/**
 * MagentoStore against stand-ins for Magento's order repository, orders, payments, DB connection (SQLite in memory,
 * tables built from the module's own etc/db_schema.xml), cache and logger.
 */

use StegoPay\Cryptocurrency\Core\{Client, Logic};
use StegoPay\Cryptocurrency\Model\MagentoStore;

const XSI = 'http://www.w3.org/2001/XMLSchema-instance';

/** The calls of Magento's DB adapter the store uses, on SQLite. */
final class MgDb
{
    public $pdo;
    public function __construct()
    {
        $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        // the tables as etc/db_schema.xml declares them
        $xml = simplexml_load_file(__DIR__ . '/../etc/db_schema.xml');
        foreach ($xml->table as $t) {
            $cols = [];
            foreach ($t->column as $c) {
                $type = in_array((string) $c->attributes(XSI)['type'], ['int', 'smallint', 'bigint'], true) ? 'INTEGER' : 'TEXT';
                $def = '`' . $c['name'] . '` ' . $type;
                if ((string) $c['identity'] === 'true') {
                    $def .= ' PRIMARY KEY AUTOINCREMENT';
                } elseif ((string) $c['nullable'] === 'false') {
                    $def .= ' NOT NULL';
                }
                $cols[] = $def;
            }
            foreach ($t->constraint as $k) {
                $kind = (string) $k->attributes(XSI)['type'];
                $names = [];
                foreach ($k->column as $kc) { $names[] = '`' . $kc['name'] . '`'; }
                if ($kind === 'primary' && strpos(implode(',', $cols), 'AUTOINCREMENT') === false) {
                    $cols[] = 'PRIMARY KEY (' . implode(',', $names) . ')';
                } elseif ($kind === 'unique') {
                    $cols[] = 'UNIQUE (' . implode(',', $names) . ')';
                }
            }
            $this->pdo->exec('CREATE TABLE `' . $t['name'] . '` (' . implode(', ', $cols) . ')');
        }
    }
    public function fetchRow($sql, $bind = [])
    {
        $st = $this->pdo->prepare($sql);
        $st->execute(array_values((array) $bind));
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r === false ? false : $r;
    }
    public function insert($table, array $bind)
    {
        $st = $this->pdo->prepare('INSERT INTO `' . $table . '` (`' . implode('`,`', array_keys($bind)) . '`) VALUES (' . implode(',', array_fill(0, count($bind), '?')) . ')');
        $st->execute(array_values($bind));
        return $st->rowCount();
    }
    public function insertArray($table, array $columns, array $data, $strategy = 0)
    {
        if ($strategy !== 2) { throw new LogicException('only INSERT_IGNORE is used'); }
        $n = 0;
        foreach ($data as $row) {
            $st = $this->pdo->prepare('INSERT OR IGNORE INTO `' . $table . '` (`' . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_fill(0, count($row), '?')) . ')');
            $st->execute(array_values($row));
            $n += $st->rowCount();
        }
        return $n;
    }
    public function delete($table, $where = '')
    {
        $sql = 'DELETE FROM `' . $table . '`'; $bind = [];
        foreach ((array) $where as $cond => $v) { $sql .= ($bind ? ' AND ' : ' WHERE ') . $cond; $bind[] = $v; }
        $st = $this->pdo->prepare($sql);
        $st->execute($bind);
        return $st->rowCount();
    }
    public function fetchAll($sql, $bind = [])
    {
        $st = $this->pdo->prepare($sql);
        $st->execute(array_values((array) $bind));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    public function update($table, array $bind, $where = '')
    {
        $sql = 'UPDATE `' . $table . '` SET ' . implode(', ', array_map(function ($k) { return "`$k` = ?"; }, array_keys($bind)));
        $vals = array_values($bind); $n = 0;
        foreach ((array) $where as $cond => $v) { $sql .= ($n++ ? ' AND ' : ' WHERE ') . $cond; $vals[] = $v; }
        $st = $this->pdo->prepare($sql);
        $st->execute($vals);
        return $st->rowCount();
    }
    public function count(string $t): int { return (int) $this->pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn(); }
}

/** Sales\Model\Order\Payment, as far as a capture notification goes. */
final class MgPayment
{
    public $order;
    public $data = [];
    public $captures = [];
    public function __call($m, $a)
    {
        if (strpos($m, 'set') === 0) { $this->data[lcfirst(substr($m, 3))] = $a[0]; return $this; }
        if (strpos($m, 'get') === 0) { return $this->data[lcfirst(substr($m, 3))] ?? null; }
        throw new BadMethodCallException($m);
    }
    /** Like Magento's: one invoice for the whole order, paid; the order moves to processing; a comment with the transaction id. */
    public function registerCaptureNotification($amount, $skipFraud = false)
    {
        $this->captures[] = [(string) $amount, $skipFraud, $this->data['transactionId'] ?? null];
        $o = $this->order;
        $o->d['invoices'][] = ['transaction_id' => $this->data['transactionId'] ?? null, 'base_grand_total' => (string) $amount];
        $o->d['total_paid'] = $o->d['grand_total'];
        $o->d['state'] = 'processing';
        $o->d['status'] = 'processing';
        $o->history[] = [($this->data['preparedMessage'] ?? '') . ' Registered notification about captured amount. Transaction ID: "' . ($this->data['transactionId'] ?? '') . '"', 'processing'];
        return $this;
    }
}

/** Sales\Model\Order with the states, hold/unhold and history the store touches. */
final class MgOrder
{
    public $d;
    public $history = [];   // [comment, status at that point]
    public $payment;
    public function __construct(array $d)
    {
        $this->d = $d;
        $this->payment = new MgPayment();
        $this->payment->order = $this;
    }
    public function __clone() { $this->payment = clone $this->payment; $this->payment->order = $this; }
    public function getEntityId() { return $this->d['entity_id']; }
    public function getIncrementId() { return $this->d['increment_id']; }
    public function getState() { return $this->d['state']; }
    public function getStatus() { return $this->d['status']; }
    public function getHoldBeforeState() { return $this->d['hold_before_state'] ?? null; }
    public function getGrandTotal() { return $this->d['grand_total']; }
    public function getBaseGrandTotal() { return $this->d['base_grand_total']; }
    public function getOrderCurrencyCode() { return $this->d['order_currency_code']; }
    public function getTotalPaid() { return $this->d['total_paid'] ?? null; }
    public function getPayment() { return $this->payment; }
    public function canHold() { return !in_array($this->d['state'], ['canceled', 'payment_review', 'complete', 'closed', 'holded'], true); }
    public function hold()
    {
        if (!$this->canHold()) { throw new RuntimeException('A hold action is not available.'); }
        $this->d['hold_before_state'] = $this->d['state']; $this->d['hold_before_status'] = $this->d['status'];
        $this->d['state'] = 'holded'; $this->d['status'] = 'holded';
        return $this;
    }
    public function canUnhold() { return $this->d['state'] === 'holded'; }
    public function unhold()
    {
        if (!$this->canUnhold()) { throw new RuntimeException('You cannot remove the hold.'); }
        $this->d['state'] = $this->d['hold_before_state']; $this->d['status'] = $this->d['hold_before_status'];
        $this->d['hold_before_state'] = null; $this->d['hold_before_status'] = null;
        return $this;
    }
    public function addCommentToStatusHistory($comment, $status = false, $visible = false)
    {
        if ($status !== false) { $this->d['status'] = $status; }
        $this->history[] = [(string) $comment, $this->d['status']];
        return $this;
    }
}

/** OrderRepositoryInterface: get() throws for a missing order, save() persists (a copy, like a reload). */
final class MgOrders
{
    public $rows = [];   // id => MgOrder
    public $saves = 0;
    public $fail = false;
    public function get($id)
    {
        if (!isset($this->rows[$id])) { throw new RuntimeException('The entity that was requested doesn\'t exist.'); }
        return clone $this->rows[$id];
    }
    public function save($o)
    {
        if ($this->fail) { throw new RuntimeException('db down'); }
        $this->saves++;
        $this->rows[$o->getEntityId()] = clone $o;
        return $o;
    }
}

final class MgCache
{
    public $v = [];
    public function load($id) { return $this->v[$id][0] ?? false; }
    public function save($data, $id, $tags = [], $lifetime = null) { $this->v[$id] = [$data, $lifetime]; return true; }
}

final class MgLog
{
    public $lines = [];
    public function log($level, $message, array $context = []) { $this->lines[] = [$level, $message, $context]; }
}

final class MgNet
{
    public $calls = 0;
    public $last;
    public $body = '{"amount":1.0,"base":"EUR","date":"2026-12-30","rates":{"USD":1.0597}}';
    public function fn(): callable { return function ($url) { $this->calls++; $this->last = $url; return $this->body; }; }
}

const MG_SECRET = 'magento-crypt-key-0123456789abcdef';

function mgWorld(array $order = []): object
{
    $db = new MgDb();
    $orders = new MgOrders();
    $orders->rows[7] = new MgOrder($order + ['entity_id' => '7', 'increment_id' => '000000042', 'state' => 'pending_payment', 'status' => 'pending_payment',
        'grand_total' => '52.0000', 'base_grand_total' => '52.0000', 'order_currency_code' => 'EUR', 'total_paid' => null]);
    $cache = new MgCache(); $log = new MgLog(); $net = new MgNet();
    $mails = new ArrayObject();
    $clock = new class { public $t = NOW; };
    $st = new MagentoStore($orders, $db, 'stegopay_payment', 'stegopay_claim', $cache, $log, MG_SECRET,
        function ($order) use ($mails) { $mails[] = $order->getEntityId(); },
        $net->fn(), function () use ($clock) { return $clock->t; });
    return (object) compact('db', 'orders', 'cache', 'log', 'net', 'mails', 'clock', 'st');
}

// ------------------------------------------------------------------ adapter tests

t('mg order(): a pending-payment order awaits payment; total and currency as the customer saw them; key ties it to this shop', function () {
    $w = mgWorld();
    $o = $w->st->order(7);
    eq([$o['id'], $o['number'], $o['total'], $o['currency'], $o['needs_payment'], $o['paid'], $o['status']], [7, '000000042', '52.00', 'EUR', true, false, 'pending_payment']);
    eq($o['key'], substr(hash_hmac('sha256', 'order:7', MG_SECRET), 0, 32));
    $w2 = new MagentoStore($w->orders, $w->db, 'stegopay_payment', 'stegopay_claim', $w->cache, $w->log, 'another-shop');
    eq($w2->order(7)['key'] === $o['key'], false, 'another shop, another key');
    eq($w->st->order(8), null, 'missing order');
    eq($w->st->order(0), null);
});
t('mg order(): which states take a payment and which count as paid', function () {
    $cases = [
        // state, status, hold_before_state, needs_payment, paid
        ['new', 'pending', null, true, false],
        ['pending_payment', 'pending_payment', null, true, false],
        ['holded', 'stegopay_review', 'pending_payment', true, false],   // our check-needed hold: a new payment still applies
        ['holded', 'holded', 'pending_payment', false, false],           // held by the merchant: leave it alone
        ['processing', 'processing', null, false, true],
        ['complete', 'complete', null, false, true],
        ['closed', 'closed', null, false, true],
        ['holded', 'holded', 'processing', false, true],
        ['canceled', 'canceled', null, false, false],
        ['payment_review', 'payment_review', null, false, false],
    ];
    foreach ($cases as list($state, $status, $before, $needs, $paid)) {
        $w = mgWorld(['state' => $state, 'status' => $status, 'hold_before_state' => $before]);
        $o = $w->st->order(7);
        eq([$o['needs_payment'], $o['paid']], [$needs, $paid], "$state/$status");
    }
});
t('mg usdRate(): the ECB rate, cached for an hour; failures logged', function () {
    $w = mgWorld();
    eq($w->st->usdRate('EUR'), '1.0597');
    eq($w->net->last, 'https://api.frankfurter.dev/v1/latest?base=EUR&symbols=USD');
    eq([$w->st->usdRate('EUR'), $w->net->calls], ['1.0597', 1], 'cached');
    $w->clock->t += 3601;
    $w->st->usdRate('EUR');
    eq($w->net->calls, 2, 'expired');
    $w->net->body = 'oops';
    eq($w->st->usdRate('GBP'), null);
    eq($w->log->lines[0][0], 'error');
    eq([$w->st->usdRate('eur'), $w->st->usdRate('US D')], [null, null], 'only ISO codes');
});
t('mg savePayment()/lastPayment(): the newest payment of the order, from the module\'s table', function () {
    $w = mgWorld();
    eq($w->st->lastPayment(7), null);
    $w->st->savePayment(7, 'pay_a', '55.10', '52.00', 'EUR', NOW);
    $w->st->savePayment(7, 'pay_b', '56.00', '53.00', 'EUR', NOW + 5);
    $w->st->savePayment(9, 'pay_c', '1.00', '1.00', 'USD', NOW + 9);
    eq($w->st->lastPayment(7), ['payment_id' => 'pay_b', 'amount_usd' => '56.00', 'amount' => '53.00', 'currency' => 'EUR', 'created_at' => NOW + 5]);
});
t('mg claim(): only the first caller wins; unclaim() lets a retry win again', function () {
    $w = mgWorld();
    eq([$w->st->claim('pay_a'), $w->st->claim('pay_a'), $w->st->claim('pay_b')], [true, false, true]);
    $w->st->unclaim('pay_a');
    eq([$w->st->claim('pay_a'), $w->db->count('stegopay_claim')], [true, 2]);
});
t('mg complete(): capture notification for the base total with the payment id, invoice, processing, saved, emails sent', function () {
    $w = mgWorld(['base_grand_total' => '50.5000']);
    $w->st->complete(7, 'pay_x', 'Crypto payment pay_x received.');
    $o = $w->orders->rows[7];
    eq([$o->getState(), $o->d['total_paid'], count($o->d['invoices'])], ['processing', '52.0000', 1]);
    eq($o->d['invoices'][0]['transaction_id'], 'pay_x');
    eq($o->payment->captures, [['50.5000', true, 'pay_x']]);
    eq([$o->payment->getLastTransId(), $o->payment->getIsTransactionClosed()], ['pay_x', true]);
    eq((bool) preg_match('/^Crypto payment pay_x received\./', end($o->history)[0]), true);
    eq([$w->orders->saves, (array) $w->mails], [1, ['7']]);
});
t('mg complete(): an order on our check-needed hold is released first; a failing email is logged, not fatal', function () {
    $w = mgWorld(['state' => 'holded', 'status' => 'stegopay_review', 'hold_before_state' => 'pending_payment', 'hold_before_status' => 'pending_payment']);
    $st = new MagentoStore($w->orders, $w->db, 'stegopay_payment', 'stegopay_claim', $w->cache, $w->log, MG_SECRET,
        function () { throw new RuntimeException('no mail server'); });
    $st->complete(7, 'pay_x', 'paid');
    eq([$w->orders->rows[7]->getState(), $w->orders->rows[7]->getHoldBeforeState()], ['processing', null]);
    eq($w->log->lines[0][0], 'error');
});
t('mg complete(): a failed save throws, so the webhook unclaims and is retried', function () {
    $w = mgWorld();
    $w->orders->fail = true;
    try { $w->st->complete(7, 'pay_x', 'paid'); throw new Exception('no throw'); } catch (RuntimeException $e) { eq($e->getMessage(), 'db down'); }
    eq([count((array) $w->mails), $w->orders->rows[7]->getState()], [0, 'pending_payment']);
});
t('mg hold(): a pending order is put on hold with the check-needed status and a private comment', function () {
    $w = mgWorld();
    $w->st->hold(7, 'Crypto payment pay_x ended short.');
    $o = $w->orders->rows[7];
    eq([$o->getState(), $o->getStatus(), $o->getHoldBeforeState()], ['holded', 'stegopay_review', 'pending_payment']);
    eq(end($o->history), ['Crypto payment pay_x ended short.', 'stegopay_review']);
    // and a second problem on the same order keeps it there
    $w->st->hold(7, 'again');
    eq([$w->orders->rows[7]->getState(), $w->orders->rows[7]->getStatus(), $w->orders->rows[7]->getHoldBeforeState()], ['holded', 'stegopay_review', 'pending_payment']);
});
t('mg hold(): a cancelled order can\'t be held: comment only, status kept, logged', function () {
    $w = mgWorld(['state' => 'canceled', 'status' => 'canceled']);
    $w->st->hold(7, 'paid after cancel');
    $o = $w->orders->rows[7];
    eq([$o->getState(), $o->getStatus(), end($o->history)], ['canceled', 'canceled', ['paid after cancel', 'canceled']]);
    eq($w->log->lines[0][0], 'warning');
});
t('mg note(): a private comment, status unchanged; a missing order is skipped', function () {
    $w = mgWorld();
    $w->st->note(7, 'seen');
    eq([end($w->orders->rows[7]->history), $w->orders->rows[7]->getStatus()], [['seen', 'pending_payment'], 'pending_payment']);
    $w->st->note(99, 'nobody');
    eq($w->orders->saves, 1);
});
t('mg end to end through Logic: EUR order priced in USD with the order number, paid once, repeats change nothing', function () {
    global $OPTS;
    $w = mgWorld(['total_paid' => null]);
    $api = new FakeApi();
    $c = new Client('https://api.stegopay.com', 'stego_live_x', $api->transport());
    $s = Logic::settings($OPTS);
    Logic::startPayment(7, ['success' => 'https://shop.example/checkout/onepage/success/'], $s, $c, $w->st, NOW);
    $body = $api->calls[0][2];
    eq([$body['amount_usd'], $body['description'], $body['metadata']['amount'], $body['metadata']['currency']], ['55.10', 'Order #000000042', '52.00', 'EUR']);
    $pid = $w->st->lastPayment(7)['payment_id'];
    $api->payments[$pid]['status'] = 'paid';
    eq(hook($api, $c, $w->st, 'payment.paid', $pid, $s), [200, 'ok']);
    eq(hook($api, $c, $w->st, 'payment.paid', $pid, $s), [200, 'already recorded']);
    $o = $w->orders->rows[7];
    eq([$o->getState(), count($o->d['invoices']), $o->d['invoices'][0]['transaction_id'], count((array) $w->mails)], ['processing', 1, $pid, 1]);
    // a second checkout paid for the same order: a note, no second invoice
    $api->payments['pay_extra'] = ['payment_id' => 'pay_extra', 'status' => 'paid', 'amount_usd' => '55.10', 'metadata' => $body['metadata']];
    hook($api, $c, $w->st, 'payment.paid', 'pay_extra', $s);
    $o = $w->orders->rows[7];
    eq([count($o->d['invoices']), $o->getState()], [1, 'processing']);
    eq((bool) preg_match('/paid twice/', end($o->history)[0]), true);
});

// ------------------------------------------------------------------ the powered-by line at checkout
if (!interface_exists('Magento\Checkout\Model\ConfigProviderInterface')) {
    eval('namespace Magento\Checkout\Model; interface ConfigProviderInterface { public function getConfig(); }');
}
if (!interface_exists('Magento\Framework\App\Config\ScopeConfigInterface')) {
    eval('namespace Magento\Framework\App\Config; interface ScopeConfigInterface { public function getValue($path, $scopeType = "default", $scopeCode = null); public function isSetFlag($path, $scopeType = "default", $scopeCode = null); }');
}
require_once __DIR__ . '/../Model/ConfigProvider.php';
t('mg checkout config: the powered-by line is on by default (config.xml), off when set to No, per store view', function () {
    $x = simplexml_load_file(__DIR__ . '/../etc/config.xml');
    eq((string) $x->default->payment->stegopay->powered_by, '1');
    $f = simplexml_load_file(__DIR__ . '/../etc/adminhtml/system.xml')->xpath('//field[@id="powered_by"]');
    eq([count($f), (string) $f[0]->source_model, (string) $f[0]['showInStore']], [1, 'Magento\Config\Model\Config\Source\Yesno', '1']);
    $scope = new class implements Magento\Framework\App\Config\ScopeConfigInterface {
        public $v = null; public $asked = [];
        public function getValue($path, $scopeType = 'default', $scopeCode = null) { $this->asked[] = [$path, $scopeType]; return $this->v; }
        public function isSetFlag($path, $scopeType = 'default', $scopeCode = null) { return (bool) $this->v; }
    };
    $p = new StegoPay\Cryptocurrency\Model\ConfigProvider($scope);
    foreach ([[null, true], ['1', true], ['0', false]] as [$v, $on]) {
        $scope->v = $v;
        eq($p->getConfig(), ['payment' => ['stegopay' => ['poweredBy' => $on]]], var_export($v, true));
    }
    eq($scope->asked[0], ['payment/stegopay/powered_by', 'store']);
    $di = simplexml_load_file(__DIR__ . '/../etc/frontend/di.xml');
    eq((string) $di->xpath('//type[@name="Magento\Checkout\Model\CompositeConfigProvider"]//item')[0], 'StegoPay\Cryptocurrency\Model\ConfigProvider');
    $tpl = file_get_contents(__DIR__ . '/../view/frontend/web/template/payment/stegopay.html');
    eq(substr_count($tpl, '<!-- ko if: isPoweredBy() -->'), 1);
    eq(strpos($tpl, 'Powered by <a href="https://stegopay.com" target="_blank" rel="noopener"') !== false, true);
    eq(strpos(file_get_contents(__DIR__ . '/../view/frontend/web/js/view/payment/method-renderer/stegopay.js'), 'checkoutConfig.payment.stegopay') !== false, true);
});
