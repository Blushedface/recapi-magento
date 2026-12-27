<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Image;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\App\Area;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Describes the default store view's products to recapi (PUT /v1/items):
 * name, link, picture and price (and the old one during a sale) as metadata,
 * so the row draws its cards without asking the store, category names as
 * tags, and active only while a shopper can find and buy the product, so
 * recapi never recommends a disabled or sold-out one.
 *
 * A saved product is sent once the response is out, and so is an ordered
 * one that can no longer be bought. Imports, mass updates and ERP stock
 * writes save no product one by one: a cron job every 15 minutes sends the
 * products whose salable state moved (Stock), and the nightly full sync
 * sends everything else they change.
 * A saved product's stock is read from its own stock item, not only from the
 * salable index: on a store whose indexers run "Update by Schedule" (new
 * stores' default) the index sees a new product only at the next cron run,
 * so it would go inactive until the nightly sync.
 */
class Catalog
{
    /** What the last sendAll() had recapi remove. */
    private int $removed = 0;

    /** The API's limits (docs/api.md). */
    public const METADATA_BYTES = 2048;
    public const TITLE_BYTES = 512;
    public const MAX_TAGS = 32;
    public const TAG_BYTES = 64;
    public const BATCH = 1000;
    /** The end-of-request send: one try, as orders, so a recapi outage costs the admin nothing. */
    public const TIMEOUT = 2.0;
    /** A batch of 1,000 complete items is at most ~5.5 MB: well within 30 s and the API's 8 MB. */
    public const SYNC_TIMEOUT = 30.0;
    private const PAGE = 500;
    /** The stock cron's products a run: a burst of stock changes (an import) spreads over the next runs. */
    public const STOCK_RUN = 500;
    // As the library encodes them: the bytes the API counts.
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /** @var array<string, array|null> product id => its item once deleted, null when saved */
    private array $queued = [];
    /** @var array<string, true> ordered products, sent if they can no longer be bought */
    private array $ordered = [];
    private bool $atShutdown = false;
    /** @var array<int, string>|null */
    private ?array $categoryNames = null;

    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly ProductRepositoryInterface $products,
        private readonly CollectionFactory $collections,
        private readonly CategoryCollectionFactory $categories,
        private readonly Visibility $visibility,
        private readonly Image $images,
        private readonly Emulation $emulation,
        private readonly LoggerInterface $logger,
        private readonly Stock $stock,
        private readonly Site $site,
    ) {
    }

    /**
     * Sends the product at the end of the request: by then the save's
     * transaction is committed and the admin form's stock is saved too. A
     * deleted product goes as inactive, named as it was.
     */
    public function queue(object $product, bool $deleted = false): void
    {
        $id = (string) $product->getId();
        if (preg_match('/^[1-9][0-9]{0,9}$/', $id) !== 1) {
            return;
        }
        $title = self::cut(self::text((string) $product->getName()), self::TITLE_BYTES);
        $this->queued[$id] = $deleted ? ['item_id' => $id, 'active' => false] + ($title === '' ? [] : ['title' => $title]) : null;
        $this->atShutdown();
    }

    /**
     * An ordered product, sent inactive at the end of the request if the
     * order took its last unit: an order saves no product, and without this
     * recapi would recommend it until the next cron run reads the index.
     */
    public function queueOrdered(string $id): void
    {
        if (preg_match('/^[1-9][0-9]{0,9}$/', $id) !== 1) {
            return;
        }
        $this->ordered[$id] = true;
        $this->atShutdown();
    }

    private function atShutdown(): void
    {
        if (!$this->atShutdown) {
            $this->atShutdown = true;
            register_shutdown_function(fn () => $this->sendQueued());
        }
    }

    /** The queued products, in one request: a failure is logged once, and the nightly sync sends them. */
    public function sendQueued(): void
    {
        $queued = $this->queued;
        $ordered = $this->ordered;
        $this->queued = [];
        $this->ordered = [];
        if ($queued === [] && $ordered === []) {
            return;
        }
        try {
            $store = $this->stores->getDefaultStoreView();
            $api = $this->config->apiUrl($store->getId());
            $key = $this->config->secretKey($store->getId());
            if ($api === '' || $key === '' || $this->site->paused()) {
                return;
            }
            // As the library's end-of-request send: the page goes out first.
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
            $states = [];
            $items = $this->inStore($store, function () use ($queued, $ordered, $store, &$states): array {
                $items = [];
                foreach ($queued + array_fill_keys(array_keys($ordered), null) as $id => $gone) {
                    if ($gone !== null) {
                        $items[] = $gone;
                        continue;
                    }
                    try {
                        $product = $this->products->getById($id, false, $store->getId(), true);
                        $saved = array_key_exists($id, $queued);
                        $salable = !$saved || $this->stocked($product, true);
                        if (isset($ordered[$id]) && $salable) {
                            try {
                                $salable = $this->stock->salable($product, $store);
                            } catch (\Throwable $error) {
                                // The stock cron reads it again.
                                $this->logger->error("recapi: product $id's stock unread: " . $error->getMessage());
                            }
                        }
                        if (!$saved && $salable) {
                            // Ordered, and some are left: nothing changed for recapi.
                            continue;
                        }
                        $items[] = $this->describe($product, $store, $salable);
                        $states[(string) $id] = $salable;
                    } catch (NoSuchEntityException) {
                        // Deleted later in the same request.
                    }
                }
                return $items;
            });
            if (count($items) === 1) {
                $this->call($api, $key, 'PUT', '/v1/items/' . rawurlencode($items[0]['item_id']), $items[0]);
            } else {
                foreach (array_chunk($items, self::BATCH) as $batch) {
                    $this->call($api, $key, 'POST', '/v1/items:batch', ['items' => $batch]);
                }
            }
            $this->remember($states);
        } catch (\Throwable $error) {
            $this->logger->error(sprintf('recapi: %d products not sent (the nightly sync sends them): %s', count($queued + $ordered), $error->getMessage()));
        }
    }

    /**
     * The products whose salable state moved since recapi last got them (an
     * order's last unit, an import, an ERP writing source items, a restock),
     * at most STOCK_RUN a run, the rest at the next one: the 15-minute cron
     * job. Each goes complete, as the API replaces it whole.
     *
     * A product the index reads as moved but MSI still reads as sent (an
     * order's reservation the index hasn't counted yet) waits for the index,
     * held out of the window (Stock::hold) so it never blocks the others.
     *
     * @return int how many products were sent
     */
    public function sendStockChanges(): int
    {
        $store = $this->stores->getDefaultStoreView();
        $api = $this->config->apiUrl($store->getId());
        $key = $this->config->secretKey($store->getId());
        if ($api === '' || $key === '' || $this->site->paused()) {
            return 0;
        }
        $changed = $this->stock->changed($store, self::STOCK_RUN);
        if ($changed === []) {
            return 0;
        }
        if (!class_exists(\Recapi\Client::class)) {
            // The PHP library, as recapi serves it (sdk/php/recapi.php).
            require_once dirname(__DIR__) . '/lib/recapi.php';
        }
        $client = new \Recapi\Client($key, $api, timeout: self::SYNC_TIMEOUT, logger: $this->logger);
        return $this->inStore($store, function () use ($client, $store, $changed): int {
            $items = [];
            $states = [];
            $held = [];
            $products = $this->collections->create()
                ->setStoreId($store->getId())
                ->addAttributeToSelect('*')
                ->addUrlRewrite()
                ->addIdFilter(array_map('intval', array_keys($changed)));
            foreach ($products as $product) {
                $id = (string) $product->getId();
                $indexed = $changed[$id] ?? null;
                if ($indexed === null) {
                    continue;
                }
                $salable = $this->stock->salable($product, $store, $indexed);
                if ($salable !== $indexed) {
                    $held[$id] = $indexed;
                    continue;
                }
                $items[] = $this->describe($product, $store, $salable);
                $states[$id] = $salable;
            }
            $this->hold($held);
            if ($items === []) {
                return 0;
            }
            try {
                $sent = $client->upsertItems($items);
            } catch (\Recapi\RejectedItemsError $error) {
                // The nightly sync logs them too: remembered, so that a
                // refused product isn't sent again every 15 minutes.
                $sent = $error->upserted;
                foreach ($error->rejected as [$index, $why]) {
                    $this->logger->log('warning', sprintf('recapi: refused product %s: %s', $items[$index]['item_id'] ?? "#$index", $why));
                }
            }
            $this->remember($states);
            return $sent;
        });
    }

    /** What the index reads as moved but Magento's check doesn't, for the stock cron: a failure costs a full window. */
    private function hold(array $states): void
    {
        if ($states === []) {
            return;
        }
        try {
            $this->stock->hold($states);
        } catch (\Throwable $error) {
            $this->logger->error('recapi: held stock states not kept: ' . $error->getMessage());
        }
    }

    /** What was sent, for the stock cron: a failure here costs one more send, never the send itself. */
    private function remember(array $states): void
    {
        if ($states === []) {
            return;
        }
        try {
            $this->stock->remember($states);
        } catch (\Throwable $error) {
            $this->logger->error('recapi: stock states not kept: ' . $error->getMessage());
        }
    }

    /**
     * Every product of the catalog, 1,000 per request with the library's
     * retries: the CLI command and the nightly cron job.
     *
     * A refused batch (a 400, the quota) or product stops nothing: the next
     * ones may go through, each refused product is logged, and the exception
     * at the end names the refusal. An outage the retries didn't outlast
     * stops the sync.
     *
     * The batches are the pages of one sync, the last one marked: recapi
     * then removes the products no page named, deleted without the hook (an
     * import, SQL). removed() says how many. A full batch waits for the next
     * one, since only then is it known not to be the last.
     *
     * @return int how many products recapi stored
     */
    public function sendAll(): int
    {
        $this->removed = 0;
        $store = $this->stores->getDefaultStoreView();
        $api = $this->config->apiUrl($store->getId());
        $key = $this->config->secretKey($store->getId());
        if ($api === '' || $key === '') {
            throw new \RuntimeException('the API address or the secret key is not set for the default store view');
        }
        if ($this->site->paused()) {
            throw new \RuntimeException($this->site->sentence() . ' ' . Site::RESUME);
        }
        if (!class_exists(\Recapi\Client::class)) {
            // The PHP library, as recapi serves it (sdk/php/recapi.php).
            require_once dirname(__DIR__) . '/lib/recapi.php';
        }
        $refused = 0;
        $reason = '';
        $sent = $this->inStore($store, function () use ($api, $key, $store, &$refused, &$reason): int {
            $sent = 0;
            $batch = [];
            $states = [];
            $held = null;
            $last = 0;
            $mark = ['id' => bin2hex(random_bytes(8)), 'page' => 0, 'last' => false];
            // The default store view's zone (AP-1410): an invalid one is
            // ignored by recapi, never refused.
            $zone = $this->config->timeZone($store->getId());
            if (str_contains($zone, '/')) {
                $mark['time_zone'] = $zone;
            }
            $send = function (array $batch, array $states, bool $final) use ($api, $key, &$mark, &$sent, &$refused, &$reason): void {
                $mark['page']++;
                $mark['last'] = $final;
                try {
                    $reply = $this->syncPage($api, $key, ['items' => $batch, 'sync' => $mark]);
                    $sent += (int) ($reply['upserted'] ?? 0);
                    $this->removed += (int) ($reply['sync']['removed'] ?? 0);
                    // The others were stored.
                    foreach (is_array($reply['rejected'] ?? null) ? $reply['rejected'] : [] as $entry) {
                        $index = (int) ($entry['index'] ?? -1);
                        $refusal = sprintf('product %s: %s', $batch[$index]['item_id'] ?? "#$index", (string) ($entry['error'] ?? ''));
                        $this->logger->log('warning', "recapi: refused $refusal");
                        $refused++;
                        $reason = $reason === '' ? $refusal : $reason;
                        unset($states[$batch[$index]['item_id'] ?? '']);
                    }
                    $this->remember($states);
                } catch (\Recapi\RecapiError $error) {
                    if ($error->outage()) {
                        throw $error;
                    }
                    $refused += count($batch);
                    $reason = $reason === '' ? $error->getMessage() : $reason;
                }
            };
            do {
                // By id, not by page number: a product saved meanwhile
                // shifts no page.
                $page = $this->collections->create()
                    ->setStoreId($store->getId())
                    ->addAttributeToSelect('*')
                    ->addUrlRewrite()
                    ->addAttributeToFilter('entity_id', ['gt' => $last])
                    ->setOrder('entity_id', 'ASC')
                    ->setPageSize(self::PAGE);
                $read = 0;
                foreach ($page as $product) {
                    $read++;
                    $last = (int) $product->getId();
                    $salable = $this->stocked($product, false);
                    $batch[] = $this->describe($product, $store, $salable);
                    $states[(string) $last] = $salable;
                    if (count($batch) === self::BATCH) {
                        if ($held !== null) {
                            $send($held[0], $held[1], false);
                        }
                        [$held, $batch, $states] = [[$batch, $states], [], []];
                    }
                }
            } while ($read === self::PAGE);
            if ($held !== null) {
                $send($held[0], $held[1], $batch === []);
            }
            if ($batch !== []) {
                $send($batch, $states, true);
            }
            return $sent;
        });
        if ($refused > 0) {
            throw new \RuntimeException(sprintf('%d products refused, %d stored: %s', $refused, $sent, $reason));
        }
        return $sent;
    }

    /**
     * The complete item (the API replaces it whole): a field left out would
     * go back to its default. $saved: the product was just saved, so the
     * salable index may not know it yet.
     *
     * Its signature stays as it is: a store's generated Catalog\Proxy
     * overrides it, and a stale one with another signature is a fatal error
     * for every bin/magento command, setup:upgrade included.
     */
    public function item(object $product, object $store, bool $saved = false): array
    {
        return $this->describe($product, $store, $this->stocked($product, $saved));
    }

    /** The complete item, $salable saying whether a shopper can buy it. */
    private function describe(object $product, object $store, bool $salable): array
    {
        $id = (string) $product->getId();
        $name = self::text((string) $product->getName());
        $websites = array_map('intval', (array) $product->getWebsiteIds());
        $item = [
            'item_id' => $id,
            'active' => (int) $product->getStatus() === Status::STATUS_ENABLED
                && in_array((int) $product->getVisibility(), $this->visibility->getVisibleInCatalogIds(), true)
                && in_array((int) $store->getWebsiteId(), $websites, true)
                && $salable,
            'tags' => $this->tags($product, $store),
        ];
        if ($name !== '') {
            $item['title'] = self::cut($name, self::TITLE_BYTES);
        }
        // Else every product never viewed before the module came would
        // count as new on its first sync.
        $published = self::published((string) $product->getCreatedAt());
        if ($published !== null) {
            $item['published_at'] = $published;
        }
        $metadata = ['name' => $name, 'url' => self::web((string) $product->getProductUrl(false))];
        // A product type that can't price or picture itself (a bundle
        // missing its options, say) still goes, without them: one product
        // must not stop the nightly sync.
        try {
            $metadata['picture'] = self::web((string) $this->images->init($product, 'related_products_list')->getUrl());
        } catch (\Throwable) {
        }
        try {
            // The final price as the row shows it, taxes as the store
            // displays them, back in the base currency: the script shows it
            // only to visitors browsing in that one.
            $price = $product->getPriceInfo()->getPrice('final_price')->getAmount()->getValue();
            $rate = (float) $store->getCurrentCurrencyRate();
            if (is_numeric($price) && $rate > 0 && is_finite($price / $rate)) {
                $metadata['price'] = round($price / $rate, 2);
                // The API replaces the item whole: the first sync after a
                // sale ends (the nightly one, as no product is saved) drops it.
                $was = Cards::listPrice($product, (float) $price);
                if ($was !== null && round($was / $rate, 2) > $metadata['price']) {
                    $metadata['list_price'] = round($was / $rate, 2);
                }
            }
        } catch (\Throwable) {
        }
        $metadata = self::shrink(array_filter($metadata, static fn ($v) => $v !== ''));
        if ($metadata !== []) {
            $item['metadata'] = $metadata;
        }
        return $item;
    }

    /** As the salable index says, or by its own stock item when just saved: see inStock. */
    private function stocked(object $product, bool $saved): bool
    {
        return (bool) $product->isSalable() || ($saved && self::inStock($product));
    }

    /** Without Magento_CatalogInventory, products have no stock item. */
    public static function hasStockItem(object $product): bool
    {
        $extension = $product->getExtensionAttributes();
        return is_object($extension) && method_exists($extension, 'getStockItem') && is_object($extension->getStockItem());
    }

    /**
     * Whether the product's own stock item lets a shopper buy it, as Magento
     * decides when it saves the item: in stock and, for a product whose
     * quantity is counted, more than the minimum left or backorders allowed.
     * A composite product (configurable, bundle) counts no quantity of its
     * own: Magento keeps its stock status in line with its children's.
     *
     * Only ever turns a product on: the salable index still decides when it
     * says salable, as for a product stocked only in another MSI source,
     * which the stock item (the default source) doesn't see.
     */
    public static function inStock(object $product): bool
    {
        $extension = $product->getExtensionAttributes();
        // Without Magento_CatalogInventory, products have no stock item.
        $stock = is_object($extension) && method_exists($extension, 'getStockItem') ? $extension->getStockItem() : null;
        if (!is_object($stock) || !$stock->getIsInStock()) {
            return false;
        }
        return !$stock->getManageStock()
            || (int) $stock->getBackorders() !== 0
            || $product->isComposite()
            || (float) $stock->getQty() > (float) $stock->getMinQty();
    }

    /**
     * Metadata over the API's 2,048 bytes, shrunk rather than refused: the
     * picture goes first, then the name is cut; a card needs both its name
     * and its link, so a link too long for any name drops both.
     */
    public static function shrink(array $metadata): array
    {
        if (self::bytes($metadata) > self::METADATA_BYTES) {
            unset($metadata['picture']);
        }
        $over = self::bytes($metadata) - self::METADATA_BYTES;
        if ($over > 0 && isset($metadata['name'])) {
            // Cutting $over bytes always fits (an escape takes more than its
            // byte, as \"); the longest name that fits lies between.
            $name = $metadata['name'];
            [$fits, $fails] = [max(0, strlen($name) - $over), strlen($name)];
            while ($fits < $fails - 1) {
                $mid = intdiv($fits + $fails, 2);
                $metadata['name'] = self::cut($name, $mid);
                if (self::bytes($metadata) <= self::METADATA_BYTES) {
                    $fits = $mid;
                } else {
                    $fails = $mid;
                }
            }
            $metadata['name'] = self::cut($name, $fits);
            if ($metadata['name'] === '') {
                unset($metadata['name']);
            }
        }
        if (self::bytes($metadata) > self::METADATA_BYTES || !isset($metadata['name'])) {
            unset($metadata['name'], $metadata['url']);
        }
        return $metadata;
    }

    /**
     * A category name in the API's tag alphabet, [a-z0-9:_-] ("Rain Coats &
     * Jackets" → "rain-coats-jackets", "Été" → "ete"), as the dashboard's
     * Shopify import writes tags.
     */
    public static function tag(string $name): string
    {
        if (class_exists(\Normalizer::class)) {
            $name = (string) \Normalizer::normalize($name, \Normalizer::FORM_D);
        }
        $name = (string) preg_replace('/\p{Mn}+/u', '', $name);
        $tag = trim((string) preg_replace('/[^a-z0-9:_]+/', '-', strtolower($name)), '-');
        return rtrim(substr($tag, 0, self::TAG_BYTES), '-');
    }

    /** @return list<string> */
    private function tags(object $product, object $store): array
    {
        if ($this->categoryNames === null) {
            $this->categoryNames = [];
            // Level 0 is the tree's root, 1 a store's root ("Default Category").
            $categories = $this->categories->create()
                ->setStoreId($store->getId())
                ->addAttributeToSelect('name')
                ->addAttributeToFilter('level', ['gt' => 1]);
            foreach ($categories as $category) {
                $this->categoryNames[(int) $category->getId()] = (string) $category->getName();
            }
        }
        $tags = [];
        foreach ((array) $product->getCategoryIds() as $id) {
            $tag = self::tag($this->categoryNames[(int) $id] ?? '');
            if ($tag !== '') {
                $tags[$tag] = true;
            }
        }
        return array_slice(array_keys($tags), 0, self::MAX_TAGS);
    }

    /** Runs $work as a storefront page of $store would: its URLs, theme images and currency. */
    private function inStore(object $store, callable $work): mixed
    {
        $this->emulation->startEnvironmentEmulation($store->getId(), Area::AREA_FRONTEND, true);
        try {
            return $work();
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    /** How many products the last sendAll() had recapi remove: the shop no longer has them. */
    public function removed(): int
    {
        return $this->removed;
    }

    /**
     * POST /v1/items:batch with the library's retries and errors: an outage
     * or a 429 other than the quota is tried again, Retry-After first,
     * within 8 s a wait. The library's upsertItems sends no sync marks.
     *
     * @return array<string, mixed> the answer
     */
    private function syncPage(string $api, string $key, array $body): array
    {
        for ($attempt = 0; ; $attempt++) {
            $curl = curl_init($api . '/v1/items:batch');
            $retryAfter = null;
            curl_setopt_array($curl, [
                CURLOPT_CUSTOMREQUEST => 'POST',
                CURLOPT_POSTFIELDS => json_encode($body, self::JSON),
                CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Accept: application/json',
                    'User-Agent: recapi-magento/' . Config::VERSION, 'Expect:'],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT_MS => (int) (self::SYNC_TIMEOUT * 1000),
                CURLOPT_NOSIGNAL => true,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$retryAfter): int {
                    if (preg_match('/^retry-after:\s*(\d+)\s*$/i', $line, $m)) {
                        $retryAfter = (float) $m[1];
                    }
                    return strlen($line);
                },
            ]);
            $text = curl_exec($curl);
            if (!is_string($text)) {
                $error = new \Recapi\RecapiError(curl_errno($curl) === CURLE_OPERATION_TIMEDOUT ? 'timeout' : 'network',
                    curl_error($curl) ?: 'curl error ' . curl_errno($curl));
            } else {
                $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
                $reply = json_decode($text, true);
                if ($status >= 200 && $status < 300) {
                    return is_array($reply) ? $reply : [];
                }
                $answer = is_array($reply['error'] ?? null) ? $reply['error'] : [];
                $error = new \Recapi\RecapiError(is_string($answer['code'] ?? null) ? $answer['code'] : ($status >= 500 ? 'internal' : 'http_error'),
                    is_string($answer['message'] ?? null) && $answer['message'] !== '' ? $answer['message'] : 'HTTP ' . $status,
                    $status, $retryAfter, is_string($answer['docs_url'] ?? null) ? $answer['docs_url'] : null);
            }
            if ($attempt >= \Recapi\Client::RETRIES || !$error->retryable()) {
                throw $error;
            }
            usleep((int) (min(8.0, $error->retryAfter ?? 0.5 * 2 ** $attempt) * 1e6));
        }
    }

    /** One try: the nightly sync catches up whatever this misses. */
    private function call(string $api, string $key, string $method, string $path, array $body): void
    {
        $curl = curl_init($api . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_POSTFIELDS => json_encode($body, self::JSON),
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Accept: application/json',
                'User-Agent: recapi-magento/' . Config::VERSION, 'Expect:'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) (self::TIMEOUT * 1000),
            CURLOPT_NOSIGNAL => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ]);
        $text = curl_exec($curl);
        if (!is_string($text)) {
            throw new \RuntimeException(curl_error($curl) ?: 'curl error ' . curl_errno($curl));
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($status < 200 || $status >= 300) {
            $error = json_decode($text, true);
            throw new \RuntimeException(sprintf('HTTP %d %s', $status, is_string($error['error']['message'] ?? null) ? $error['error']['message'] : ''));
        }
    }

    /**
     * A creation date as the API's RFC 3339, or null when it is no real
     * date: an old import's 0000-00-00 would read as year -1, which the API
     * refuses along with the whole batch.
     */
    public static function published(string $created): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $created, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d H:i:s') !== $created || (int) $date->format('Y') < 1970) {
            return null;
        }
        return $date->format('Y-m-d\TH:i:s\Z');
    }

    private static function bytes(array $metadata): int
    {
        return strlen(json_encode($metadata, self::JSON));
    }

    /** Only http(s) links: anything else the script would refuse anyway. */
    private static function web(string $url): string
    {
        return preg_match('#^https?://[^\s]+$#i', $url) === 1 ? self::text($url) : '';
    }

    /** Valid UTF-8 without NUL (the API refuses both), trimmed. */
    private static function text(string $value): string
    {
        if (preg_match('//u', $value) !== 1) {
            $value = (string) json_decode(json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE));
        }
        return trim(str_replace("\0", '', $value));
    }

    /** At most $bytes bytes, never splitting a character. */
    private static function cut(string $value, int $bytes): string
    {
        if (strlen($value) <= $bytes) {
            return $value;
        }
        while ($bytes > 0 && (ord($value[$bytes]) & 0xC0) === 0x80) {
            $bytes--;
        }
        return rtrim(substr($value, 0, max(0, $bytes)));
    }
}
