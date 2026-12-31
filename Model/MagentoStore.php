<?php
/**
 * The Store interface on top of Magento 2.4. Orders change only through Magento's own order and payment models:
 * a paid order gets a capture notification (registerCaptureNotification, as Magento's PayPal IPN does), which
 * creates the invoice, records the capture transaction under the payment id and moves the order to Processing.
 *
 * Unpaid orders wait in Magento's Pending Payment state. Orders that need the merchant's eye are put on hold with
 * the status "Crypto payment: check needed"; Unhold puts them back where they were.
 *
 * Collaborators are passed in already built (see Runtime), so this class can be tested without Magento.
 *
 * @license OSL-3.0
 */

namespace StegoPay\Cryptocurrency\Model;

use StegoPay\Cryptocurrency\Core\Money;
use StegoPay\Cryptocurrency\Core\Store;

final class MagentoStore implements Store
{
    const REVIEW_STATUS = 'stegopay_review';
    const RATES = 'https://api.frankfurter.dev/v1/latest';   // European Central Bank reference rates, daily
    const RATE_TTL = 3600;
    const INSERT_IGNORE = 2;                                 // Magento\Framework\DB\Adapter\AdapterInterface::INSERT_IGNORE

    const OPEN_STATES = ['new', 'pending_payment'];
    const PAID_STATES = ['processing', 'complete', 'closed'];

    /** @var object OrderRepositoryInterface (get, save) */
    private $orders;
    /** @var object Magento DB adapter (fetchRow, insert, insertArray, delete) */
    private $db;
    /** @var string */
    private $tPayment;
    /** @var string */
    private $tClaim;
    /** @var object CacheInterface (load, save) */
    private $cache;
    /** @var object PSR-3 logger */
    private $logger;
    /** @var string the deployment's crypt key: order keys are made with it */
    private $secret;
    /** @var callable|null fn($order): void  sends the order and invoice emails */
    private $mailer;
    /** @var callable fn(string $url): ?string */
    private $http;
    /** @var callable fn(): int */
    private $clock;

    public function __construct($orders, $db, string $tPayment, string $tClaim, $cache, $logger, string $secret,
                                ?callable $mailer = null, ?callable $http = null, ?callable $clock = null)
    {
        $this->orders = $orders;
        $this->db = $db;
        $this->tPayment = $tPayment;
        $this->tClaim = $tClaim;
        $this->cache = $cache;
        $this->logger = $logger;
        $this->secret = $secret;
        $this->mailer = $mailer;
        $this->http = $http ?: [self::class, 'httpGet'];
        $this->clock = $clock ?: 'time';
    }

    /** Order key sent with the payment: ties it to this shop, so a sibling shop on the same account can't complete our order. */
    public function orderKey(int $orderId): string
    {
        if ($this->secret === '') {
            throw new \RuntimeException('no crypt key in app/etc/env.php');
        }
        return substr(hash_hmac('sha256', 'order:' . $orderId, $this->secret), 0, 32);
    }

    private function load(int $id)
    {
        if ($id <= 0) {
            return null;
        }
        try {
            return $this->orders->get($id);
        } catch (\Exception $e) {
            return null;
        }
    }

    private function mustLoad(int $id)
    {
        $o = $this->load($id);
        if (!$o) {
            throw new \RuntimeException('order ' . $id . ' not found');
        }
        return $o;
    }

    /** Held by this module (not by the merchant), from a state that still takes a payment. */
    private static function ourHold($o): bool
    {
        return $o->getState() === 'holded' && $o->getStatus() === self::REVIEW_STATUS
            && in_array((string) $o->getHoldBeforeState(), self::OPEN_STATES, true);
    }

    // ------------------------------------------------------------------ Store

    public function order(int $id): ?array
    {
        $o = $this->load($id);
        if (!$o) {
            return null;
        }
        $state = (string) $o->getState();
        $effective = $state === 'holded' ? (string) $o->getHoldBeforeState() : $state;
        return [
            'id' => (int) $o->getEntityId(),
            'number' => (string) $o->getIncrementId(),
            'key' => $this->orderKey((int) $o->getEntityId()),
            // the total in the order's own currency, as the customer saw it
            'total' => Money::norm((string) $o->getGrandTotal()),
            'currency' => (string) $o->getOrderCurrencyCode(),
            'needs_payment' => in_array($state, self::OPEN_STATES, true) || self::ourHold($o),
            'paid' => in_array($effective, self::PAID_STATES, true),
            'status' => (string) $o->getStatus(),
        ];
    }

    public function usdRate(string $currency): ?string
    {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }
        // Not Magento's own currency rates: a fresh install ships rates from years ago (EUR->USD 1.415), which would
        // overprice orders by a third in shops that never update them.
        $key = 'stegopay_usd_' . strtolower($currency);
        $now = (int) call_user_func($this->clock);
        $cached = json_decode((string) $this->cache->load($key), true);
        if (is_array($cached) && isset($cached['rate'], $cached['at']) && $now - (int) $cached['at'] < self::RATE_TTL
            && preg_match('/^\d+(\.\d+)?$/', (string) $cached['rate'])) {
            return (string) $cached['rate'];
        }
        $body = call_user_func($this->http, self::RATES . '?base=' . $currency . '&symbols=USD');
        $j = is_string($body) ? json_decode($body, true) : null;
        $usd = $j['rates']['USD'] ?? null;
        if (!is_numeric($usd) || (float) $usd <= 0) {
            $this->log('error', 'exchange rate lookup failed for ' . $currency);
            return null;
        }
        $rate = rtrim(rtrim(sprintf('%.8F', (float) $usd), '0'), '.');
        $this->cache->save(json_encode(['rate' => $rate, 'at' => $now]), $key, [], self::RATE_TTL);
        return $rate;
    }

    public function lastPayment(int $orderId): ?array
    {
        $row = $this->db->fetchRow('SELECT payment_id, amount_usd, amount, currency, created_at FROM ' . $this->tPayment
            . ' WHERE order_id = ? ORDER BY entity_id DESC LIMIT 1', [$orderId]);
        if (!$row || empty($row['payment_id'])) {
            return null;
        }
        $row['created_at'] = (int) $row['created_at'];
        return $row;
    }

    public function savePayment(int $orderId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        $this->db->insert($this->tPayment, ['payment_id' => $paymentId, 'order_id' => $orderId, 'amount_usd' => $amountUsd,
                                            'amount' => $amount, 'currency' => $currency, 'created_at' => $now]);
    }

    public function claim(string $paymentId): bool
    {
        // one row per payment id (primary key): of two webhooks at once, only one inserts it
        $n = $this->db->insertArray($this->tClaim, ['payment_id', 'created_at'],
                                    [[$paymentId, (int) call_user_func($this->clock)]], self::INSERT_IGNORE);
        return (int) $n === 1;
    }

    public function unclaim(string $paymentId): void
    {
        $this->db->delete($this->tClaim, ['payment_id = ?' => $paymentId]);
    }

    public function complete(int $orderId, string $paymentId, string $note): void
    {
        $o = $this->mustLoad($orderId);
        if (self::ourHold($o)) {
            $o->unhold();
        }
        $p = $o->getPayment();
        $p->setTransactionId($paymentId);
        $p->setLastTransId($paymentId);
        $p->setIsTransactionClosed(true);
        $p->setPreparedMessage($note);
        // the whole order, in the base currency; skip fraud detection: the amount was checked against the API
        $p->registerCaptureNotification($o->getBaseGrandTotal(), true);
        $this->orders->save($o);
        if ($this->mailer) {
            try {
                call_user_func($this->mailer, $o);
            } catch (\Throwable $e) {
                // the order is paid either way; the merchant can resend from the admin
                $this->log('error', 'order paid, but the emails could not be sent: ' . $e->getMessage(), ['order' => $orderId]);
            }
        }
    }

    public function hold(int $orderId, string $note): void
    {
        $o = $this->mustLoad($orderId);
        if ($o->canHold()) {
            $o->hold();
            $o->addCommentToStatusHistory($note, self::REVIEW_STATUS);
        } elseif ($o->getState() === 'holded') {
            $o->addCommentToStatusHistory($note, self::REVIEW_STATUS);
        } else {
            // cancelled, closed or complete: Magento can't hold it, so a comment and a log line
            $o->addCommentToStatusHistory($note);
            $this->log('warning', 'order needs a look: ' . $note, ['order' => $orderId]);
        }
        $this->orders->save($o);
    }

    public function note(int $orderId, string $note): void
    {
        $o = $this->load($orderId);
        if ($o) {
            $o->addCommentToStatusHistory($note);
            $this->orders->save($o);
        }
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $this->logger->log($level, 'Cryptocurrency payments: ' . $message, $context);
    }

    public static function httpGet(string $url): ?string
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
                                CURLOPT_FOLLOWLOCATION => false, CURLOPT_SSL_VERIFYPEER => true,
                                CURLOPT_HTTPHEADER => ['Accept: application/json']]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return ($body === false || $code !== 200) ? null : (string) $body;
    }
}
