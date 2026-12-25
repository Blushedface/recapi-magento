<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Observer;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Config;
use Recapi\Recommendations\Model\Site;

/**
 * Sends a product the shopper adds to their wishlist to recapi, from the
 * server: Luma and Hyvä post the add as a form, to a page whose script the
 * storefront never sees, and Magento fires the event once per add.
 *
 * Only a signed-in customer has a wishlist, so the add goes under their
 * account (recapi erases it with them) and the visitor id the storefront's
 * script keeps in the "recapi" cookie, which it writes only with the
 * visitor's consent: no cookie, nothing sent, as the script sends nothing
 * about a visitor before their consent. A browser asking not to be tracked
 * and a staging copy send nothing either, as for an order.
 *
 * Level 4, one under a cart: a saved product is a strong interest, not a
 * sale, so the dashboard's conversions (5 and up by default) leave it out.
 */
class WishlistAdded implements ObserverInterface
{
    /** On the documented scale (docs/api.md); a number, as a library installed before the name knows none. */
    public const LEVEL = 4;

    public function __construct(
        private readonly Config $config,
        private readonly CookieManagerInterface $cookies,
        private readonly LoggerInterface $logger,
        private readonly RequestInterface $request,
        private readonly Site $site,
    ) {
    }

    public function execute(Observer $observer): void
    {
        // A wishlist add recapi misses is better than one that fails.
        try {
            $this->send($observer->getEvent()->getData('wishlist'), $observer->getEvent()->getData('product'));
        } catch (\Throwable $error) {
            $this->logger->error('recapi: wishlist add not sent: ' . $error->getMessage());
        }
    }

    private function send(?object $wishlist, ?object $product): void
    {
        if ($wishlist === null || $product === null) {
            return;
        }
        $store = $wishlist->getStore()?->getId();
        $api = $this->config->apiUrl($store);
        $key = $this->config->secretKey($store);
        if ($api === '' || $key === '' || $this->site->paused()) {
            return;
        }
        if (!class_exists(\Recapi\Client::class)) {
            // The PHP library, as recapi serves it (sdk/php/recapi.php).
            require_once dirname(__DIR__) . '/lib/recapi.php';
        }
        $cookie = json_decode((string) $this->cookies->getCookie(OrderPlaced::COOKIE), true);
        $anon = is_array($cookie) ? $cookie['anon'] ?? null : null;
        $item = (string) $product->getId();
        $customer = $wishlist->getCustomerId();
        if (!\Recapi\History::isId($anon) || !$customer || !\Recapi\History::isId($item) || $this->doNotTrack()) {
            return;
        }
        $rec = is_array($cookie['recs'] ?? null) ? $cookie['recs'][$item] ?? null : null;
        // The library sends once the response is out (Client::flushAtShutdown).
        $client = $this->cookies->getCookie(OrderPlaced::OWN_COOKIE) === '1' && OrderPlaced::marks()
            ? new \Recapi\Client($key, $api, logger: $this->logger, own: true)
            : new \Recapi\Client($key, $api, logger: $this->logger);
        $client->track($item, self::LEVEL, (string) $customer, $anon, \Recapi\History::isId($rec) ? $rec : null);
    }

    /** `DNT: 1` or `Sec-GPC: 1`, as for an order (OrderPlaced::doNotTrack). */
    private function doNotTrack(): bool
    {
        foreach (['DNT', 'Sec-GPC'] as $header) {
            $value = $this->request->getHeader($header);
            if (is_string($value) && trim($value) === '1') {
                return true;
            }
        }
        return false;
    }
}
