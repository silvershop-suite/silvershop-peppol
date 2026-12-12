<?php

namespace SilverShop\Peppol\Job;

use SilverShop\Peppol\PeppolService;
use SilverStripe\ORM\FieldType\DBDatetime;
use Symbiote\QueuedJobs\Services\AbstractQueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJob;
use Symbiote\QueuedJobs\Services\QueuedJobService;

// Without symbiote/silverstripe-queuedjobs this class isn't there (see TODO "modules fatal without their optional module").
if (!class_exists(AbstractQueuedJob::class)) {
    return;
}

/**
 * For a shop with symbiote/silverstripe-queuedjobs: does what {@link \SilverShop\Peppol\Task\PeppolQueueTask} does, and queues
 * itself again in five minutes. PeppolService queues it when a document is queued. Not in the class manifest
 * (`_manifest_exclude`), so the module works without queuedjobs.
 */
class PeppolQueueJob extends AbstractQueuedJob
{
    /**
     * Minutes until the next run.
     */
    public const AGAIN_AFTER = 5;

    public function getTitle(): string
    {
        return 'Peppol: send queued invoices and credit memos';
    }

    public function getJobType(): string
    {
        return QueuedJob::QUEUED;
    }

    public function process(): void
    {
        $counts = PeppolService::singleton()->process();
        $this->addMessage(sprintf(
            'Sent %d, delivered %d, failed %d, not on Peppol %d',
            $counts['sent'],
            $counts['delivered'],
            $counts['failed'],
            $counts['skipped']
        ));
        $this->isComplete = true;
    }

    public function afterComplete(): void
    {
        $next = date('Y-m-d H:i:s', strtotime(DBDatetime::now()->getValue()) + 60 * self::AGAIN_AFTER);
        QueuedJobService::singleton()->queueJob(new self(), $next);
    }
}
