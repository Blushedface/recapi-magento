<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\ObjectManagerInterface;

/**
 * Whether a product can be bought now, and the salable state recapi last
 * got for each product (table recapi_stock_state), so that a stock change
 * no product save reports (an order, an import, an ERP writing source items)
 * reaches recapi within the 15-minute cron run, not at the nightly sync.
 *
 * Multi-source inventory (MSI) is optional in Magento: its services are
 * looked up at run time, and a store without them goes by the legacy stock.
 */
class Stock
{
    public const TABLE = 'recapi_stock_state';
    /** MSI's default stock: its index is the legacy stock status table (inventory_stock_1 is a view of it). */
    private const DEFAULT_STOCK = 1;
    private const STOCK_BY_WEBSITE = 'Magento\InventorySalesApi\Model\StockByWebsiteIdResolverInterface';
    private const IS_SALABLE = 'Magento\InventorySalesApi\Api\IsProductSalableInterface';
    private const INDEX_TABLE = 'Magento\InventoryIndexer\Model\StockIndexTableNameResolverInterface';
    /** MSI's per-request store of reservation sums, new in 2.4.9 (none on 2.4.8): looked up only where it exists. */
    private const RESERVATIONS_CACHE = 'Magento\InventoryReservations\Model\GetReservationsQuantity\CacheStorage';

    /** @var array<int, \Closure|null> website id => MSI's check for its stock, null without MSI */
    private array $checks = [];

    public function __construct(
        private readonly ResourceConnection $resources,
        private readonly ObjectManagerInterface $objects,
    ) {
    }

    /**
     * Whether the product can be bought in the store's website now. With
     * MSI, a simple product's salable quantity counts the orders not shipped
     * yet (reservations), which the salable index learns only once Magento's
     * queue consumer has run: the order of the last unit leaves it salable
     * there. A composite product (configurable, bundle) has no quantity of
     * its own: its own salable state, the index's.
     *
     * $indexed: the index's state when the caller has read it; else the
     * product's own stock item, which an order's stock decrement updates at
     * once (the index follows only on save or at its schedule).
     */
    public function salable(object $product, object $store, ?bool $indexed = null): bool
    {
        if ($product->isComposite()) {
            return $indexed ?? (bool) $product->isSalable();
        }
        $check = $this->msi((int) $store->getWebsiteId());
        if ($check !== null) {
            return $check((string) $product->getSku());
        }
        return $indexed ?? (Catalog::hasStockItem($product) ? Catalog::inStock($product) : (bool) $product->isSalable());
    }

    /**
     * The products whose state in the website's salable index differs from
     * the one last sent, by id, at most $limit: product id => the index's
     * state. A product never sent is not here: the nightly sync sends it.
     * Nor is one held at this index state (hold()): 500 products sold out
     * by orders the index hasn't counted would otherwise fill the window
     * every run, and a real change behind them would never go.
     *
     * A hold ends once the index moves off the held state: the reservation
     * counted, the index agrees with what recapi has; a restock by MSI
     * sources then moves it back, and that change must go at the next run,
     * not wait for the nightly sync.
     *
     * One update and one query on the index's keys (product id, or SKU for
     * an MSI stock of its own), never a product load.
     *
     * @return array<string, bool>
     */
    public function changed(object $store, int $limit): array
    {
        [$table, $on, $column] = $this->index((int) $store->getWebsiteId());
        $db = $this->resources->getConnection();
        $indexed = "(COALESCE(i.$column, 0) > 0)";
        $state = $this->resources->getTableName(self::TABLE);
        $products = $this->resources->getTableName('catalog_product_entity');
        $db->query("UPDATE $state s JOIN $products e ON e.entity_id = s.product_id LEFT JOIN $table i ON $on"
            . " SET s.held = NULL WHERE s.held IS NOT NULL AND s.held <> $indexed");
        $select = $db->select()
            ->from(['s' => $state], ['product_id', 'indexed' => new Expression($indexed)])
            ->join(['e' => $products], 'e.entity_id = s.product_id', [])
            ->joinLeft(['i' => $table], $on, [])
            ->where("s.salable <> $indexed")
            ->where("s.held IS NULL OR s.held <> $indexed")
            ->order('s.product_id ASC')
            ->limit($limit);
        $changed = [];
        foreach ($db->fetchPairs($select) as $id => $state) {
            $changed[(string) $id] = (bool) $state;
        }
        return $changed;
    }

    /**
     * The salable states just sent, product id => state.
     *
     * @param array<string, bool> $states
     */
    public function remember(array $states): void
    {
        $rows = [];
        foreach ($states as $id => $salable) {
            $rows[] = ['product_id' => (int) $id, 'salable' => (int) $salable, 'held' => null];
        }
        $db = $this->resources->getConnection();
        foreach (array_chunk($rows, 1000) as $chunk) {
            $db->insertOnDuplicate($this->resources->getTableName(self::TABLE), $chunk, ['salable', 'held']);
        }
    }

    /**
     * The products changed() listed whose sent state Magento's own check
     * still gives, product id => the index's state then: left out of
     * changed() until the index moves off that state (or a send remembers
     * them). Once the reservations are counted the index agrees with what
     * recapi has; a cancelled order that frees the unit without moving the
     * index waits for the nightly sync.
     *
     * @param array<string, bool> $states
     */
    public function hold(array $states): void
    {
        $db = $this->resources->getConnection();
        $table = $this->resources->getTableName(self::TABLE);
        foreach ([true, false] as $indexed) {
            $ids = array_map('intval', array_keys(array_filter($states, static fn (bool $s): bool => $s === $indexed)));
            foreach (array_chunk($ids, 1000) as $chunk) {
                $db->update($table, ['held' => (int) $indexed], ['product_id IN (?)' => $chunk]);
            }
        }
    }

    /** MSI's salable check for the website's stock, or null without MSI (its modules disabled or removed). */
    protected function msi(int $website): ?\Closure
    {
        if (!array_key_exists($website, $this->checks)) {
            $this->checks[$website] = null;
            try {
                $stock = (int) $this->objects->get(self::STOCK_BY_WEBSITE)->execute($website)->getStockId();
                $salable = $this->objects->get(self::IS_SALABLE);
                $cache = $this->reservationsCache();
                $this->checks[$website] = static function (string $sku) use ($salable, $stock, $cache): bool {
                    // On 2.4.9 an order's REST or storefront request keeps the
                    // reservations it read before placing the order: the last
                    // unit's reservation is in the database, not in that copy,
                    // and the check would still say salable.
                    $cache?->delete($sku);
                    return $salable->execute($sku, $stock);
                };
            } catch (\Throwable) {
            }
        }
        return $this->checks[$website];
    }

    /**
     * The request's store of reservation sums where Magento has one, else
     * null: a failure here must not cost the MSI check itself.
     */
    private function reservationsCache(): ?object
    {
        try {
            if (class_exists(self::RESERVATIONS_CACHE)) {
                $cache = $this->objects->get(self::RESERVATIONS_CACHE);
                return method_exists($cache, 'delete') ? $cache : null;
            }
        } catch (\Throwable) {
        }
        return null;
    }

    /**
     * The website's salable index: its table, its join on the product (e)
     * and its salable column. The legacy stock status table without MSI and
     * for MSI's default stock; MSI's own index table for another stock.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private function index(int $website): array
    {
        try {
            $stock = (int) $this->objects->get(self::STOCK_BY_WEBSITE)->execute($website)->getStockId();
            if ($stock !== self::DEFAULT_STOCK) {
                return [(string) $this->objects->get(self::INDEX_TABLE)->execute($stock), 'i.sku = e.sku', 'is_salable'];
            }
        } catch (\Throwable) {
        }
        return [$this->resources->getTableName('cataloginventory_stock_status'),
            'i.product_id = e.entity_id AND i.website_id = 0 AND i.stock_id = ' . self::DEFAULT_STOCK, 'stock_status'];
    }
}
