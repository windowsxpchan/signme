<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\AccessService;
use OCA\SignMe\Service\BulkService;
use OCA\SignMe\Service\Csv;
use OCA\SignMe\Service\L;
use OCA\SignMe\Service\NotifyService;
use OCA\SignMe\Service\TemplateService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Util;

/** Bulk sending: one template to many people, each with an envelope of their own. */
class BulkController extends Controller
{
    use PageHelpers;

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private BulkService $bulk,
        private TemplateService $templates,
        private AccessService $access,
        private NotifyService $notify,
        private IURLGenerator $urls,
    ) {
        parent::__construct('signme', $request);
    }

    private function me(): IUser
    {
        return $this->session->getUser();
    }

    private function denied(): TemplateResponse
    {
        return $this->page('message', ['title' => L::t('Sending is not enabled for you'), 'text' => L::t('Your administrator has limited who can send documents for signature.')], Http::STATUS_FORBIDDEN);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function form(string $template): TemplateResponse
    {
        $me = $this->me();
        if (!$this->access->canSend($me)) {
            return $this->denied();
        }
        $t = $this->templates->usable($me, $template);
        if (!$t) {
            return $this->page('message', ['title' => L::t('Not found'), 'text' => L::t('That template does not exist, or it is not shared with you.')], Http::STATUS_NOT_FOUND);
        }
        $roles = [];
        foreach ($this->templates->roles($t) as $r) {
            $saved = !empty($r['userId']) ? $this->notify->displayName((string) $r['userId']) : (!empty($r['email']) ? trim(($r['name'] ?? '') . ' <' . $r['email'] . '>') : null);
            $roles[] = ['role' => (string) $r['role'], 'inPerson' => !empty($r['inPerson']), 'saved' => $saved];
        }
        Util::addScript('signme', 'signme-bulk');
        return $this->page('bulk_new', [
            'template' => $this->templates->describe($t, $me),
            'roles' => $roles,
            'protect' => (int) $t['protect'] === 1,
            'groups' => $this->templates->shareableGroups($me),
            'allowExternal' => $this->access->allowExternal(),
            'max' => BulkService::MAX_ROWS,
            'config' => [
                'createUrl' => $this->urls->linkToRoute('signme.bulk.create', ['template' => $template]),
            ],
        ]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 3600)]
    public function create(string $template, string $role = '', string $list = '', string $group = '', array $others = [], string $name = '', string $protectPassword = ''): JSONResponse
    {
        $me = $this->me();
        if (!$this->access->canSend($me)) {
            return $this->fail(L::t('Your administrator has limited who can send documents for signature.'), Http::STATUS_FORBIDDEN);
        }
        $t = $this->templates->usable($me, $template);
        if (!$t) {
            return $this->fail(L::t('That template does not exist, or it is not shared with you.'), Http::STATUS_NOT_FOUND);
        }
        try {
            if ($group !== '') {
                $rows = $this->bulk->groupRows($me, $group);
                if (!$rows) {
                    throw new \DomainException(L::t('That group has no other members.'));
                }
            } else {
                $parsed = BulkService::parseList($list);
                if ($parsed['errors']) {
                    throw new \DomainException(implode("\n", array_slice($parsed['errors'], 0, 10)));
                }
                $rows = $parsed['rows'];
            }
            $batch = $this->bulk->create($me, $t, $role, $rows, $others, ['name' => $name, 'protectPassword' => $protectPassword]);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        return new JSONResponse(['ok' => true, 'redirect' => $this->urls->linkToRoute('signme.bulk.show', ['uid' => $batch['uid']])]);
    }

    /** Checks a pasted list without sending anything. */
    #[NoAdminRequired]
    public function check(string $list = ''): JSONResponse
    {
        $parsed = BulkService::parseList($list);
        return new JSONResponse(['ok' => true, 'count' => count($parsed['rows']), 'errors' => array_slice($parsed['errors'], 0, 20), 'max' => BulkService::MAX_ROWS]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(string $uid): TemplateResponse
    {
        $b = $this->bulk->viewable($this->me(), $uid);
        if (!$b) {
            return $this->page('message', ['title' => L::t('Not found'), 'text' => L::t('This bulk send does not exist, or you do not have access to it.')], Http::STATUS_NOT_FOUND);
        }
        Util::addScript('signme', 'signme-bulk');
        return $this->page('bulk_show', [
            'batch' => $b,
            'mine' => $b['owner_uid'] === $this->me()->getUID(),
            'owner' => $this->notify->displayName($b['owner_uid']),
            'stats' => $this->bulk->stats($b),
            'rows' => $this->bulk->rows($b),
            'config' => [
                'statusUrl' => $this->urls->linkToRoute('signme.bulk.status', ['uid' => $uid]),
                'remindUrl' => $this->urls->linkToRoute('signme.bulk.remind', ['uid' => $uid]),
                'voidUrl' => $this->urls->linkToRoute('signme.bulk.void', ['uid' => $uid]),
                'retryUrl' => $this->urls->linkToRoute('signme.bulk.retry', ['uid' => $uid]),
                'running' => $b['status'] === 'running',
            ],
        ]);
    }

    /** Progress for the batch page. While copies wait, the owner's page also sends a few more. */
    #[NoAdminRequired]
    public function status(string $uid): JSONResponse
    {
        $b = $this->bulk->viewable($this->me(), $uid);
        if (!$b) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        if ($b['status'] === 'running' && $b['owner_uid'] === $this->me()->getUID()) {
            $this->bulk->process($b, 8.0);
            $b = $this->bulk->viewable($this->me(), $uid);
        }
        return new JSONResponse(['ok' => true, 'running' => $b['status'] === 'running', 'stats' => $this->bulk->stats($b)]);
    }

    #[NoAdminRequired]
    public function remind(string $uid): JSONResponse
    {
        $b = $this->bulk->owned($this->me(), $uid);
        if (!$b) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $n = $this->bulk->remindAll($b);
        return new JSONResponse(['ok' => true, 'message' => $n ? L::n('Reminded %n person.', 'Reminded %n people.', $n) : L::t('Nobody is waiting to sign.')]);
    }

    #[NoAdminRequired]
    public function void(string $uid, string $reason = ''): JSONResponse
    {
        $b = $this->bulk->owned($this->me(), $uid);
        if (!$b) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $n = $this->bulk->voidAll($b, $reason, $this->me()->getDisplayName());
        return new JSONResponse(['ok' => true, 'message' => L::n('Voided %n envelope.', 'Voided %n envelopes.', $n)]);
    }

    #[NoAdminRequired]
    public function retry(string $uid): JSONResponse
    {
        $b = $this->bulk->owned($this->me(), $uid);
        if (!$b) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $this->bulk->retryFailed($b);
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function export(string $uid): Response
    {
        $b = $this->bulk->viewable($this->me(), $uid);
        if (!$b) {
            return $this->notFound();
        }
        $data = [];
        foreach ($this->bulk->rows($b) as $r) {
            $env = $r['envelope'];
            $data[] = [$r['name'], $r['email'], $r['userId'], $r['state'] === 'sent' ? ($env['status'] ?? '') : $r['state'], $r['viewedAt'], $r['signedAt'],
                $env['completed_at'] ?? null, $env['uid'] ?? null, $r['error']];
        }
        $csv = Csv::build(['name', 'email', 'nextcloud_user', 'status', 'viewed_at', 'signed_at', 'completed_at', 'envelope_id', 'error'], $data);
        $resp = new DataDownloadResponse($csv, 'signme-bulk-' . $b['uid'] . '.csv', 'text/csv; charset=utf-8');
        $resp->addHeader('Cache-Control', 'private, no-store');
        return $resp;
    }
}
