<?php
declare(strict_types=1);

namespace OCA\SignMe\BackgroundJob;

use OCA\SignMe\Service\WebhookService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\QueuedJob;

/** Delivers one webhook event (queued by WebhookService::dispatch). */
class DeliverWebhook extends QueuedJob
{
    public function __construct(ITimeFactory $time, private WebhookService $hooks)
    {
        parent::__construct($time);
    }

    protected function run($argument): void
    {
        $this->hooks->deliverJob(is_array($argument) ? $argument : []);
    }
}
