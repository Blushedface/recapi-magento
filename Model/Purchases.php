<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

/**
 * The purchases of a placed order (Observer\OrderPlaced): sent once the
 * response is out, one try of at most 2 s, so a recapi outage never slows a
 * checkout. Unlike the rest of what waits (Waiting), nothing is kept while
 * recapi answers. When it doesn't, the purchases wait as they were built
 * (event id, time, visitor, clicked list, amount) for the cron job.
 *
 * A try that timed out may have been stored all the same, and recapi drops a
 * repeated event id for 2 minutes only: later, a resend would count twice in
 * the credited conversions and the bill. So a retry first asks which of the
 * purchases recapi has, with a refund of 0 by event id (POST /v1/refunds):
 * it takes nothing back, and a purchase never stored is answered as unknown.
 * Only those go.
 *
 * A purchase waits at most MAX_AGE: recapi dates an event older than 7 days
 * 7 days ago, which would move the sale.
 */
class Purchases extends Waiting
{
    public const FLAG = 'recapi_purchases';
    /**
     * A purchase kept is about 450 bytes of the flag with its escapes (ids,
     * a clicked list, an amount): 20,000 is about 9 MB, under the flag's 16
     * even with long ids.
     */
    public const KEPT = 20000;
    /** A buyer may be waiting where PHP can't end the response first (Apache's mod_php). */
    public const LOCK_WAIT = 2;
    /** Seconds the try at the checkout may take. */
    private const FIRST_TRY = 2;
    /** The API's 7 days, less an hour for the call. */
    public const MAX_AGE = 7 * self::DAY - 3600;

    /** @var array<string, list<string>> this request's purchases, by shops()'s store id */
    private array $queued = [];
    /** @var array<string, array<string, true>> what this run sent again, by store id: their refunds go at the next */
    private array $resent = [];

    /**
     * An order's purchases, sent once the response is out.
     *
     * @param list<array<string, mixed>> $events as POST /v1/events takes them
     */
    public function placed(int|string|null $store, array $events): void
    {
        $shop = $events === [] ? null : $this->shopOf($store);
        if ($shop === null) {
            return;
        }
        $entries = array_map(static fn (array $event): string => json_encode($event, self::JSON), $events);
        if ($this->queued === []) {
            register_shutdown_function(function (): void {
                // The flag's own table may fail too: the page is no worse for it.
                try {
                    $this->sendQueued();
                } catch (\Throwable $error) {
                    $this->logger->error('recapi: purchases lost: ' . $error->getMessage());
                }
            });
        }
        $this->queued[$shop] = array_merge($this->queued[$shop] ?? [], $entries);
    }

    private function sendQueued(): void
    {
        $queued = $this->queued;
        $this->queued = [];
        // The buyer's next page would otherwise wait on the session lock
        // while the purchases are sent.
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        } elseif (function_exists('litespeed_finish_request')) {
            litespeed_finish_request();
        }
        $shops = $this->shops();
        foreach ($queued as $store => $entries) {
            [$api, $key] = $shops[$store];
            try {
                while ($entries !== []) {
                    $batch = array_slice($entries, 0, self::BATCH);
                    $this->refused($batch, $this->call($api, $key, $this->path(), $this->body($batch), self::FIRST_TRY));
                    $entries = array_slice($entries, self::BATCH);
                }
            } catch (\RuntimeException $error) {
                $this->logger->error(sprintf('recapi: %d %s yet, the module tries again: %s', count($entries), $this->noun(), $error->getMessage()));
                $this->keep([$store => $entries], ['next' => time() + $this->waitAfter($error), 'error' => $error->getMessage()]);
            }
        }
    }

    public function sendDue(?int $now = null, bool $full = false): void
    {
        $now ??= time();
        if (!$this->site->paused()) {
            $old = static fn (array $event): bool => (int) strtotime((string) ($event['timestamp'] ?? '')) < $now - self::MAX_AGE;
            $dropped = $this->drop($old);
            if ($dropped > 0) {
                $this->logger->error(sprintf('recapi: %d purchases dropped after waiting 7 days: run bin/magento recapi:send-orders to give Recapi their orders', $dropped));
            }
        }
        parent::sendDue($now, $full);
    }

    /** Drops the waiting purchases of an erased person, by the ids recapi erases. */
    public function forget(array $ids): void
    {
        $ids = array_fill_keys($ids, true);
        $this->drop(static fn (array $event): bool => isset($ids[$event['user_id'] ?? '']) || isset($ids[$event['anon_id'] ?? '']));
    }

    /**
     * Names of the purchases a refund must not overtake: those waiting, and
     * those this run sent again, which recapi may still be storing.
     *
     * @return array<string, true> name() => true
     */
    public function held(string $store): array
    {
        $held = $this->resent[$store] ?? [];
        foreach ($this->events($this->waiting()[$store]['ids'] ?? []) as $event) {
            $held += self::names($event);
        }
        return $held;
    }

    /** @return array<string, true> the event ids waiting, for any shop */
    public function eventIds(): array
    {
        $ids = [];
        foreach ($this->waiting() as $entry) {
            foreach ($this->events($entry['ids']) as $event) {
                $ids[(string) ($event['event_id'] ?? '')] = true;
            }
        }
        return $ids;
    }

    /** What a refund calls its purchase: the event id, else its visitor and product (Refunds). */
    public static function name(array $refund): string
    {
        return isset($refund['event_id']) ? 'event ' . $refund['event_id']
            : (isset($refund['user_id']) ? 'user ' . $refund['user_id'] : 'anon ' . ($refund['anon_id'] ?? '')) . "\n" . ($refund['item_id'] ?? '');
    }

    /** An event's time as the API reads it, in UTC with its milliseconds. */
    public static function time(float $unix): string
    {
        $ms = (int) floor($unix * 1000);
        return gmdate('Y-m-d\TH:i:s', intdiv($ms, 1000)) . sprintf('.%03dZ', $ms % 1000);
    }

    /** @return array<string, true> every name() a refund of this purchase may use */
    private static function names(array $event): array
    {
        $names = [self::name(['event_id' => $event['event_id'] ?? '']) => true];
        foreach (['user_id', 'anon_id'] as $who) {
            if (isset($event[$who])) {
                $names[self::name([$who => $event[$who], 'item_id' => $event['item_id'] ?? ''])] = true;
            }
        }
        return $names;
    }

    /** The cron job's batch: what recapi doesn't have of it. */
    protected function post(string $api, string $key, array $entries): array
    {
        $events = $this->events($entries);
        $reply = $this->call($api, $key, '/v1/refunds', ['refunds' => array_map(
            static fn (array $event): array => ['event_id' => $event['event_id'], 'value' => 0, 'timestamp' => $event['timestamp']],
            $events,
        )]);
        $unknown = is_array($reply['rejected'] ?? null) ? $reply['rejected'] : [];
        if (($reply['accepted'] ?? null) !== count($entries) - count($unknown)) {
            // A proxy's page, say: taken as an answer, it would drop the purchases.
            throw new \RuntimeException('an answer that is not the API\'s', 0);
        }
        $missing = [];
        foreach ($unknown as $rejected) {
            $k = $rejected['index'] ?? null;
            if (is_int($k) && isset($entries[$k])) {
                $missing[] = $entries[$k];
            }
        }
        if ($missing === []) {
            return [];
        }
        $reply = parent::post($api, $key, $missing);
        $this->refused($missing, $reply);
        $store = (string) array_search([$api, $key], $this->shops(), true);
        foreach ($this->events($missing) as $event) {
            $this->resent[$store] = ($this->resent[$store] ?? []) + self::names($event);
        }
        return $reply;
    }

    /** Logs the purchases recapi refused, which it would refuse again. */
    private function refused(array $entries, array $reply): void
    {
        foreach (is_array($reply['rejected'] ?? null) ? $reply['rejected'] : [] as $rejected) {
            $event = json_decode($entries[(int) ($rejected['index'] ?? -1)] ?? '', true);
            $this->logger->error(sprintf('recapi: purchase %s refused: %s', (string) ($event['event_id'] ?? '?'), (string) ($rejected['error'] ?? '')));
        }
    }

    /**
     * Takes the purchases $which picks out of what waits, and counts them.
     *
     * @param callable(array): bool $which
     */
    private function drop(callable $which): int
    {
        $picked = fn (string $entry): bool => $which((array) json_decode($entry, true));
        $some = array_filter($this->waiting(), static fn (array $entry): bool => array_filter($entry['ids'], $picked) !== []);
        if ($some === []) {
            // Nearly always: no lock, no write.
            return 0;
        }
        $dropped = 0;
        $this->update(static function (array $waiting) use ($picked, &$dropped): array {
            foreach ($waiting as $store => $entry) {
                $left = array_values(array_filter($entry['ids'], static fn (string $one): bool => !$picked($one)));
                $dropped += count($entry['ids']) - count($left);
                if ($left === []) {
                    unset($waiting[$store]);
                } else {
                    $waiting[$store]['ids'] = $left;
                }
            }
            return $waiting;
        });
        return $dropped;
    }

    /**
     * @param list<string> $entries
     * @return list<array<string, mixed>>
     */
    private function events(array $entries): array
    {
        return array_map(static fn (string $entry): array => (array) json_decode($entry, true), $entries);
    }

    protected function path(): string
    {
        return '/v1/events';
    }

    protected function body(array $entries): array
    {
        return ['events' => $this->events($entries)];
    }

    protected function noun(): string
    {
        return 'purchases not sent';
    }

    protected function notKept(): string
    {
        return 'purchases not kept';
    }

    /** Counted, not printed: the shop has the orders, and a visitor's ids don't belong in a log. */
    protected function spilled(array $entries): void
    {
        $this->logger->error(sprintf('recapi: %d %s (Recapi has not answered for a while): run bin/magento recapi:send-orders once it does', count($entries), $this->notKept()));
    }

    protected function flagNoun(): string
    {
        return 'purchases';
    }
}
