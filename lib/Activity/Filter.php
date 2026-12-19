<?php
declare(strict_types=1);

namespace OCA\SignMe\Activity;

use OCP\Activity\IFilter;
use OCP\IL10N;
use OCP\IURLGenerator;

class Filter implements IFilter
{
    public function __construct(private IL10N $l, private IURLGenerator $urls)
    {
    }

    public function getIdentifier(): string
    {
        return 'signme';
    }

    public function getName(): string
    {
        return $this->l->t('Signatures');
    }

    public function getPriority(): int
    {
        return 60;
    }

    public function getIcon(): string
    {
        return $this->urls->getAbsoluteURL($this->urls->imagePath('signme', 'app-dark.svg'));
    }

    public function filterTypes(array $types): array
    {
        return array_intersect(['signme'], $types);
    }

    public function allowedApps(): array
    {
        return ['signme'];
    }
}
