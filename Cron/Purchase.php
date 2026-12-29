<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Cron;

use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Purchases;

/** Every 15 minutes: orders recapi could not take at checkout (Purchases). */
class Purchase
{
    public function __construct(private readonly Purchases $purchases, private readonly LoggerInterface $logger)
    {
    }

    public function execute(): void
    {
        try {
            $this->purchases->sendDue();
        } catch (\Throwable $error) {
            $this->logger->error('recapi: orders not sent (the next run sends them): ' . $error->getMessage());
        }
    }
}
