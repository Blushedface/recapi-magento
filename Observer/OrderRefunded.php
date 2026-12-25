<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Refunds;

/**
 * An order cancelled (order_cancel_after: the admin, the REST API, an
 * unpaid order's cron) or a credit memo saved, once committed
 * (sales_order_creditmemo_save_commit_after: a refund rolled back gives
 * nothing back), takes its purchases back at recapi (Refunds).
 */
class OrderRefunded implements ObserverInterface
{
    public function __construct(private readonly Refunds $refunds, private readonly LoggerInterface $logger)
    {
    }

    public function execute(Observer $observer): void
    {
        $event = $observer->getEvent();
        // A refund recapi misses is better than one the store fails to make.
        try {
            $memo = $event->getData('creditmemo');
            if (is_object($memo)) {
                $this->refunds->refunded($memo);
                return;
            }
            $order = $event->getData('order');
            if (is_object($order)) {
                $this->refunds->cancelled($order);
            }
        } catch (\Throwable $error) {
            $this->logger->error('recapi: refund not sent: ' . $error->getMessage());
        }
    }
}
