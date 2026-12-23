<?php
declare(strict_types=1);

namespace OCA\SignMe\BackgroundJob;

use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\BulkService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** Sends the remaining copies of a bulk send (queued by BulkService::process). */
class BulkSend extends QueuedJob
{
    public function __construct(ITimeFactory $time, private BulkService $bulk, private Store $store)
    {
        parent::__construct($time);
    }

    protected function run($argument): void
    {
        $id = is_array($argument) ? (int) ($argument['batch'] ?? 0) : 0;
        $batch = $id ? $this->store->batch($id) : null;
        if ($batch && $batch['status'] === 'running') {
            $this->bulk->process($batch, 240.0);
        }
    }
}
