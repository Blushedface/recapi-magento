<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;

/**
 * The keys pasted in Stores → Configuration → Sales → Recapi, per store view:
 * two store views can be two recapi shops.
 */
class Config
{
    /**
     * The module's version, composer.json's (a test holds them equal): the
     * module names itself by it on its calls, so recapi words its setup hints
     * for Magento.
     */
    public const VERSION = '0.4.64';

    /**
     * The pages where the shopper types card details, by full action name:
     * the checkout (Luma's, and Hyvä's, on the same route) and multishipping's
     * payment and review steps. Card rules (PCI DSS, SAQ A) make a store
     * account for every script there, and recapi has nothing to do on them:
     * the order is sent by the server. Their layouts remove the script, and
     * the security policy keeps recapi's host out of theirs.
     */
    public const PAYMENT_STEPS = ['checkout_index_index', 'multishipping_checkout_billing', 'multishipping_checkout_overview'];

    /**
     * The live store's host in hex (Site): one for the module, beside the
     * keys, never shown in the settings.
     */
    public const SITE = 'recapi/general/site';

    /** Set while the first full sync after a key's save waits (FirstSync); no settings field either. */
    public const FIRST_SYNC = 'recapi/general/first_sync';

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
    ) {
    }

    public function apiUrl(int|string|null $store = null): string
    {
        return rtrim($this->value('recapi/general/api_url', $store), '/');
    }

    public function publicKey(int|string|null $store = null): string
    {
        return $this->value('recapi/general/public_key', $store);
    }

    /**
     * Stored encrypted, read decrypted: etc/config.xml names the field's
     * Encrypted backend, which Magento's config reader applies to each value
     * it loads, so a second decrypt here would garble the key.
     */
    public function secretKey(int|string|null $store = null): string
    {
        return $this->value('recapi/general/secret_key', $store);
    }

    /** Whether a saved key's first full sync waits (FirstSync). */
    public function firstSync(): bool
    {
        return $this->scopeConfig->isSetFlag(self::FIRST_SYNC);
    }

    /** The kept host, '' before the module kept one. */
    public function site(): string
    {
        return trim((string) $this->scopeConfig->getValue(self::SITE));
    }

    /**
     * Magento's own consent switch (Stores → Configuration → General → Web →
     * Default Cookie Settings): on, a visitor's device keeps nothing until
     * they accept the store's cookie notice.
     */
    public function cookieRestriction(int|string|null $store = null): bool
    {
        return $this->scopeConfig->isSetFlag('web/cookie/cookie_restriction', ScopeInterface::SCOPE_STORE, $store);
    }

    /**
     * The second row on product pages, "Often bought together" (Stores →
     * Configuration → Sales → Recapi → Rows). On by default (etc/config.xml).
     */
    public function boughtTogether(int|string|null $store = null): bool
    {
        return $this->scopeConfig->isSetFlag('recapi/rows/bought_together', ScopeInterface::SCOPE_STORE, $store);
    }

    /**
     * The row on category pages, below the listing (CategoryPage). Off by
     * default (etc/config.xml), so an update never adds a row to a live
     * store's pages by itself.
     */
    public function categoryRow(int|string|null $store = null): bool
    {
        return $this->scopeConfig->isSetFlag('recapi/rows/category', ScopeInterface::SCOPE_STORE, $store);
    }

    /**
     * The zone the store view is set to (Stores → Configuration → General →
     * Locale Options → Timezone): recapi cuts the shop's days at its
     * midnight, not at that of whoever opened the dashboard first.
     */
    public function timeZone(int|string|null $store = null): string
    {
        return $this->value('general/locale/timezone', $store);
    }

    private function value(string $path, int|string|null $store): string
    {
        return trim((string) $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, $store));
    }
}
