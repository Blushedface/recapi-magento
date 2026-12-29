<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * A customer deleted in the store (the admin's grid or page, the REST API,
 * a script) is erased at recapi too, with nothing to set up: the shop's own
 * deletion is its answer to an erasure request, and recapi kept that
 * person's browsing and orders.
 *
 * Only ids the module made are named, as recapi matches an erased id both
 * as a user and as a device: the customer id, the guest id of the
 * past-orders command (Orders::guest), and for each order under the
 * customer's email, `magento-order-<increment id>` and the device id it was
 * sent under, which the order keeps only in the library's own form (a
 * UUID): the cookie is the visitor's to write, and a guest who wrote another
 * shopper's id in it must not get that shopper erased with them.
 *
 * The ids go through the waiting list (Waiting) to every recapi shop the
 * store views name: a customer is the same person in each. A grid's mass
 * delete keeps hundreds of customers in one request; 100,000 ids kept is
 * 30,000 customers deleted or more.
 */
class Erasures extends Waiting
{
    public const FLAG = 'recapi_erasures';

    public function __construct(
        private readonly ResourceConnection $resources,
        StoreManagerInterface $stores,
        Config $config,
        private readonly EncryptorInterface $encryptor,
        Site $site,
        FlagManager $flags,
        LockManagerInterface $locks,
        LoggerInterface $logger,
        private readonly Purchases $purchases,
    ) {
        parent::__construct($stores, $config, $site, $flags, $locks, $logger);
    }

    /** The library's device id (client.js uuid()): the only form of a cookie's id an order keeps. */
    public static function isDevice(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value) === 1;
    }

    /**
     * The ids recapi may hold for this customer.
     *
     * @return list<string>
     */
    public function ids(string $customer, string $email): array
    {
        $ids = preg_match('/^[1-9][0-9]{0,19}$/D', $customer) === 1 ? [$customer] : [];
        $email = strtolower(trim($email));
        if ($email === '') {
            return $ids;
        }
        $ids[] = Orders::guest($this->encryptor->hash($email));
        foreach ($this->orders($email) as [$increment, $device]) {
            if ($increment !== '') {
                $ids[] = 'magento-order-' . $increment;
            }
            // Checked again: a column written by hand or by another tool.
            if (self::isDevice($device)) {
                $ids[] = $device;
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Every order under this email, the deleted customer's own and their
     * guest orders: [increment id, device id kept or null].
     *
     * @return list<array{0: string, 1: ?string}>
     */
    protected function orders(string $email): array
    {
        $db = $this->resources->getConnection('sales');
        $select = $db->select()
            ->from($this->resources->getTableName('sales_order', 'sales'), ['increment_id', 'recapi_device'])
            ->where('customer_email = ?', $email)
            ->limit(self::BATCH);
        return array_map(
            static fn (array $row): array => [(string) $row['increment_id'], $row['recapi_device'] === null ? null : (string) $row['recapi_device']],
            $db->fetchAll($select),
        );
    }

    /** customer_delete_commit_after: kept now, sent once the response is out. */
    public function deleted(string $customer, string $email): void
    {
        if ($this->site->paused()) {
            $this->logger->info('recapi: customer ' . $customer . ' not erased: this store is paused as a copy');
            return;
        }
        $shops = $this->shops();
        if ($shops === []) {
            return;
        }
        $ids = $this->ids($customer, $email);
        // Before the erasure goes: an order sent after it would bring the person back.
        $this->purchases->forget($ids);
        $this->add(array_fill_keys(array_keys($shops), $ids));
    }

    protected function path(): string
    {
        return '/v1/users/erase';
    }

    protected function body(array $entries): array
    {
        return ['user_ids' => $entries];
    }

    protected function noun(): string
    {
        return 'ids not erased';
    }

    protected function notKept(): string
    {
        return 'ids not kept for erasure';
    }

    protected function flagNoun(): string
    {
        return 'erasures';
    }
}
