<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Block;

use Magento\Checkout\Model\SessionFactory;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;
use Recapi\Recommendations\Model\CategoryPage;
use Recapi\Recommendations\Model\Config;
use Recapi\Recommendations\Model\Site;

/**
 * The storefront's script: product views and add-to-carts, from the visitor's
 * browser with the JS library.
 */
class Script extends Template
{
    // A version recapi serves (sdk/js/published.json) whose magento.js the
    // template imports: an entry file, so this address redirects to the
    // current version's and every fix reaches the store within a day.
    public const SDK_VERSION = '0.13.0';

    // The factory: reading the checkout session on a cached page would start one.
    public function __construct(Context $context, private readonly Config $config, private readonly SessionFactory $sessions, private readonly Site $site, private readonly CategoryPage $category, array $data = [])
    {
        parent::__construct($context, $data);
    }

    /**
     * What the script needs, or null when the keys are missing or the store
     * is a staging copy (Site): its visitors are not the shop's. The full-page
     * cache serves this HTML to every visitor of the URL, so it holds only what
     * is the same for all of them: the script reads the visitor.
     */
    public function getPage(): ?array
    {
        $api = $this->config->apiUrl();
        $key = $this->config->publicKey();
        if ($api === '' || $key === '' || $this->site->paused()) {
            return null;
        }
        $request = $this->getRequest();
        $store = $this->_storeManager->getStore();
        $action = $request->getFullActionName();
        $product = $action === 'catalog_product_view' ? (int) $request->getParam('id') : 0;
        // A category page's row keeps to the category, and leaves out what
        // the listing above it shows: its tags and those products go with the
        // call. Only once the store turned the row on: a block a theme placed
        // on the page asks as before until then.
        $tags = $action === 'catalog_category_view' && $this->config->categoryRow() ? $this->category->tags() : [];
        $listed = $tags !== [] ? $this->category->listing($this->getLayout())['ids'] : [];
        return [
            'api' => $api,
            'sdk' => $api . '/sdk/' . self::SDK_VERSION . '/magento.js',
            'key' => $key,
            'platform' => 'magento/' . Config::VERSION,
            'product' => $product > 0 ? (string) $product : null,
            // Each row its own placement, so the dashboard and the lift test
            // tell them apart: the product page's, the cart's, and a block a
            // theme puts anywhere else. An unconfigured placement serves as
            // the default one and joins its lift test, so a store's settings
            // carry over.
            'placement' => match ($action) {
                'catalog_product_view' => 'product',
                'checkout_cart_index' => 'cart',
                default => $tags !== [] ? 'category' : 'block',
            },
            'cookieRestriction' => $this->config->cookieRestriction(),
            'website' => (string) $this->_storeManager->getWebsite()->getId(),
            // The row's lookup for the products recapi sends without
            // metadata. A price in metadata is the shop's, in its base
            // currency: shown only to visitors who browse in that currency.
            'cards' => $this->getUrl('recapi/cards'),
            'currency' => $store->getCurrentCurrencyCode() === $store->getBaseCurrencyCode() ? (string) $store->getBaseCurrencyCode() : null,
            'catalog' => $this->catalogSent(),
        ] + ($action === 'checkout_onepage_success' ? ['bought' => $this->bought()] : [])
            + ($tags !== [] ? ['tags' => $tags] : []) + ($listed !== [] ? ['listed' => $listed] : []);
    }

    /**
     * Whether the module sends this store view's catalog, signed: the page
     * then names no product from the browser (AP-1474). The sync sends the
     * default store view's, with its secret key: a view with a recapi
     * environment of its own (another secret key) is in no catalog, so its
     * pages keep naming their products.
     */
    private function catalogSent(): bool
    {
        $key = $this->config->secretKey();
        if ($key === '') {
            return false;
        }
        try {
            $default = $this->_storeManager->getDefaultStoreView();
        } catch (\Throwable) {
            return false;
        }
        return $default !== null && hash_equals($this->config->secretKey($default->getId()), $key);
    }

    /**
     * The products of the order just placed, on its own page (never cached):
     * the server sent the purchases, and the browser must know them too, so
     * the row stops showing one as a product the shopper looked at.
     *
     * @return list<string>
     */
    private function bought(): array
    {
        try {
            $order = $this->sessions->create()->getLastRealOrder();
            return array_map(static fn ($line) => (string) $line->getProductId(), array_values($order->getAllVisibleItems()));
        } catch (\Throwable) {
            return [];
        }
    }
}
