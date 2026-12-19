<?php
declare(strict_types=1);

namespace OCA\SignMe\Settings;

use OCP\IURLGenerator;
use OCP\Settings\IIconSection;

class AdminSection implements IIconSection
{
    public function __construct(private IURLGenerator $urls)
    {
    }

    public function getID(): string
    {
        return 'signme';
    }

    public function getName(): string
    {
        return 'SignMe';
    }

    public function getPriority(): int
    {
        return 80;
    }

    public function getIcon(): string
    {
        return $this->urls->imagePath('signme', 'app-dark.svg');
    }
}
