<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Catalog\Model\Layer\Resolver;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The category page's row (catalog_category_view): the tags it asks with,
 * the products the listing shows on this page, and whether it prints at all.
 * One instance a request, shared by the row's block and the page's script,
 * so the category tree is asked once a page, not once each.
 */
class CategoryPage
{
    /** Luma's and Hyvä's product listing on a category page. */
    public const LISTING = 'category.products.list';

    /** A listing page's products sent as the row's exclude: more than any store's page shows, under the API's 500. */
    public const MAX_LISTED = 100;

    /** @var list<string>|null */
    private ?array $tags = null;

    /** @var array{ids: list<string>, more: bool}|null */
    private ?array $listing = null;

    public function __construct(
        private readonly Config $config,
        private readonly Resolver $layers,
        private readonly CollectionFactory $categories,
        private readonly StoreManagerInterface $stores,
    ) {
    }

    /**
     * Whether the module's row prints: the store turned it on, the category
     * lists products and holds more than one page of them (a smaller one is
     * all on screen already), and it has a name to ask with.
     */
    public function row(object $layout): bool
    {
        return $this->config->categoryRow() && $this->tags() !== [] && $this->listing($layout)['more'];
    }

    /**
     * The category's tag, then, for an anchor category (whose listing holds
     * its descendants' products), its active descendants', the nearest first
     * in the store's menu order, as many as a request takes. The catalog sync
     * tags a product with its own categories only, not their parents, so a
     * parent's page needs its children's; and it names them as the default
     * store view does, so a translated view's page asks with those names, not
     * its own. None for a store's root, which no product is tagged with, or a
     * page showing only its static block.
     *
     * @return list<string>
     */
    public function tags(): array
    {
        if ($this->tags !== null) {
            return $this->tags;
        }
        $this->tags = [];
        try {
            $category = $this->layers->get()->getCurrentCategory();
            if (!$category || (int) $category->getLevel() <= 1 || $category->getDisplayMode() === 'PAGE') {
                return $this->tags;
            }
            $own = (int) $category->getId();
            $anchor = (bool) $category->getIsAnchor();
            // One query for the category's own name and its descendants'.
            $found = $this->categories->create()
                ->setStoreId($this->stores->getDefaultStoreView()->getId())
                ->addAttributeToSelect(['name', 'is_active'])
                ->addAttributeToFilter($anchor
                    ? [['attribute' => 'entity_id', 'eq' => $own], ['attribute' => 'path', 'like' => $category->getPath() . '/%']]
                    : [['attribute' => 'entity_id', 'eq' => $own]])
                // The category's level is the lowest: it comes first.
                ->setOrder('level', 'ASC')
                ->setOrder('position', 'ASC')
                // Names repeat across branches: room for some, not the whole tree.
                ->setPageSize(2 * Catalog::MAX_TAGS + 1);
            $name = (string) $category->getName();
            $children = [];
            foreach ($found as $each) {
                if ((int) $each->getId() === $own) {
                    $name = (string) $each->getName();
                } elseif ($each->getIsActive()) {
                    $children[] = (string) $each->getName();
                }
            }
            $tags = [];
            foreach ([$name, ...$children] as $each) {
                $tags[Catalog::tag($each)] = true;
            }
            unset($tags['']);
            // array_keys gives a tag of digits ("2024") back as an int.
            $this->tags = array_map('strval', array_slice(array_keys($tags), 0, Catalog::MAX_TAGS));
        } catch (\Throwable) {
            $this->tags = [];
        }
        return $this->tags;
    }

    /**
     * The products the listing shows on this page, as the catalog sync names
     * them (a configurable product as itself), and whether more pages
     * follow. Read from the listing's own collection once the listing has
     * paged and loaded it (its toolbar does so as it renders): no query of
     * its own beyond the count the pager makes anyway. Nothing when the theme
     * has no such listing, or before the listing rendered: iterating the
     * collection then would load the whole category, and the listing would
     * reuse it and show every product on one page. That answer is not kept,
     * so the script, which renders after the listing, still reads it.
     *
     * @return array{ids: list<string>, more: bool}
     */
    public function listing(object $layout): array
    {
        if ($this->listing !== null) {
            return $this->listing;
        }
        $none = ['ids' => [], 'more' => false];
        try {
            $block = $layout->getBlock(self::LISTING);
            if (!$block || !method_exists($block, 'getLoadedProductCollection')) {
                return $this->listing = $none;
            }
            $products = $block->getLoadedProductCollection();
            if (!$products->isLoaded()) {
                return $none;
            }
            $ids = [];
            foreach ($products as $product) {
                $id = (string) $product->getId();
                if ($id !== '' && $id !== '0') {
                    $ids[$id] = true;
                }
            }
            $this->listing = ['ids' => array_map('strval', array_slice(array_keys($ids), 0, self::MAX_LISTED)), 'more' => (int) $products->getLastPageNumber() > 1];
        } catch (\Throwable) {
            $this->listing = $none;
        }
        return $this->listing;
    }
}
