<?php

declare(strict_types=1);

namespace Recapi\Recommendations\Console;

use Recapi\Recommendations\Model\Orders;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `bin/magento recapi:send-orders`: the last 90 days of orders to recapi,
 * once, after installing the module, so the first lists learn from the
 * shop's past sales. Run again, it stores nothing twice. di.xml passes a
 * proxy: every bin/magento command builds this one.
 */
class SendOrders extends Command
{
    public function __construct(private readonly Orders $orders)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setName('recapi:send-orders')
            ->setDescription("Send the default store view's orders of the last 90 days to Recapi, one purchase per product; run again, nothing counts twice");
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $sent = $this->orders->sendPast(static function (array $soFar) use ($output): void {
                $output->writeln(sprintf('recapi: %d product lines sent…', $soFar['lines']), OutputInterface::VERBOSITY_VERBOSE);
            });
        } catch (\Throwable $error) {
            $output->writeln('<error>recapi: ' . $error->getMessage() . '</error>');
            return Command::FAILURE;
        }
        $output->writeln(sprintf('Recapi stored %d purchases from %d orders; %d it already had.', $sent['stored'], $sent['orders'], $sent['skipped']));
        if ($sent['refused'] > 0) {
            // Lines older than 90 days by the time they arrived, or a product id recapi refuses.
            $output->writeln(sprintf('<comment>Recapi refused %d lines.</comment>', $sent['refused']));
        }
        return Command::SUCCESS;
    }
}
