<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\App\Cache\TypeListInterface;
use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The catalog's first full sync, asked for when a secret key is saved and
 * run by the next stock cron (within 15 minutes) instead of the nightly
 * sync: the storefront no longer names its products from the browser
 * (AP-1474), so until then a product recapi met by a view has no name.
 */
class FirstSync
{
    public function __construct(
        private readonly Config $config,
        private readonly StoreManagerInterface $stores,
        private readonly WriterInterface $writer,
        private readonly TypeListInterface $caches,
    ) {
    }

    /** A secret key was just saved: send the whole catalog at the next run. */
    public function ask(): void
    {
        $this->writer->save(Config::FIRST_SYNC, '1');
        $this->caches->cleanType('config');
    }

    /**
     * Whether a first sync waits; never without a secret key to send it with:
     * the default store view's, as the sync reads it, so a key saved at that
     * view's scope counts too.
     */
    public function due(): bool
    {
        if (!$this->config->firstSync()) {
            return false;
        }
        $default = $this->stores->getDefaultStoreView();
        return $default !== null && $this->config->secretKey($default->getId()) !== '';
    }

    /** The whole catalog reached recapi. */
    public function done(): void
    {
        $this->writer->delete(Config::FIRST_SYNC);
        $this->caches->cleanType('config');
    }
}
