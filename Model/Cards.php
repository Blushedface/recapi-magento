<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Helper\Image;
use Magento\Catalog\Model\Config as CatalogConfig;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Product\CollectionFactory;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Pricing\PriceCurrencyInterface;

/**
 * Product cards (name, link, picture, price in the visitor's currency, the
 * old one during a sale) for
 * the recommendation row: the products recapi recommends that carry no
 * metadata, and the store's own suggestions when recapi has none.
 */
class Cards
{
    public function __construct(
        private readonly CollectionFactory $collections,
        private readonly CatalogConfig $catalogConfig,
        private readonly Visibility $visibility,
        private readonly Image $images,
        private readonly PriceCurrencyInterface $priceCurrency,
        private readonly ProductRepositoryInterface $products,
    ) {
    }

    /**
     * The cards of those products a shopper can find and buy in this store
     * view, in the order asked: recapi learns products from events and
     * doesn't know which ones were disabled or sold out.
     *
     * @param int[] $ids
     * @return list<array{id: string, name: string, url: string, picture: string, price: string, list_price?: string}>
     */
    public function forIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn ($id) => $id > 0)));
        if ($ids === []) {
            return [];
        }
        $found = $this->load($this->collection()->addIdFilter($ids));
        return array_values(array_filter(array_map(static fn ($id) => $found[$id] ?? null, $ids)));
    }

    /**
     * The row while recapi has nothing to show (keys not set yet, recapi
     * unreachable): the product's related products and up-sells, the
     * merchant's own picks, then other products of its categories. The
     * full-page cache keeps these with the page, the same for every visitor.
     *
     * @return list<array{id: string, name: string, url: string, picture: string, price: string, list_price?: string}>
     */
    public function fallback(int $productId, int $count): array
    {
        try {
            $product = $this->products->getById($productId);
        } catch (NoSuchEntityException) {
            return [];
        }
        $picks = array_map('intval', array_merge($product->getRelatedProductIds(), $product->getUpSellProductIds()));
        $cards = $this->forIds(array_diff($picks, [$productId]));
        $categories = array_map('intval', $product->getCategoryIds());
        if (count($cards) < $count && $categories !== []) {
            $seen = array_merge([$productId], array_map(static fn ($card) => (int) $card['id'], $cards));
            $more = $this->collection()
                ->addCategoriesFilter(['in' => $categories])
                ->addIdFilter($seen, true)
                ->setPageSize(2 * $count);
            $cards = array_merge($cards, array_values($this->load($more)));
        }
        return array_slice($cards, 0, $count);
    }

    /** Whether Magento's own page says it can't be bought; a product on back-order can. */
    public function soldOut(int $productId): bool
    {
        try {
            return !$this->products->getById($productId)->isSalable();
        } catch (NoSuchEntityException) {
            return false;
        }
    }

    private function collection(): object
    {
        // As Magento's own product lists select them.
        return $this->collections->create()
            ->addAttributeToSelect($this->catalogConfig->getProductAttributes())
            ->addMinimalPrice()
            ->addFinalPrice()
            ->addTaxPercents()
            ->addUrlRewrite()
            ->addStoreFilter()
            ->setVisibility($this->visibility->getVisibleInCatalogIds())
            ->addAttributeToFilter('status', Status::STATUS_ENABLED);
    }

    /** @return array<int, array{id: string, name: string, url: string, picture: string, price: string, list_price?: string}> */
    private function load(object $collection): array
    {
        $cards = [];
        foreach ($collection as $product) {
            if (!$product->isSalable()) {
                continue;
            }
            // The final price is in the visitor's currency, taxes as the
            // store displays them; a configurable product's is its lowest.
            $price = $product->getPriceInfo()->getPrice('final_price')->getAmount()->getValue();
            $card = [
                'id' => (string) $product->getId(),
                'name' => (string) $product->getName(),
                'url' => (string) $product->getProductUrl(),
                'picture' => (string) $this->images->init($product, 'related_products_list')->getUrl(),
                'price' => (string) $this->priceCurrency->format($price, false),
            ];
            $was = self::listPrice($product, (float) $price);
            if ($was !== null) {
                // The same formatter as the price: never one converted and one not.
                $card['list_price'] = (string) $this->priceCurrency->format($was, false);
            }
            $cards[(int) $product->getId()] = $card;
        }
        return $cards;
    }

    /**
     * The price a sale or a catalog rule cut, where Magento's own product
     * lists strike one through: its regular price, when above the final one,
     * in the same currency and taxes. A configurable, bundle or grouped
     * product's list shows a lowest price with no old one beside it, so none.
     * The shop's own figure: recapi computes no reduction.
     */
    public static function listPrice(object $product, float $final): ?float
    {
        if ($product->isComposite()) {
            return null;
        }
        $regular = $product->getPriceInfo()->getPrice('regular_price')->getAmount()->getValue();
        return is_numeric($regular) && is_finite((float) $regular) && (float) $regular > $final ? (float) $regular : null;
    }
}
