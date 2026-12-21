<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\AccessService;
use OCA\SignMe\Service\L;
use OCA\SignMe\Service\WebhookService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Util;

/** Webhooks and API help for people who can send documents. */
class IntegrationController extends Controller
{
    use PageHelpers;

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private WebhookService $hooks,
        private AccessService $access,
        private IURLGenerator $urls,
    ) {
        parent::__construct('signme', $request);
    }

    private function me(): IUser
    {
        return $this->session->getUser();
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(): TemplateResponse
    {
        if (!$this->access->canSend($this->me())) {
            return $this->page('message', ['title' => L::t('Not available'), 'text' => L::t('Your administrator has limited who can send documents for signature.')], Http::STATUS_FORBIDDEN);
        }
        Util::addScript('signme', 'signme-integrations');
        return $this->page('integrations', [
            'hooks' => $this->hooks->list($this->me()->getUID()),
            'events' => WebhookService::EVENTS,
            'apiBase' => $this->urls->getAbsoluteURL('/ocs/v2.php/apps/signme/api/v1'),
            'appPasswordUrl' => $this->urls->linkToRoute('settings.PersonalSettings.index', ['section' => 'security']),
            'createUrl' => $this->urls->linkToRoute('signme.integration.create'),
            'me' => $this->me()->getUID(),
        ]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 600)]
    public function create(string $url = '', array $events = []): JSONResponse
    {
        if (!$this->access->canSend($this->me())) {
            return $this->fail(L::t('Your administrator has limited who can send documents for signature.'), Http::STATUS_FORBIDDEN);
        }
        try {
            [$hook, $secret] = $this->hooks->create($this->me()->getUID(), $url, $events);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        return new JSONResponse(['ok' => true, 'id' => (int) $hook['id'], 'secret' => $secret]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 600)]
    public function test(int $id): JSONResponse
    {
        $hook = $this->hooks->owned($this->me()->getUID(), $id);
        if (!$hook) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $status = $this->hooks->test($hook);
        $after = $this->hooks->owned($this->me()->getUID(), $id);
        return new JSONResponse(['ok' => true, 'status' => $status, 'error' => $after['last_error'] ?: null]);
    }

    #[NoAdminRequired]
    public function delete(int $id): JSONResponse
    {
        $hook = $this->hooks->owned($this->me()->getUID(), $id);
        if (!$hook) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $this->hooks->delete($hook);
        return new JSONResponse(['ok' => true]);
    }
}
