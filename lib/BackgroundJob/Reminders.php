<?php
declare(strict_types=1);

namespace OCA\SignMe\BackgroundJob;

use OCA\SignMe\Service\ReminderService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;

/** Hourly: sends scheduled reminders and expires envelopes past their expiry date. */
class Reminders extends TimedJob
{
    public function __construct(ITimeFactory $time, private ReminderService $reminders)
    {
        parent::__construct($time);
        $this->setInterval(3600);
        $this->setTimeSensitivity(IJob::TIME_INSENSITIVE);
    }

    protected function run($argument): void
    {
        $this->reminders->run(time());
    }
}
