<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\L;
use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\AccessService;
use OCA\SignMe\Service\TemplateService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;

class TemplateController extends Controller
{
    use PageHelpers;

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private Store $store,
        private TemplateService $templates,
        private AccessService $access,
        private IURLGenerator $urls,
    ) {
        parent::__construct('signme', $request);
    }

    private function me(): IUser
    {
        return $this->session->getUser();
    }

    /** Starts a new draft from a template. */
    #[NoAdminRequired]
    public function use(string $uid): JSONResponse
    {
        $me = $this->me();
        if (!$this->access->canSend($me)) {
            return $this->fail(L::t('Your administrator has limited who can send documents for signature.'), Http::STATUS_FORBIDDEN);
        }
        $t = $this->templates->usable($me, $uid);
        if (!$t) {
            return $this->fail(L::t('That template does not exist, or it is not shared with you.'), Http::STATUS_NOT_FOUND);
        }
        try {
            $env = $this->templates->createDraft($me, $t, $this->access->allowExternal());
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        $params = ['uid' => $env['uid']];
        if ((int) $t['protect'] === 1) $params['protect'] = 1;
        return new JSONResponse(['ok' => true, 'redirect' => $this->urls->linkToRoute('signme.page.prepare', $params)]);
    }

    /** Saves a draft as a new template, or over the template it came from. */
    #[NoAdminRequired]
    public function saveFromDraft(string $uid, string $name = '', array $roles = [], bool $update = false): JSONResponse
    {
        $me = $this->me();
        $env = $this->store->envelopeByUid($uid);
        if (!$env || $env['owner_uid'] !== $me->getUID()) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $existing = null;
        if ($update) {
            $from = $this->templates->byId($env['template_id'] !== null ? (int) $env['template_id'] : null);
            $existing = $from ? $this->templates->owned($me, $from['uid']) : null;
            if (!$existing) {
                return $this->fail(L::t('Only the owner of a template can update it. Save a new template instead.'), Http::STATUS_FORBIDDEN);
            }
            if ($name === '') $name = $existing['name'];
        }
        try {
            $t = $this->templates->saveFromDraft($me, $env, $name, array_values($roles), $existing);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        return new JSONResponse(['ok' => true, 'template' => ['uid' => $t['uid'], 'name' => $t['name']]]);
    }

    /** Renames a template and sets the groups it is shared with. */
    #[NoAdminRequired]
    public function update(string $uid, string $name = '', array $groups = []): JSONResponse
    {
        $t = $this->templates->owned($this->me(), $uid);
        if (!$t) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        try {
            $this->templates->update($this->me(), $t, $name, $groups);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function delete(string $uid): JSONResponse
    {
        $t = $this->templates->owned($this->me(), $uid);
        if (!$t) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $this->templates->delete($t);
        return new JSONResponse(['ok' => true]);
    }
}
