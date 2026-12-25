<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Cron;

use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Erasures;

/** Every 15 minutes: deleted customers' ids recapi could not take yet (Erasures). */
class Erase
{
    public function __construct(private readonly Erasures $erasures, private readonly LoggerInterface $logger)
    {
    }

    public function execute(): void
    {
        try {
            $this->erasures->sendDue();
        } catch (\Throwable $error) {
            $this->logger->error('recapi: erasures not sent (the next run sends them): ' . $error->getMessage());
        }
    }
}
