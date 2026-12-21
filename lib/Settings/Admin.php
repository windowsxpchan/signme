<?php
declare(strict_types=1);

namespace OCA\SignMe\Settings;

use OCA\SignMe\Service\AccessService;
use OCA\SignMe\Service\SealService;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IGroupManager;
use OCP\IURLGenerator;
use OCP\Settings\ISettings;
use OCP\Util;

class Admin implements ISettings
{
    public function __construct(private AccessService $access, private SealService $seal, private IGroupManager $groups, private IURLGenerator $urls, private \OCA\SignMe\Service\BrandingService $branding)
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
            'remindDays' => $this->access->defaultRemindDays(),
            'expireDays' => $this->access->defaultExpireDays(),
            'saveUrl' => $this->urls->linkToRoute('signme.settings.save'),
            'sealMode' => $this->seal->mode(),
            'sealInfo' => $this->seal->info(),
            'customInfo' => $this->seal->info('custom'),
            'sealModeUrl' => $this->urls->linkToRoute('signme.settings.sealMode'),
            'sealUploadUrl' => $this->urls->linkToRoute('signme.settings.sealUpload'),
            'tsaUrl' => $this->seal->tsaUrl(),
            'timestampUrl' => $this->urls->linkToRoute('signme.settings.timestamp'),
            'brand' => $this->branding->forPage(),
            'brandUrl' => $this->urls->linkToRoute('signme.settings.branding'),
            'brandLogoUrl' => $this->urls->linkToRoute('signme.settings.brandingLogo'),
            'brandLogoDeleteUrl' => $this->urls->linkToRoute('signme.settings.brandingLogoDelete'),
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
