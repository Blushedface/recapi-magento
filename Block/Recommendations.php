<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Block;

use Magento\Catalog\Model\Product;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Recapi\Recommendations\Model\Cards;
use Recapi\Recommendations\Model\CategoryPage;
use Recapi\Recommendations\Model\Config;
use Recapi\Recommendations\Model\Site;

/**
 * recapi's row on product pages: the slot the storefront's script fills with
 * recapi's recommendations, printed with the store's own suggestions in it so
 * that it is never empty while recapi has nothing to show. With the layout's
 * `list` argument `bought_together` it is the product page's second row,
 * filled by the same call: printed hidden and empty, it shows only once recapi
 * has products for it, as the store has no bought-together products of its own.
 * With `list` `category` it is a category page's row (CategoryPage), held
 * blank until recapi's cards come, as the listing above already shows the
 * store's own.
 * On a product that can't be bought, the row leads the page and says its
 * products can be, and there is no second row: nothing to buy with it.
 */
class Recommendations extends Template implements IdentityInterface
{
    public const CARDS = 4;

    /** The second row's `list` argument, and the placement it asks for. */
    public const BOUGHT_TOGETHER = 'bought_together';

    /** A category page's row's `list` argument (catalog_category_view.xml). */
    public const CATEGORY = 'category';

    /** The served row's words (cards.js, IN_STOCK), in the store view's language. */
    private const IN_STOCK = [
        'fr' => 'Autres produits en stock',
        'de' => 'Weitere Produkte auf Lager',
        'es' => 'Otros productos disponibles',
        'it' => 'Altri prodotti disponibili',
        'nl' => 'Andere producten op voorraad',
        'pt' => 'Outros produtos disponíveis',
    ];

    /** Read before a card's old price (cards.js, WAS): a screen reader says no strikethrough. */
    private const WAS = ['fr' => 'Avant', 'de' => 'Vorher', 'es' => 'Antes', 'it' => 'Prima', 'nl' => 'Was', 'pt' => 'Antes'];

    private ?array $fallback = null;

    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly Cards $cards,
        private readonly ResolverInterface $locale,
        private readonly Site $site,
        private readonly CategoryPage $category,
        array $data = [],
    ) {
        parent::__construct($context, $data);
    }

    /**
     * A sold-out product's row moves up: on Luma and its children under the
     * price and the stock notice, on Hyvä to the end of the product's box. A
     * theme with neither keeps the layout's place, and a row it moved keeps its own.
     */
    protected function _prepareLayout()
    {
        $layout = $this->getLayout();
        $name = $this->getNameInLayout();
        if (!$this->together() && !$this->categoryRow() && $layout->getParentName($name) === 'content.aside' && $this->soldOut()) {
            if ($layout->getParentName('product.info.price') === 'product.info.main') {
                $layout->setChild('product.info.main', $name, $name);
                $layout->reorderChild('product.info.main', $name, 'product.info.price');
            } elseif ($layout->getParentName('product.info.additional') === 'product.info') {
                $layout->setChild('product.info.additional', $name, $name);
            }
        }
        return parent::_prepareLayout();
    }

    /**
     * The row, or null when it would stay empty: no keys yet and no product
     * of the store's to show. The heading is the layout's `heading` argument.
     *
     * @return array{heading: string, fallback: list<array>, slot: string, hidden: bool, leads: bool, was: string}|null
     */
    public function getRow(): ?array
    {
        // A staging copy prints the store's own products, as before the keys.
        $live = $this->config->apiUrl() !== '' && $this->config->publicKey() !== '' && !$this->site->paused();
        $heading = $this->getData('heading');
        $heading = is_string($heading) && $heading !== '' ? $heading : null;
        if ($this->categoryRow()) {
            if (!$live || !$this->category->row($this->getLayout())) {
                return null;
            }
            return ['heading' => $heading ?? (string) __('You may also like'), 'fallback' => [], 'slot' => 'recapi-recommendations', 'hidden' => false, 'leads' => false, 'was' => $this->was()];
        }
        if ($this->together()) {
            if (!$live || !$this->config->boughtTogether() || $this->product() === 0 || $this->soldOut()) {
                return null;
            }
            return ['heading' => $heading ?? (string) __('Often bought together'), 'fallback' => [], 'slot' => 'recapi-bought-together', 'hidden' => false, 'leads' => false, 'was' => $this->was()];
        }
        $fallback = $this->fallback();
        if (!$live && $fallback === []) {
            return null;
        }
        return [
            'heading' => $heading ?? ($this->soldOut()
                ? self::IN_STOCK[substr($this->locale->getLocale(), 0, 2)] ?? 'Other products in stock'
                : (string) __('You may also like')),
            'fallback' => $fallback,
            'slot' => 'recapi-recommendations',
            'hidden' => false,
            'leads' => $this->soldOut(),
            'was' => $this->was(),
        ];
    }

    private function was(): string
    {
        return self::WAS[substr($this->locale->getLocale(), 0, 2)] ?? 'Was';
    }

    /**
     * The full-page cache drops the page when a product it shows changes
     * (price, stock, name).
     */
    public function getIdentities(): array
    {
        return array_map(static fn ($card) => Product::CACHE_TAG . '_' . $card['id'], $this->fallback());
    }

    private function together(): bool
    {
        return $this->getData('list') === self::BOUGHT_TOGETHER;
    }

    private function categoryRow(): bool
    {
        return $this->getData('list') === self::CATEGORY;
    }

    private function soldOut(): bool
    {
        return $this->product() > 0 && $this->cards->soldOut($this->product());
    }

    private function product(): int
    {
        $request = $this->getRequest();
        $product = $request->getFullActionName() === 'catalog_product_view' ? (int) $request->getParam('id') : 0;
        return max($product, 0);
    }

    private function fallback(): array
    {
        if ($this->fallback === null) {
            $product = $this->product();
            $this->fallback = $product > 0 && !$this->together() && !$this->categoryRow() ? $this->cards->fallback($product, self::CARDS) : [];
        }
        return $this->fallback;
    }
}
