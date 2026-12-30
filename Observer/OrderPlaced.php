<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Observer;

use Magento\Framework\App\Area;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\State;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Catalog;
use Recapi\Recommendations\Model\Config;
use Recapi\Recommendations\Model\Erasures;
use Recapi\Recommendations\Model\Purchases;
use Recapi\Recommendations\Model\Refunds;
use Recapi\Recommendations\Model\Site;

/**
 * Sends an order's products to recapi as purchases, from the server: a buyer
 * who blocks scripts or never comes back from the payment page still counts,
 * and each order counts once (Magento fires the event once per order).
 *
 * The storefront's script keeps the visitor's recapi ids in the "recapi"
 * cookie, only with their consent: the purchases then join the views and
 * add-to-carts of the same visitor, and carry the recommendation that brought
 * each product, so the dashboard credits it.
 *
 * A buyer whose browser asks not to be tracked (Do Not Track or Global
 * Privacy Control) is not followed here either: the storefront's script
 * sends nothing about them, and their order sends no purchase.
 *
 * An order from the store's own browser (its admin opened in it, or the
 * quick start's link: the "recapi_own" cookie) is marked `own`: a staff
 * member's test order, left out of the dashboard's numbers.
 *
 * The purchases go once the response is out, in one try of at most 2 s, and
 * wait for the cron job when recapi can't take them (Purchases).
 *
 * Each ordered product that can no longer be bought goes to recapi
 * inactive once the response is out (Catalog::queueOrdered): an order saves
 * no product, so no save would report it.
 *
 * Before a guest's order is saved (BEFORE), the device id its purchases go
 * under is kept on it, in the library's own form only (Erasures): deleting
 * the customer later erases that device's browsing too. Every order whose
 * purchases go keeps the time, and whether each line went under its own id:
 * its refunds name them so (Refunds).
 */
class OrderPlaced implements ObserverInterface
{
    public const COOKIE = 'recapi';

    /** The script's copy of the shop's own mark (the admin or the quick start's link set it). */
    public const OWN_COOKIE = 'recapi_own';

    /** A purchase on the documented scale (docs/api.md). */
    private const PURCHASE = 10;

    public function __construct(
        private readonly Config $config,
        private readonly CookieManagerInterface $cookies,
        private readonly State $state,
        private readonly LoggerInterface $logger,
        private readonly RequestInterface $request,
        private readonly Catalog $catalog,
        private readonly Site $site,
        private readonly Purchases $purchases,
    ) {
    }

    /** The event before the order is saved, where it can still take the device id. */
    public const BEFORE = 'sales_model_service_quote_submit_before';

    public function execute(Observer $observer): void
    {
        $order = $observer->getEvent()->getOrder();
        if ($observer->getEvent()->getName() === self::BEFORE) {
            try {
                $this->keepDevice($order);
            } catch (\Throwable $error) {
                $this->logger->error('recapi: device id not kept on the order: ' . $error->getMessage());
            }
            return;
        }
        // A purchase recapi misses is better than a checkout that fails.
        try {
            $this->send($order);
        } catch (\Throwable $error) {
            $this->logger->error('recapi: order not sent: ' . $error->getMessage());
        }
        // Whoever bought: a product's stock says nothing of its buyer, so a
        // browser asking not to be tracked changes nothing here.
        try {
            foreach ($order->getAllVisibleItems() as $line) {
                $this->catalog->queueOrdered((string) $line->getProductId());
            }
        } catch (\Throwable $error) {
            $this->logger->error('recapi: ordered products not checked: ' . $error->getMessage());
        }
    }

    private function send(object $order): void
    {
        $store = $order->getStoreId();
        $api = $this->config->apiUrl($store);
        $key = $this->config->secretKey($store);
        // A staging copy's test orders are not the live shop's sales.
        if ($api === '' || $key === '' || $this->doNotTrack() || $this->site->paused()) {
            return;
        }
        if (!class_exists(\Recapi\History::class)) {
            // The PHP library, as recapi serves it (sdk/php/recapi.php).
            require_once dirname(__DIR__) . '/lib/recapi.php';
        }
        $visitor = $this->visitor();
        $customer = $order->getCustomerId();
        $user = $customer ? (string) $customer : null;
        // A guest without the cookie still buys these products together:
        // one id per order keeps the basket a basket for training, and names
        // nobody.
        $anon = $visitor['anon'] ?? ($user === null ? 'magento-order-' . $order->getIncrementId() : null);
        // Built here, not by the library's track(): what waits after a failed
        // try must be the very event the try sent, whichever library Composer
        // installed.
        $own = $this->own();
        $at = Purchases::time(microtime(true));
        $currency = (string) $order->getOrderCurrencyCode();
        $ids = self::lineIds($order);
        $events = [];
        foreach ($order->getAllVisibleItems() as $k => $line) {
            $item = (string) $line->getProductId();
            if (\Recapi\History::isId($item)) {
                [$value, $paidIn] = self::paid($line, $currency);
                $events[] = array_filter([
                    'item_id' => $item,
                    'level' => self::PURCHASE,
                    'user_id' => $user,
                    'anon_id' => $anon,
                    'recommendation_id' => $visitor['recs'][$item] ?? null,
                    'value' => $value,
                    'currency' => $paidIn,
                    'timestamp' => $at,
                    'event_id' => $ids[$k] ?? 'magento-' . bin2hex(random_bytes(16)),
                    'own' => $own ?: null,
                ], static fn ($field): bool => $field !== null);
            }
        }
        $this->purchases->placed($store, $events);
        if ($ids !== null) {
            $this->keepLineIds($order);
        }
    }

    /**
     * The id each line is sent under, by its key in the order: two sizes of
     * one product share the product's id, and only this tells a refund
     * which came back. Null, and the lines go under random ids, when a line
     * has no id yet.
     *
     * @return ?array<int|string, string>
     */
    private static function lineIds(object $order): ?array
    {
        $ids = [];
        foreach ($order->getAllVisibleItems() as $k => $line) {
            $id = Refunds::lineId($line);
            if ($id === null) {
                return null;
            }
            $ids[$k] = $id;
        }
        return $ids;
    }

    /**
     * Written here, not with the time before the order is saved: the lines
     * have no id until then, and a refund naming one never sent would not
     * count. An order whose mark is not kept is refunded by its time.
     */
    private function keepLineIds(object $order): void
    {
        try {
            $order->setData(Refunds::LINE_IDS, 1);
            $order->getResource()->saveAttribute($order, Refunds::LINE_IDS);
        } catch (\Throwable $error) {
            $this->logger->error('recapi: line ids not kept on the order: ' . $error->getMessage());
        }
    }

    /**
     * An order whose purchases go is stamped with the time (Refunds names
     * them by it). A guest's order goes under the cookie's device id: kept
     * only in the library's form, as the cookie is the visitor's to write. A
     * customer's goes under their account, which recapi erases with its
     * devices.
     */
    private function keepDevice(object $order): void
    {
        $store = $order->getStoreId();
        if ($this->config->apiUrl($store) === '' || $this->config->secretKey($store) === ''
            || $this->doNotTrack() || $this->site->paused()) {
            return;
        }
        $order->setData(Refunds::SENT_AT, gmdate('Y-m-d H:i:s'));
        if ($order->getCustomerId()) {
            return;
        }
        if (!class_exists(\Recapi\History::class)) {
            require_once dirname(__DIR__) . '/lib/recapi.php';
        }
        $anon = $this->visitor()['anon'] ?? null;
        // As the purchase is sent: recapi matches an erased id to the letter.
        if (Erasures::isDevice($anon)) {
            $order->setData('recapi_device', $anon);
        }
    }

    /**
     * What the line paid, in the currency the buyer paid in: its row total
     * (without tax: Magento keeps it apart) less its discount. Shipping is
     * the order's, never a line's. [null, null] where Magento gives no
     * number: the library refuses a bad amount, and the purchase must still
     * go.
     *
     * @return array{0: ?float, 1: ?string}
     */
    private static function paid(object $line, string $currency): array
    {
        $row = $line->getRowTotal();
        if (!is_numeric($row) || !preg_match('/^[A-Za-z]{3}$/', $currency)) {
            return [null, null];
        }
        $discount = $line->getDiscountAmount();
        $value = (float) $row - (is_numeric($discount) ? (float) $discount : 0.0);
        return is_finite($value) && $value >= 0 ? [round($value, 4), strtoupper($currency)] : [null, null];
    }

    /**
     * The cookie's ids, those that pass for ids: a visitor can write anything
     * in it. An order placed from the admin is not the admin's visit.
     *
     * @return array{anon?: string, recs: array<string, string>}
     */
    private function visitor(): array
    {
        if (!$this->fromVisitor()) {
            return ['recs' => []];
        }
        $cookie = json_decode((string) $this->cookies->getCookie(self::COOKIE), true);
        $visitor = ['recs' => []];
        if (is_array($cookie) && \Recapi\History::isId($cookie['anon'] ?? null)) {
            $visitor['anon'] = $cookie['anon'];
        }
        foreach (is_array($cookie['recs'] ?? null) ? $cookie['recs'] : [] as $item => $rec) {
            if (\Recapi\History::isId((string) $item) && \Recapi\History::isId($rec)) {
                $visitor['recs'][(string) $item] = $rec;
            }
        }
        return $visitor;
    }

    /** The buyer's browser carries the store's own mark; an admin's order has no buyer's browser. */
    private function own(): bool
    {
        return $this->fromVisitor() && $this->cookies->getCookie(self::OWN_COOKIE) === '1';
    }

    /** Whether the library takes `own` (one installed by Composer before 0.4.15 doesn't). */
    public static function marks(): bool
    {
        foreach ((new \ReflectionMethod(\Recapi\Client::class, '__construct'))->getParameters() as $parameter) {
            if ($parameter->getName() === 'own') {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the browser placing the order sends `DNT: 1` or `Sec-GPC: 1`,
     * the signals the JS library reads as navigator.doNotTrack and
     * globalPrivacyControl. Luma's checkout places the order from that
     * browser (REST API), a headless one through GraphQL: the request
     * Magento serves is the visitor's. An admin's browser speaks for the
     * admin, not for the customer they order for.
     */
    private function doNotTrack(): bool
    {
        if (!$this->fromVisitor()) {
            return false;
        }
        foreach (['DNT', 'Sec-GPC'] as $header) {
            $value = $this->request->getHeader($header);
            if (is_string($value) && trim($value) === '1') {
                return true;
            }
        }
        return false;
    }

    /** An order placed in the admin, or by a script (no area), had no visitor. */
    private function fromVisitor(): bool
    {
        try {
            return $this->state->getAreaCode() !== Area::AREA_ADMINHTML;
        } catch (\Throwable) {
            return false;
        }
    }
}
