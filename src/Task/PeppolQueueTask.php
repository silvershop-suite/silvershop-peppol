<?php

namespace SilverShop\Peppol\Task;

use SilverShop\Peppol\PeppolService;
use SilverStripe\Dev\BuildTask;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Sends the invoices and credit memos that are queued for Peppol, tries again those that failed for a while, and asks for the
 * delivery of those that were sent. Run it from cron every few minutes:
 *
 *   * /5 * * * * cd /var/www/shop && vendor/bin/sake tasks:peppol-queue
 *
 * With symbiote/silverstripe-queuedjobs, {@link \SilverShop\Peppol\Job\PeppolQueueJob} does the same.
 */
class PeppolQueueTask extends BuildTask
{
    protected static string $commandName = 'peppol-queue';

    protected string $title = 'Peppol: send queued invoices and credit memos';

    protected static string $description = 'Sends what is queued for Peppol, tries again what failed for a while, and asks for '
        . 'the delivery of what was sent.';

    public function getOptions(): array
    {
        return [
            new InputOption('limit', null, InputOption::VALUE_REQUIRED, 'How many to send at most', 50),
        ];
    }

    protected function execute(InputInterface $input, PolyOutput $output): int
    {
        $counts = PeppolService::singleton()->process(max(1, (int) $input->getOption('limit')));
        $output->writeln(sprintf(
            'Sent %d, delivered %d, failed %d, not on Peppol %d',
            $counts['sent'],
            $counts['delivered'],
            $counts['failed'],
            $counts['skipped']
        ));

        return Command::SUCCESS;
    }
}
