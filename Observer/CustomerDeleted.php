<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Observer;

use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Psr\Log\LoggerInterface;
use Recapi\Recommendations\Model\Erasures;

/**
 * customer_delete_commit_after: the admin's grid and the customer's page
 * delete through the customer repository, as the REST API does, and each
 * ends in the customer model's delete(). After the commit, so a deletion
 * rolled back erases nothing.
 */
class CustomerDeleted implements ObserverInterface
{
    public function __construct(private readonly Erasures $erasures, private readonly LoggerInterface $logger)
    {
    }

    public function execute(Observer $observer): void
    {
        $customer = $observer->getEvent()->getData('customer') ?? $observer->getEvent()->getData('data_object');
        // A customer deleted is no failed deletion, whatever recapi does.
        try {
            if (is_object($customer)) {
                $this->erasures->deleted((string) $customer->getId(), (string) $customer->getEmail());
            }
        } catch (\Throwable $error) {
            $this->logger->error('recapi: deleted customer not erased: ' . $error->getMessage());
        }
    }
}
