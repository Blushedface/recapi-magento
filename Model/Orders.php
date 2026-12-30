<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The default store view's past orders to recapi (POST /v1/events:import),
 * so its first lists learn from the shop's sales, not only from the visits
 * since the module was installed: `bin/magento recapi:send-orders`.
 *
 * One purchase per product line, as the order observer sends it live: the
 * customer id as user; a guest as a keyed hash of their email under the
 * store's own key (the address never leaves the store, and one guest's
 * orders stay one buyer); without an email, one visitor per order.
 *
 * Each line goes with an id of its own (`magento-line-` + the line's id),
 * which recapi keeps: the command run again stores nothing twice, even
 * after a reinstall. A line the observer already sent live, under this id
 * or, by an older module, a random one, is paired by recapi with that
 * purchase (same product, within minutes) and skipped. A line still waiting
 * to go live (Purchases) is left out: imported, it would never count on Home.
 */
class Orders
{
    /** The API's training window (docs/api.md), less an hour: a line at its edge is refused by the time it arrives. */
    public const DAYS = 90;
    private const MARGIN = 3600;
    public const BATCH = 1000;
    public const TIMEOUT = 30.0;
    /** Tries of one batch: a 429 waits its Retry-After, a 5xx or a network error 1, 2, 4 then 8 s. */
    private const TRIES = 5;
    /** Never paid: a payment page left before paying, or an order cancelled. */
    private const UNPAID = ['canceled', 'pending_payment'];
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly StoreManagerInterface $stores,
        private readonly Config $config,
        private readonly EncryptorInterface $encryptor,
        private readonly Site $site,
        private readonly Purchases $purchases,
    ) {
    }

    /**
     * Sends every product line of the last 90 days' paid orders, oldest
     * first, BATCH a request.
     *
     * @param ?callable(array{lines: int, stored: int, skipped: int, refused: int}): void $progress after each batch
     * @return array{orders: int, lines: int, stored: int, skipped: int, refused: int}
     */
    public function sendPast(?callable $progress = null, ?int $now = null): array
    {
        $store = $this->stores->getDefaultStoreView();
        $api = $this->config->apiUrl($store->getId());
        $key = $this->config->secretKey($store->getId());
        if ($api === '' || $key === '') {
            throw new \RuntimeException('the API address or the secret key is not set for the default store view');
        }
        if ($this->site->paused()) {
            throw new \RuntimeException($this->site->sentence() . ' ' . Site::RESUME);
        }
        $since = gmdate('Y-m-d H:i:s', ($now ?? time()) - self::DAYS * 86400 + self::MARGIN);
        $total = ['orders' => 0, 'lines' => 0, 'stored' => 0, 'skipped' => 0, 'refused' => 0];
        $orders = [];
        $last = 0;
        $waiting = $this->purchases->eventIds();
        do {
            $rows = $this->lines((int) $store->getId(), $since, $last);
            $events = [];
            foreach ($rows as $row) {
                $last = (int) $row['item_id'];
                if (isset($waiting['magento-line-' . $row['item_id']])) {
                    continue;
                }
                $orders[$row['order_id']] = true;
                $events[] = $this->event($row);
            }
            if ($events !== []) {
                $reply = $this->send($api, $key, $events);
                $accepted = (int) ($reply['accepted'] ?? 0);
                $skipped = (int) ($reply['skipped'] ?? 0);
                $total['lines'] += count($events);
                $total['skipped'] += $skipped;
                $total['stored'] += $accepted - $skipped;
                $total['refused'] += is_array($reply['rejected'] ?? null) ? count($reply['rejected']) : 0;
                if ($progress !== null) {
                    $progress($total);
                }
            }
        } while (count($rows) === self::BATCH);
        $total['orders'] = count($orders);
        return $total;
    }

    /**
     * The next BATCH product lines after line $after, by line id: an order
     * placed meanwhile shifts no page. The lines a shopper sees, as the
     * observer sends them: a configurable product's line, not its child's.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(int $store, string $since, int $after): array
    {
        $db = $this->resources->getConnection();
        $select = $db->select()
            ->from(['i' => $this->resources->getTableName('sales_order_item')],
                ['item_id', 'product_id', 'row_total', 'discount_amount'])
            ->join(['o' => $this->resources->getTableName('sales_order')], 'o.entity_id = i.order_id',
                ['order_id' => 'entity_id', 'increment_id', 'customer_id', 'customer_email', 'created_at', 'order_currency_code'])
            ->where('i.parent_item_id IS NULL')
            ->where('i.product_id IS NOT NULL')
            ->where('o.store_id = ?', $store)
            ->where('o.created_at >= ?', $since)
            ->where('o.state IS NULL OR o.state NOT IN (?)', self::UNPAID)
            ->where('i.item_id > ?', $after)
            ->order('i.item_id ASC')
            ->limit(self::BATCH);
        return $db->fetchAll($select);
    }

    /** One line as the import's event: the observer's ids and amount, the order's time. */
    private function event(array $row): array
    {
        $event = [
            'item_id' => (string) $row['product_id'],
            'level' => 10,
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z', strtotime($row['created_at'] . ' UTC')),
            'event_id' => 'magento-line-' . $row['item_id'],
        ];
        $email = strtolower(trim((string) $row['customer_email']));
        if ($row['customer_id']) {
            $event['user_id'] = (string) $row['customer_id'];
        } elseif ($email !== '') {
            $event['user_id'] = self::guest($this->encryptor->hash($email));
        } else {
            $event['anon_id'] = 'magento-order-' . $row['increment_id'];
        }
        $currency = (string) $row['order_currency_code'];
        if (is_numeric($row['row_total']) && preg_match('/^[A-Za-z]{3}$/', $currency)) {
            $value = (float) $row['row_total'] - (is_numeric($row['discount_amount']) ? (float) $row['discount_amount'] : 0.0);
            if (is_finite($value) && $value >= 0) {
                $event['value'] = round($value, 4);
                $event['currency'] = strtoupper($currency);
            }
        }
        return $event;
    }

    /**
     * A guest's user id from the keyed hash of their lowercased email: the
     * store's key, so recapi can't tell the address, and nobody without the
     * key can test one.
     */
    public static function guest(string $hash): string
    {
        return 'magento-' . substr($hash, 0, 32);
    }

    /**
     * One batch, retried while recapi may take it later: a 429 after its
     * Retry-After, a 5xx or a network error with backoff. Any other refusal
     * stops the command: the next batch would meet it too.
     *
     * @return array<string, mixed> the API's reply
     */
    protected function send(string $api, string $key, array $events): array
    {
        $body = json_encode(['events' => $events], self::JSON);
        for ($try = 1; ; $try++) {
            [$status, $text, $wait, $error] = $this->post($api . '/v1/events:import', $key, $body);
            $retry = $status === 0 || $status === 429 || $status >= 500;
            if ($status >= 200 && $status < 300) {
                $reply = json_decode($text, true);
                return is_array($reply) ? $reply : [];
            }
            if (!$retry || $try >= self::TRIES) {
                $reply = json_decode($text, true);
                $message = is_string($reply['error']['message'] ?? null) ? $reply['error']['message'] : $error;
                throw new \RuntimeException(trim(sprintf('HTTP %d %s', $status, $message)));
            }
            sleep($status === 429 ? max(1, $wait) : 2 ** ($try - 1));
        }
    }

    /** @return array{0: int, 1: string, 2: int, 3: string} status (0: no answer), body, Retry-After seconds, curl's error */
    protected function post(string $url, string $key, string $body): array
    {
        $retryAfter = 0;
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Accept: application/json',
                'User-Agent: recapi-magento/' . Config::VERSION, 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) (self::TIMEOUT * 1000),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfter): int {
                if (preg_match('/^retry-after:\s*(\d+)/i', $line, $m)) {
                    $retryAfter = min(60, (int) $m[1]);
                }
                return strlen($line);
            },
        ]);
        $text = curl_exec($curl);
        if (!is_string($text)) {
            return [0, '', 0, curl_error($curl) ?: 'curl error ' . curl_errno($curl)];
        }
        return [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $text, $retryAfter, ''];
    }
}
