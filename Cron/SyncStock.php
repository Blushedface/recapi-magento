<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Cron;

use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Catalog;
use Recapi\Recommendations\Model\FirstSync;
use Recapi\Recommendations\Model\Site;

/**
 * Every 15 minutes: the products whose salable state moved without a save
 * (orders, imports, ERP stock writes), or the whole catalog once a secret
 * key was saved (FirstSync).
 */
class SyncStock
{
    public function __construct(private readonly Catalog $catalog, private readonly LoggerInterface $logger, private readonly Site $site, private readonly FirstSync $firstSync)
    {
    }

    public function execute(): void
    {
        try {
            // A staging copy: quiet every run, the admin's settings say why.
            if ($this->site->paused()) {
                return;
            }
            if ($this->firstSync->due()) {
                // The whole catalog carries every salable state too.
                $this->catalog->sendAll();
                $this->firstSync->done();
                return;
            }
            $this->catalog->sendStockChanges();
        } catch (\Throwable $error) {
            $this->logger->error(($this->firstSync->due() ? 'recapi: first catalog sync failed (the next run tries again): ' : 'recapi: stock changes not sent (the next run sends them): ') . $error->getMessage());
        }
    }
}
