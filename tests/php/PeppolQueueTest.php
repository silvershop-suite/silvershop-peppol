<?php

namespace SilverShop\Peppol\Tests;

use SilverShop\Peppol\Job\PeppolQueueJob;
use SilverShop\Peppol\Task\PeppolQueueTask;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\PolyExecution\PolyOutput;
use Symbiote\QueuedJobs\DataObjects\QueuedJobDescriptor;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * The cron task and the queuedjobs job run the queue.
 */
class PeppolQueueTest extends SapphireTest
{
    protected $usesDatabase = true;

    public function testTheTask(): void
    {
        $task = new PeppolQueueTask();
        $buffer = new BufferedOutput();
        $output = new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer);
        $input = new ArrayInput(['--limit' => 5], new InputDefinition($task->getOptions()));

        $this->assertSame(0, $task->run($input, $output));
        $this->assertStringContainsString('Sent 0, delivered 0, failed 0', $buffer->fetch());
    }

    public function testTheJobQueuesItselfAgain(): void
    {
        if (!class_exists(QueuedJobDescriptor::class)) {
            $this->markTestSkipped('symbiote/silverstripe-queuedjobs is not installed');
        }
        $job = new PeppolQueueJob();
        $job->process();
        $this->assertTrue($job->jobFinished());
        $job->afterComplete();

        $this->assertSame(1, QueuedJobDescriptor::get()->filter('Implementation', PeppolQueueJob::class)->count());
    }
}
