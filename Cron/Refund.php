<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Cron;

use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Refunds;

/** Every 15 minutes: refunds and cancellations recapi could not take yet (Refunds). */
class Refund
{
    public function __construct(private readonly Refunds $refunds, private readonly LoggerInterface $logger)
    {
    }

    public function execute(): void
    {
        try {
            $this->refunds->sendDue();
        } catch (\Throwable $error) {
            $this->logger->error('recapi: refunds not sent (the next run sends them): ' . $error->getMessage());
        }
    }
}
