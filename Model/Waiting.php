<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * What the store tells recapi of its own accord (deleted customers,
 * refunds; an order's purchases only once a try failed: Purchases): kept first in Magento's flag table, per recapi shop, then sent
 * once the response is out, BATCH a call. A failure leaves them for the cron
 * job: a 429 after its Retry-After, an outage at its next run, a refusal (a
 * revoked key) a day later. Each full batch goes at once, so the flag stays
 * small while recapi answers. Every change to the flag reads it again under
 * a lock: the cron job and another admin's request write it beside a
 * request's calls. A paused copy (Site) sends nothing: its customers and
 * orders are the live shop's.
 *
 * Each entry is a string, the same one when it is kept twice: an id, or a
 * refund's or a purchase's JSON.
 */
abstract class Waiting
{
    /** The flag's code, one per subclass. */
    public const FLAG = '';
    /** The API's batch (docs/api.md). */
    public const BATCH = 1000;
    /**
     * The most kept waiting per shop while recapi does not answer, set by
     * each subclass for the size of its entries: the flag is a mediumtext
     * (16 MB), and Magento's adapter runs with SQL_MODE '' so an oversize
     * save is cut short in silence, the flag then unreadable and every entry
     * lost. MariaDB's default max_allowed_packet is 16 MB too. 100,000 ids
     * of at most 40 characters is about 5 MB. Past the cap the entries are
     * logged, never silently dropped.
     */
    public const KEPT = 100000;
    /** Seconds a write waits for another's: each holds the lock for one read and one write. */
    public const LOCK_WAIT = 30;
    /** A refusal needs the shop to act: a day, then again. */
    public const DAY = 86400;
    /** Within an admin's request: longer than a page's 2 s, well within PHP's 30. */
    private const TIMEOUT = 10;
    protected const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    private bool $registered = false;
    /** The last 429's Retry-After, in seconds. */
    private int $retryAfter = 0;
    /** Shops whose call failed in this request: the cron job tries again, not every change after it. */
    private array $failed = [];

    public function __construct(
        protected readonly StoreManagerInterface $stores,
        protected readonly Config $config,
        protected readonly Site $site,
        private readonly FlagManager $flags,
        private readonly LockManagerInterface $locks,
        protected readonly LoggerInterface $logger,
    ) {
    }

    /** The API path the entries go to. */
    abstract protected function path(): string;

    /**
     * A call's body for these entries.
     *
     * @param list<string> $entries
     */
    abstract protected function body(array $entries): array;

    /** What waits, for the log: "ids not erased", "refunds not sent". */
    abstract protected function noun(): string;

    /**
     * recapi took a batch: its reply, for what it refused.
     *
     * @param list<string> $entries
     */
    protected function answered(array $entries, array $reply): void
    {
    }

    /**
     * Adds entries to what waits and sends them once the response is out:
     * a full batch at once.
     *
     * @param array<string, list<string>> $entries store id (shops()'s) => entries
     */
    protected function add(array $entries): void
    {
        if ($this->keep($entries)) {
            $this->sendDue(null, true);
        }
        if (!$this->registered) {
            $this->registered = true;
            register_shutdown_function(function (): void {
                if (function_exists('fastcgi_finish_request')) {
                    fastcgi_finish_request();
                } elseif (function_exists('litespeed_finish_request')) {
                    litespeed_finish_request();
                }
                $this->sendDue();
            });
        }
    }

    /**
     * The cron job, and the end of a request that kept entries: what is
     * due goes. $full sends only whole batches (within the request: the
     * rest goes at its end).
     */
    public function sendDue(?int $now = null, bool $full = false): void
    {
        $now ??= time();
        if ($this->site->paused()) {
            return;
        }
        $shops = $this->shops();
        $sent = [];
        $failed = [];
        foreach ($this->waiting() as $store => $entry) {
            if ($entry['next'] > $now || isset($this->failed[$store])) {
                continue;
            }
            if (!isset($shops[$store])) {
                // Its keys gone: no shop to send them to, and no failure to show.
                $sent[$store] = $entry['ids'];
                continue;
            }
            $ids = $this->due((string) $store, $entry['ids']);
            if ($full) {
                $ids = array_slice($ids, 0, intdiv(count($ids), self::BATCH) * self::BATCH);
            }
            if ($ids === []) {
                continue;
            }
            [$api, $key] = $shops[$store];
            $sent[$store] = [];
            try {
                foreach (array_chunk($ids, self::BATCH) as $batch) {
                    $reply = $this->post($api, $key, $batch);
                    array_push($sent[$store], ...$batch);
                    $this->answered($batch, $reply);
                }
            } catch (\RuntimeException $error) {
                $this->logger->error(sprintf('recapi: %d %s yet, the module tries again: %s', count($ids) - count($sent[$store]), $this->noun(), $error->getMessage()));
                $this->failed[$store] = true;
                $failed[$store] = ['next' => $now + $this->waitAfter($error), 'error' => $error->getMessage()];
            }
        }
        if ($sent === []) {
            return;
        }
        // What waits now, not what was read before the calls: entries kept
        // meanwhile stay, and only those this run sent leave.
        $this->update(function (array $waiting) use ($sent, $failed, $now): array {
            foreach ($sent as $store => $done) {
                if (!isset($waiting[$store])) {
                    continue;
                }
                $entry = $waiting[$store];
                $entry['ids'] = array_values(array_diff($entry['ids'], $done));
                if (isset($failed[$store])) {
                    $entry = array_replace($entry, $failed[$store]);
                } elseif ($done !== []) {
                    // recapi answered: the entries left were kept since, or are a batch's remainder.
                    $entry = array_replace($entry, ['since' => $now, 'error' => '']);
                }
                if ($entry['ids'] === []) {
                    unset($waiting[$store]);
                } else {
                    $waiting[$store] = $entry;
                }
            }
            return $waiting;
        });
    }

    /**
     * The entries that may go now; the others stay for a later run.
     *
     * @param list<string> $entries
     * @return list<string>
     */
    protected function due(string $store, array $entries): array
    {
        return $entries;
    }

    /** Seconds until the next try: a 429's own wait, a day after a refusal, the cron job's next run after an outage. */
    protected function waitAfter(\RuntimeException $error): int
    {
        $status = $error->getCode();
        return $status === 429 ? $this->retryAfter : ($status >= 400 && $status < 500 ? self::DAY : 0);
    }

    /**
     * What has failed for a day: the entries still waiting and the time the
     * oldest was kept, or null. A wait that is only a 429 or a call not
     * tried yet is no failure.
     *
     * @return ?array{ids: int, since: int, error: string}
     */
    public function late(?int $now = null): ?array
    {
        $now ??= time();
        $late = null;
        foreach ($this->waiting() as $entry) {
            if ($entry['error'] !== '' && $now - $entry['since'] >= self::DAY) {
                $late = [
                    'ids' => ($late['ids'] ?? 0) + count($entry['ids']),
                    'since' => min($late['since'] ?? PHP_INT_MAX, $entry['since']),
                    'error' => $late['error'] ?? $entry['error'],
                ];
            }
        }
        return $late;
    }

    /**
     * The recapi shops the store views name, one store view each (the first
     * of those with the same keys): two store views can be two shops.
     *
     * @return array<string, array{0: string, 1: string}> store id => [API address, secret key]
     */
    protected function shops(): array
    {
        $shops = [];
        $seen = [];
        $stores = $this->stores->getStores();
        $default = $this->stores->getDefaultStoreView();
        if ($default !== null) {
            array_unshift($stores, $default);
        }
        foreach ($stores as $store) {
            $id = (string) $store->getId();
            $api = $this->config->apiUrl($id);
            $key = $this->config->secretKey($id);
            if ($api !== '' && $key !== '' && !isset($seen[$api . "\n" . $key])) {
                $seen[$api . "\n" . $key] = true;
                $shops[$id] = [$api, $key];
            }
        }
        return $shops;
    }

    /** The store view shops() names this store view's recapi shop by, or null without keys. */
    protected function shopOf(int|string|null $store): ?string
    {
        $shop = [$this->config->apiUrl($store), $this->config->secretKey($store)];
        foreach ($this->shops() as $id => $one) {
            if ($one === $shop) {
                return (string) $id;
            }
        }
        return null;
    }

    /**
     * Adds entries to what waits, due now for a shop with nothing waiting;
     * otherwise at that shop's next try: a 429's wait holds for them too.
     * True when a shop has a full batch due. $failure is the try that just
     * failed, when one was made before keeping them.
     *
     * @param array<string, list<string>> $ids store id => entries
     * @param ?array{next: int, error: string} $failure
     */
    protected function keep(array $ids, ?array $failure = null): bool
    {
        $now = time();
        $full = false;
        $this->update(function (array $waiting) use ($ids, $now, $failure, &$full): array {
            foreach ($ids as $store => $add) {
                $entry = $waiting[$store] ?? ['ids' => [], 'since' => $now, 'next' => $now, 'error' => ''];
                $all = array_values(array_unique(array_merge($entry['ids'], $add)));
                if (count($all) > static::KEPT) {
                    $this->spilled(array_slice($all, static::KEPT));
                    $all = array_slice($all, 0, static::KEPT);
                }
                $entry['ids'] = $all;
                if ($failure !== null) {
                    $entry = array_replace($entry, ['next' => max($entry['next'], $failure['next']), 'error' => $failure['error']]);
                }
                $waiting[$store] = $entry;
                $full = $full || (count($all) >= self::BATCH && $entry['next'] <= $now);
            }
            return $waiting;
        });
        return $full;
    }

    /**
     * The flag is full: the entries go to the log, the shop's last record of them.
     *
     * @param list<string> $entries
     */
    protected function spilled(array $entries): void
    {
        $this->logger->error(sprintf(
            'recapi: %d %s (Recapi has not answered for a while): send them with POST %s: %s',
            count($entries),
            $this->notKept(),
            $this->path(),
            json_encode($this->body($entries), self::JSON),
        ));
    }

    /** What the log says of entries past the cap: "ids not kept for erasure". */
    abstract protected function notKept(): string;

    /**
     * Reads, changes and saves what waits under a lock, so two requests
     * (or a request and the cron job) never save over each other's entries.
     *
     * @param callable(array): array $change
     */
    protected function update(callable $change): void
    {
        $locked = false;
        $why = 'another write held it ' . static::LOCK_WAIT . ' s';
        try {
            $locked = $this->locks->lock(static::FLAG, static::LOCK_WAIT);
        } catch (\Throwable $error) {
            $why = $error->getMessage();
        }
        if (!$locked) {
            // Saving all the same: a write that may race loses less than one not made.
            $this->logger->warning(sprintf('recapi: %s saved without a lock: %s', $this->flagNoun(), $why));
        }
        try {
            $this->save($change($this->waiting()));
        } finally {
            if ($locked) {
                $this->locks->unlock(static::FLAG);
            }
        }
    }

    /** The flag's contents, for the log: "erasures", "refunds". */
    abstract protected function flagNoun(): string;

    /** @return array<string, array{ids: list<string>, since: int, next: int, error: string}> */
    protected function waiting(): array
    {
        $data = $this->flags->getFlagData(static::FLAG);
        $waiting = [];
        foreach (is_array($data) ? $data : [] as $store => $entry) {
            $ids = is_array($entry['ids'] ?? null) ? array_values(array_filter($entry['ids'], 'is_string')) : [];
            if ($ids !== []) {
                $waiting[(string) $store] = [
                    'ids' => $ids,
                    'since' => (int) ($entry['since'] ?? 0),
                    'next' => (int) ($entry['next'] ?? 0),
                    'error' => (string) ($entry['error'] ?? ''),
                ];
            }
        }
        return $waiting;
    }

    private function save(array $waiting): void
    {
        if ($waiting === []) {
            $this->flags->deleteFlag(static::FLAG);
        } else {
            $this->flags->saveFlag(static::FLAG, $waiting);
        }
    }

    /**
     * One batch of entries sent, with recapi's reply.
     *
     * @param list<string> $entries
     */
    protected function post(string $api, string $key, array $entries): array
    {
        return $this->call($api, $key, $this->path(), $this->body($entries));
    }

    /**
     * One POST, its reply decoded ([] when not JSON). A failure throws a
     * RuntimeException coded with the HTTP status (0 for no answer); a 429
     * keeps its Retry-After.
     */
    protected function call(string $api, string $key, string $path, array $body, int $timeout = self::TIMEOUT): array
    {
        $this->retryAfter = 0;
        $retryAfter = &$this->retryAfter;
        $curl = curl_init($api . $path);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($body, self::JSON),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Accept: application/json',
                'User-Agent: recapi-magento/' . Config::VERSION, 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfter): int {
                if (preg_match('/^retry-after:\s*(\d+)/i', $line, $m)) {
                    $retryAfter = min(self::DAY, (int) $m[1]);
                }
                return strlen($line);
            },
        ]);
        $text = curl_exec($curl);
        if (!is_string($text)) {
            throw new \RuntimeException(curl_error($curl) ?: 'curl error ' . curl_errno($curl), 0);
        }
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $reply = json_decode($text, true);
        if ($status >= 200 && $status < 300) {
            return is_array($reply) ? $reply : [];
        }
        $message = is_string($reply['error']['message'] ?? null) ? $reply['error']['message'] : '';
        throw new \RuntimeException(trim(sprintf('HTTP %d %s', $status, $message)), $status);
    }
}
