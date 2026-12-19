<?php
declare(strict_types=1);

namespace OCA\SignMe\Settings;

use OCA\SignMe\Service\AccessService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings
{
    public function __construct(private AccessService $access, private IGroupManager $groups, private IURLGenerator $urls)
    {
    }

    public function getForm(): TemplateResponse
    {
        Util::addScript('signme', 'signme-admin');
        Util::addStyle('signme', 'signme');
        $groups = array_map(fn($g) => ['id' => $g->getGID(), 'name' => $g->getDisplayName()], $this->groups->search(''));
        usort($groups, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        return new TemplateResponse('signme', 'admin', [
            'groups' => $groups,
            'senderGroups' => $this->access->senderGroups(),
            'oversightGroups' => $this->access->oversightGroups(),
            'allowExternal' => $this->access->allowExternal(),
            'saveUrl' => $this->urls->linkToRoute('signme.settings.save'),
        ], '');
    }

    public function getSection(): string
    {
        return 'signme';
    }

    public function getPriority(): int
    {
        return 50;
    }
}
