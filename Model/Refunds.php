<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * A credit memo or a cancelled order takes its purchases back at recapi
 * (POST /v1/refunds), with nothing to set up: Home's orders and a test's
 * sales then match the store's own admin.
 *
 * A cancelled order gives back what Magento cancelled: every line whole,
 * unless part of it was invoiced (then its cancelled share). A credit memo gives back
 * whole a line it refunds in full, and each other line it names by the
 * amount refunded (row total less discount, as the purchase was sent), so a
 * partial refund lowers the sales and never drops an order. A memo that
 * refunds no line, only an adjustment, goes as that amount on the order's
 * largest line.
 *
 * The purchase is named as it was sent:
 * - an order whose lines went under their own ids (it keeps
 *   `recapi_line_ids`, OrderPlaced): by the line's id alone, so one of two
 *   sizes of a product can come back;
 * - another order the module sent (it keeps `recapi_sent_at`, OrderPlaced): by
 *   its visitor (the customer, the guest's device kept on it, or
 *   `magento-order-<increment id>`), product and that stamp, never the
 *   order's payment date: an order paid by bank transfer days later was
 *   counted the day it was placed. Two sizes of a product share that name,
 *   and recapi takes both back;
 * - an older one, from before the stamp: a customer's by their id and the
 *   order's creation time (the observer sent it then, and the past-orders
 *   command too), a guest's by the device it kept, else by the past-orders
 *   command's id for the line (`magento-line-<line id>`).
 *
 * Refunds wait in the module's waiting list (Waiting) for the order's recapi
 * shop: an outage, a 429 or a revoked key never loses one. While the order's
 * own purchases wait (Purchases), its refund waits behind them: recapi drops
 * a refund that finds no purchase. A refund naming a
 * purchase recapi never stored is logged once, as recapi answers it.
 */
class Refunds extends Waiting
{
    public const FLAG = 'recapi_refunds';
    /**
     * A refund kept is its JSON inside the flag's JSON, about 200 bytes with
     * its escapes (a device id, a value and currency): 30,000 is about
     * 6 MB (measured), well under the flag's 16 and MariaDB's default
     * packet. A revoked key keeps them waiting with no end: 100,000 would
     * pass 16 MB and lose every one.
     */
    public const KEPT = 30000;
    /** The order's column OrderPlaced stamps when it sends the order's purchases. */
    public const SENT_AT = 'recapi_sent_at';
    /** The order's column OrderPlaced sets once its lines were sent under lineId(). */
    public const LINE_IDS = 'recapi_line_ids';

    public function __construct(
        StoreManagerInterface $stores,
        Config $config,
        Site $site,
        FlagManager $flags,
        LockManagerInterface $locks,
        LoggerInterface $logger,
        private readonly Purchases $purchases,
    ) {
        parent::__construct($stores, $config, $site, $flags, $locks, $logger);
    }

    /**
     * Not the refunds of an order that waits: the cron job alone sends the
     * order, as an admin may be waiting on this request (Apache's mod_php).
     */
    protected function due(string $store, array $entries): array
    {
        $held = $this->purchases->held($store);
        if ($held === []) {
            return $entries;
        }
        return array_values(array_filter($entries, static function (string $entry) use ($held): bool {
            $refund = json_decode($entry, true);
            return !is_array($refund) || !isset($held[Purchases::name($refund)]);
        }));
    }

    /**
     * order_cancel_after: what Magento cancelled of each line. A partly
     * invoiced order keeps what was paid: a line invoiced in full is not
     * given back, one in part by its cancelled share.
     */
    public function cancelled(object $order, ?int $now = null): void
    {
        $at = self::time($now ?? time());
        $currency = strtoupper((string) $order->getOrderCurrencyCode());
        $refunds = [];
        foreach ($order->getAllVisibleItems() as $line) {
            $refund = $this->purchase($order, $line);
            $cancelled = (float) $line->getQtyCanceled();
            $ordered = (float) $line->getQtyOrdered();
            if ($refund === null || $cancelled <= 0) {
                continue;
            }
            if ($cancelled >= $ordered) {
                $refunds[] = $refund + ['timestamp' => $at];
                continue;
            }
            $paid = self::amount($line->getRowTotal(), $line->getDiscountAmount());
            if ($paid !== null && $paid > 0 && preg_match('/^[A-Z]{3}$/', $currency)) {
                $refunds[] = $refund + ['value' => round($paid * $cancelled / $ordered, 4), 'currency' => $currency, 'timestamp' => $at];
            }
        }
        $this->keepFor($order, $refunds);
    }

    /** A credit memo saved: what it gives back, line by line. */
    public function refunded(object $memo, ?int $now = null): void
    {
        // A memo Magento cancelled (an online refund the gateway refused) gave nothing back.
        if ((int) $memo->getState() === 3) {
            return;
        }
        $order = $memo->getOrder();
        $currency = strtoupper((string) $order->getOrderCurrencyCode());
        // The memo's own time, the same on each save: a resend is the same refund.
        $at = self::time(self::utc($memo->getCreatedAt()) ?? $now ?? time());
        $refunds = [];
        foreach ($memo->getAllItems() as $item) {
            $line = $item->getOrderItem();
            $qty = (float) $item->getQty();
            // A configurable product's child line: its parent's line is the purchase.
            if (!is_object($line) || $line->getParentItemId() || $qty <= 0) {
                continue;
            }
            $refund = $this->purchase($order, $line);
            if ($refund === null) {
                continue;
            }
            if ($qty >= (float) $line->getQtyOrdered()) {
                $refunds[] = $refund + ['timestamp' => $at];
                continue;
            }
            $value = self::amount($item->getRowTotal(), $item->getDiscountAmount());
            if ($value !== null && $value > 0 && preg_match('/^[A-Z]{3}$/', $currency)) {
                $refunds[] = $refund + ['value' => $value, 'currency' => $currency, 'timestamp' => $at];
            }
        }
        $adjustment = self::amount($memo->getAdjustmentPositive(), $memo->getAdjustmentNegative());
        if ($refunds === [] && $adjustment !== null && $adjustment > 0 && preg_match('/^[A-Z]{3}$/', $currency)) {
            // The largest line: the amount is least likely to cover a whole line and drop the order.
            $largest = null;
            $paid = -1.0;
            foreach ($order->getAllVisibleItems() as $line) {
                $value = self::amount($line->getRowTotal(), $line->getDiscountAmount()) ?? 0.0;
                if ($value > $paid && $this->purchase($order, $line) !== null) {
                    [$largest, $paid] = [$line, $value];
                }
            }
            if ($largest !== null) {
                $refunds[] = $this->purchase($order, $largest) + ['value' => $adjustment, 'currency' => $currency, 'timestamp' => $at];
            }
        }
        $this->keepFor($order, $refunds);
    }

    /**
     * How the refund names the line's purchase, or null for a line the
     * module never sends (no product id).
     */
    private function purchase(object $order, object $line): ?array
    {
        $item = (string) $line->getProductId();
        if (preg_match('/^[1-9][0-9]*$/D', $item) !== 1) {
            return null;
        }
        if ($order->getData(self::LINE_IDS)) {
            return ['event_id' => self::lineId($line)];
        }
        $customer = (string) $order->getCustomerId();
        $device = $order->getData('recapi_device');
        $visitor = $customer !== '' && $customer !== '0' ? ['user_id' => $customer]
            : (Erasures::isDevice($device) ? ['anon_id' => $device] : null);
        $sent = self::utc($order->getData(self::SENT_AT));
        if ($sent !== null) {
            return ($visitor ?? ['anon_id' => 'magento-order-' . $order->getIncrementId()]) + ['item_id' => $item, 'purchased_at' => self::time($sent)];
        }
        $created = self::utc($order->getCreatedAt());
        if ($visitor !== null && $created !== null) {
            return $visitor + ['item_id' => $item, 'purchased_at' => self::time($created)];
        }
        return ['event_id' => self::lineId($line)];
    }

    /**
     * The event id a line's purchase goes under, the past-orders command's
     * too (Orders); null for a line not saved yet.
     */
    public static function lineId(object $line): ?string
    {
        $id = (string) $line->getItemId();
        return $id === '' ? null : 'magento-line-' . $id;
    }

    /** @param list<array<string, mixed>> $refunds */
    private function keepFor(object $order, array $refunds): void
    {
        if ($refunds === []) {
            return;
        }
        if ($this->site->paused()) {
            $this->logger->info('recapi: order ' . $order->getIncrementId() . "'s refund not sent: this store is paused as a copy");
            return;
        }
        $shop = $this->shopOf($order->getStoreId());
        if ($shop !== null) {
            $this->add([$shop => array_map(static fn (array $refund): string => json_encode($refund, self::JSON), $refunds)]);
        }
    }

    protected function answered(array $entries, array $reply): void
    {
        foreach (is_array($reply['rejected'] ?? null) ? $reply['rejected'] : [] as $rejected) {
            $refund = $entries[(int) ($rejected['index'] ?? -1)] ?? null;
            if ($refund !== null) {
                $this->logger->warning(sprintf('recapi: refund not counted (%s): %s', (string) ($rejected['error'] ?? ''), $refund));
            }
        }
    }

    protected function path(): string
    {
        return '/v1/refunds';
    }

    protected function body(array $entries): array
    {
        return ['refunds' => array_map(static fn (string $refund): mixed => json_decode($refund, true), $entries)];
    }

    protected function noun(): string
    {
        return 'refunds not sent';
    }

    protected function notKept(): string
    {
        return 'refunds not kept';
    }

    protected function flagNoun(): string
    {
        return 'refunds';
    }

    /** A paid amount less what was taken off it, as the purchase was sent; null without a number. */
    private static function amount(mixed $amount, mixed $less): ?float
    {
        if (!is_numeric($amount)) {
            return null;
        }
        $value = round((float) $amount - (is_numeric($less) ? (float) $less : 0.0), 4);
        return is_finite($value) ? $value : null;
    }

    /** Magento's database time (UTC, "Y-m-d H:i:s") as a unix time, null when none. */
    private static function utc(mixed $value): ?int
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }
        $time = strtotime($value . ' UTC');
        return $time === false ? null : $time;
    }

    private static function time(int $unix): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', $unix);
    }
}
