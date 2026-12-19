<?php
declare(strict_types=1);

namespace OCA\SignMe\Activity;

use OCP\Activity\ActivitySettings;
use OCP\IL10N;

class Setting extends ActivitySettings
{
    public function __construct(private IL10N $l)
    {
    }

    public function getIdentifier(): string
    {
        return 'signme';
    }

    public function getName(): string
    {
        return $this->l->t('Signature requests and signed documents');
    }

    public function getGroupIdentifier(): string
    {
        return 'other';
    }

    public function getGroupName(): string
    {
        return $this->l->t('Other activities');
    }

    public function getPriority(): int
    {
        return 60;
    }

    public function canChangeNotification(): bool
    {
        return true;
    }

    public function isDefaultEnabledNotification(): bool
    {
        return false; // SignMe already sends its own notifications with action buttons
    }

    public function canChangeMail(): bool
    {
        return true;
    }

    public function isDefaultEnabledMail(): bool
    {
        return false;
    }
}
