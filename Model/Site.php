<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * A staging copy of a store is a copy of its database: the keys, the cron
 * jobs and every product and order observer come with it, and would write
 * the copy's products, links and test orders into the live shop's recapi
 * account, so live shoppers' cards would open the copy. The module keeps the
 * host of the default store view's address it had when the secret key was
 * saved, and pauses wherever today's differs: nothing leaves, nothing is
 * marked as sent, no tag is printed. Scheme, port and "www." are not part of
 * it: a move to https or to www is no copy.
 *
 * Only the default store view's host: the catalog goes as the default store
 * view's, so a second store or domain is no copy. Magento has no environment
 * type and copies run in production mode: a module updated with no host
 * kept keeps today's. The host is kept in hex: copy tools search-replace the
 * old domain across the database, and would rewrite a plain one to the copy's.
 */
class Site
{
    private ?bool $paused = null;

    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly WriterInterface $writer,
        private readonly TypeListInterface $caches,
    ) {
    }

    /** The default store view's host, as the storefront's links carry it. */
    public function host(): string
    {
        $store = $this->stores->getDefaultStoreView();
        if ($store === null) {
            return '';
        }
        $url = (string) $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, $store->isFrontUrlSecure());
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** Whether this store is a copy of the one whose host was kept: every path out asks. */
    public function paused(): bool
    {
        if ($this->paused === null) {
            // Hex by hand or by SQL's HEX() may be upper case.
            $kept = strtolower($this->config->site());
            if ($kept === '' && $this->connected()) {
                // A module updated with keys in place: today's host is the shop's.
                $this->keep();
                return false;
            }
            $host = $this->host();
            $this->paused = $kept !== '' && $host !== '' && $kept !== bin2hex($host);
        }
        return $this->paused;
    }

    /** Today's host is the shop's: the key saved, the module's first run, or the button. */
    public function keep(): void
    {
        $host = $this->host();
        if ($host === '') {
            return;
        }
        $this->writer->save(Config::SITE, bin2hex($host));
        // Read through the config cache: without this, every request would
        // see no host kept and write it again.
        $this->caches->cleanType('config');
        $this->paused = false;
    }

    /** The kept host as people read it; '' when none or unreadable. */
    public function kept(): string
    {
        $kept = strtolower($this->config->site());
        return preg_match('/^(?:[0-9a-f]{2})+$/', $kept) === 1 ? (string) hex2bin($kept) : '';
    }

    /** What the console commands add: they run where the button is not. */
    public const RESUME = 'To resume here: Stores → Configuration → Sales → Recapi.';

    /** What a paused store says, in the admin and from its commands. */
    public function sentence(): string
    {
        $kept = $this->kept();
        return 'This store looks like a copy of ' . ($kept !== '' ? $kept : 'your shop')
            . '. Recapi is paused here: it sends nothing, not even deleted customers.';
    }

    private function connected(): bool
    {
        $store = $this->stores->getDefaultStoreView();
        $id = $store?->getId();
        return $this->config->apiUrl($id) !== ''
            && ($this->config->secretKey($id) !== '' || $this->config->publicKey($id) !== '');
    }
}
