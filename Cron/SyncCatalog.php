<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Cron;

use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Catalog;
use Recapi\Recommendations\Model\Site;

/** The nightly full sync: mass updates, imports and stock changes save no product one by one. */
class SyncCatalog
{
    public function __construct(private readonly Catalog $catalog, private readonly LoggerInterface $logger, private readonly Site $site)
    {
    }

    public function execute(): void
    {
        try {
            // A staging copy: quiet every run, the admin's settings say why.
            if ($this->site->paused()) {
                return;
            }
            $this->catalog->sendAll();
        } catch (\Throwable $error) {
            $this->logger->error('recapi: catalog sync failed: ' . $error->getMessage());
        }
    }
}
