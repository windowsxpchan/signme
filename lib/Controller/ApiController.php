<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\AccessService;
use OCA\SignMe\Service\AuditService;
use OCA\SignMe\Service\EnvelopeService;
use OCA\SignMe\Service\FileService;
use OCA\SignMe\Service\L;
use OCA\SignMe\Service\PasswordRequiredException;
use OCA\SignMe\Service\Serializer;
use OCA\SignMe\Service\TemplateService;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\DataResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\OCSController;
use OCP\IRequest;
use OCP\IUser;
use OCP\IUserSession;

/**
 * REST API at /ocs/v2.php/apps/signme/api/v1. Authenticate with a Nextcloud app password
 * (Basic auth) and send the header "OCS-APIRequest: true". Everything runs as that user,
 * with the same permissions as in the web interface.
 */
class ApiController extends OCSController
{
    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private Store $store,
        private EnvelopeService $envelopes,
        private TemplateService $templates,
        private FileService $files,
        private AccessService $access,
        private AuditService $audit,
        private Serializer $serializer,
        private \OCP\IGroupManager $groups,
        private \OCA\SignMe\Service\BulkService $bulk,
        private \OCA\SignMe\Service\ReportService $reports,
    ) {
        parent::__construct('signme', $request);
    }

    private function me(): IUser
    {
        return $this->session->getUser();
    }

    private function error(string $message, int $status = Http::STATUS_BAD_REQUEST): DataResponse
    {
        return new DataResponse(['error' => $message], $status);
    }

    private function viewable(string $uid): ?array
    {
        $env = $this->store->envelopeByUid($uid);
        if (!$env) {
            return null;
        }
        if ($this->access->canManage($this->me(), $env)) {
            return $env;
        }
        if ($env['status'] !== 'draft') {
            foreach ($this->store->recipients((int) $env['id']) as $r) {
                if ($r['user_id'] === $this->me()->getUID() && $r['status'] !== 'created') {
                    return $env;
                }
            }
        }
        return null;
    }

    private function managed(string $uid): ?array
    {
        $env = $this->store->envelopeByUid($uid);
        return $env && $this->access->canManage($this->me(), $env) ? $env : null;
    }

    private function full(array $env): array
    {
        return $this->serializer->envelope($env, $this->store->recipients((int) $env['id']));
    }

    /**
     * List envelopes. scope: "mine" (sent by you, the default), "inbox" (sent to you) or "all"
     * (everything, for people who oversee envelopes). status filters by draft, sent, completed,
     * declined, voided or expired.
     */
    #[NoAdminRequired]
    public function envelopes(string $scope = 'mine', string $status = '', int $limit = 50, int $offset = 0): DataResponse
    {
        $me = $this->me()->getUID();
        $limit = max(1, min(200, $limit));
        $offset = max(0, min(10000, $offset));
        $st = $status !== '' ? $status : null;
        if ($scope === 'all' && !$this->access->canOversee($this->me())) {
            return $this->error(L::t('You do not oversee envelopes in this Nextcloud.'), Http::STATUS_FORBIDDEN);
        }
        $rows = match ($scope) {
            'inbox' => $this->store->receivedBy($me, $limit + $offset),
            'all' => $this->store->listEnvelopes(null, $me, $st, $limit + $offset),
            default => $this->store->listEnvelopes([$me], $me, $st, $limit + $offset),
        };
        if ($scope === 'inbox' && $st !== null) {
            $rows = array_values(array_filter($rows, fn($e) => $e['status'] === $st));
        }
        $rows = array_slice($rows, $offset, $limit);
        return new DataResponse(['envelopes' => array_map(fn($e) => $this->serializer->envelope($e), $rows)]);
    }

    #[NoAdminRequired]
    public function envelope(string $uid): DataResponse
    {
        $env = $this->viewable($uid);
        return $env ? new DataResponse($this->full($env)) : $this->error(L::t('Not found'), Http::STATUS_NOT_FOUND);
    }

    /** which: "signed" (completed envelopes) or "original". */
    #[NoAdminRequired]
    public function document(string $uid, string $which = 'signed'): Response
    {
        $env = $this->viewable($uid);
        if (!$env || !in_array($which, ['signed', 'original'], true) || ($which === 'signed' && $env['status'] !== 'completed')) {
            return $this->error(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $bytes = $this->files->get($env['uid'], $which);
        if ($bytes === null) {
            return $this->error(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $name = $which === 'signed' ? FileService::signedName((string) $env['title']) : (string) $env['original_name'];
        $r = new DataDownloadResponse($bytes, $name, 'application/pdf');
        $r->addHeader('Cache-Control', 'private, no-store');
        return $r;
    }

    #[NoAdminRequired]
    public function audit(string $uid): DataResponse
    {
        $env = $this->managed($uid);
        if (!$env) {
            return $this->error(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        return new DataResponse([
            'intact' => $this->audit->verify((int) $env['id']),
            'events' => array_map(fn($e) => [
                'time' => $e['created_at'], 'event' => $e['event'], 'label' => AuditService::label($e['event']),
                'detail' => $e['detail'], 'recipientId' => $e['recipient_id'] !== null ? (int) $e['recipient_id'] : null, 'ip' => $e['ip'] ?: null,
            ], $this->audit->events((int) $env['id'])),
        ]);
    }

    #[NoAdminRequired]
    public function templates(): DataResponse
    {
        $me = $this->me();
        $rows = $this->store->templatesFor($me->getUID(), $this->groups->getUserGroupIds($me));
        return new DataResponse(['templates' => array_map(fn($t) => $this->serializer->template($t, $this->templates->roles($t)), $rows)]);
    }

    #[NoAdminRequired]
    public function batches(): DataResponse
    {
        return new DataResponse(['batches' => array_map(fn($b) => $this->batchJson($b, false), $this->store->batches([$this->me()->getUID()]))]);
    }

    #[NoAdminRequired]
    public function batch(string $uid): DataResponse
    {
        $b = $this->bulk->viewable($this->me(), $uid);
        if (!$b) {
            return $this->error(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        return new DataResponse($this->batchJson($b, true));
    }

    /**
     * Bulk send a template: one envelope per person, each person signing as the given role.
     *   {"templateId": "...", "role": "Employee", "recipients": [{"name": "...", "email": "...", "accessCode": "..."} | {"userId": "bob"}],
     *    "group": "staff" (instead of recipients), "roles": {"Manager": {"userId": "alice"}}, "name": "...", "protectPassword": "..."}
     * Up to 500 people. The first copies are sent at once and the rest in the background.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 20, period: 3600)]
    public function createBatch(): DataResponse
    {
        $me = $this->me();
        if (!$this->access->canSend($me)) {
            return $this->error(L::t('Your administrator has limited who can send documents for signature.'), Http::STATUS_FORBIDDEN);
        }
        $p = $this->request->getParams();
        $t = $this->templates->usable($me, (string) ($p['templateId'] ?? ''));
        if (!$t) {
            return $this->error(L::t('That template does not exist, or it is not shared with you.'), Http::STATUS_NOT_FOUND);
        }
        try {
            $rows = !empty($p['group']) ? $this->bulk->groupRows($me, (string) $p['group'])
                : array_values(array_filter(is_array($p['recipients'] ?? null) ? $p['recipients'] : [], 'is_array'));
            $b = $this->bulk->create($me, $t, (string) ($p['role'] ?? ''), $rows, is_array($p['roles'] ?? null) ? $p['roles'] : [],
                ['name' => (string) ($p['name'] ?? ''), 'protectPassword' => (string) ($p['protectPassword'] ?? '')]);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new DataResponse($this->batchJson($b, true), Http::STATUS_CREATED);
    }

    private function batchJson(array $b, bool $rows): array
    {
        $out = ['id' => $b['uid'], 'name' => $b['name'], 'role' => $b['role'], 'status' => $b['status'], 'createdAt' => $b['created_at'],
            'finishedAt' => $b['finished_at'], 'template' => $this->store->template((int) $b['template_id'])['uid'] ?? null, 'stats' => $this->bulk->stats($b)];
        if ($rows) {
            $out['recipients'] = array_map(fn($r) => ['name' => $r['name'], 'email' => $r['email'] ?: null, 'userId' => $r['userId'],
                'state' => $r['state'], 'error' => $r['error'], 'envelope' => $r['envelope']['uid'] ?? null, 'status' => $r['envelope']['status'] ?? null,
                'viewedAt' => $r['viewedAt'], 'signedAt' => $r['signedAt']], $this->bulk->rows($b));
        }
        return $out;
    }

    /** Sending statistics. range: 30, 90, 365 or all (days, by when envelopes were sent); scope: mine or all (overseers only). */
    #[NoAdminRequired]
    public function report(string $range = '90', string $scope = 'mine'): DataResponse
    {
        $range = in_array($range, \OCA\SignMe\Service\ReportService::RANGES, true) ? $range : '90';
        if ($scope === 'all' && !$this->access->canOversee($this->me())) {
            return $this->error(L::t('Only people who oversee all envelopes can see everyone\'s statistics.'), Http::STATUS_FORBIDDEN);
        }
        return new DataResponse($this->reports->summary($this->reports->owners($this->me(), $scope), $range));
    }

    /**
     * Create an envelope, either from a template:
     *   {"templateId": "...", "roles": {"Tenant": {"userId": "bob"} | {"name": "...", "email": "..."}}}
     * or from a PDF in your Files:
     *   {"fileId": 123, "recipients": [{"key": "a", "userId": "bob"} | {"key": "a", "name": "...", "email": "..."}],
     *    "fields": [{"recipient": "a", "type": "signature", "page": 0, "x": 0.1, "y": 0.8, "w": 0.3, "h": 0.06}]}
     * Optional: title, message, sequential, remindDays, expireDays, protectPassword, send (default false).
     * Positions are fractions of the page (0 to 1) from its top-left corner; pages count from 0.
     */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 600)]
    public function create(): DataResponse
    {
        $me = $this->me();
        if (!$this->access->canSend($me)) {
            return $this->error(L::t('Your administrator has limited who can send documents for signature.'), Http::STATUS_FORBIDDEN);
        }
        $p = $this->request->getParams();
        $allowExternal = $this->access->allowExternal();
        $env = null;
        try {
            if (!empty($p['templateId'])) {
                $t = $this->templates->usable($me, (string) $p['templateId']);
                if (!$t) {
                    return $this->error(L::t('That template does not exist, or it is not shared with you.'), Http::STATUS_NOT_FOUND);
                }
                $env = $this->templates->createDraft($me, $t, $allowExternal);
                $in = $this->envelopes->draftInput($env);
                $roles = is_array($p['roles'] ?? null) ? $p['roles'] : [];
                foreach ($in['recipients'] as &$r) {
                    $who = $roles[$r['role']] ?? null;
                    if (is_array($who)) {
                        $r = ['key' => $r['key'], 'order' => $r['order'], 'role' => $r['role'], 'inPerson' => $r['inPerson']]
                            + (!empty($who['userId']) ? ['userId' => (string) $who['userId']] : ['name' => (string) ($who['name'] ?? ''), 'email' => (string) ($who['email'] ?? '')])
                            + (isset($who['accessCode']) ? ['useCode' => true, 'accessCode' => (string) $who['accessCode']] : []);
                    }
                }
                unset($r);
            } elseif (!empty($p['fileId'])) {
                $file = $this->files->userPdf($me->getUID(), (int) $p['fileId']);
                if (!$file) {
                    return $this->error(L::t('That PDF could not be found in your Files.'), Http::STATUS_NOT_FOUND);
                }
                if ($file->getSize() > FileService::MAX_BYTES) {
                    return $this->error(L::t('Choose a PDF up to 25 MB.'));
                }
                $env = $this->envelopes->create($me, $file->getContent(), $file->getName(), $file->getId(), isset($p['pdfPassword']) ? (string) $p['pdfPassword'] : null);
                $in = $this->envelopes->draftInput($env);
                $in['recipients'] = [];
                foreach (is_array($p['recipients'] ?? null) ? $p['recipients'] : [] as $i => $r) {
                    $r = is_array($r) ? $r : [];
                    $in['recipients'][] = ['key' => 'k' . (string) ($r['key'] ?? $i), 'order' => (int) ($r['order'] ?? $i + 1), 'role' => (string) ($r['role'] ?? ''),
                        'inPerson' => !empty($r['inPerson'])]
                        + (!empty($r['userId']) ? ['userId' => (string) $r['userId']] : ['name' => (string) ($r['name'] ?? ''), 'email' => (string) ($r['email'] ?? '')])
                        + (isset($r['accessCode']) ? ['useCode' => true, 'accessCode' => (string) $r['accessCode']] : []);
                }
                $in['fields'] = [];
                foreach (is_array($p['fields'] ?? null) ? $p['fields'] : [] as $f) {
                    $f = is_array($f) ? $f : [];
                    $in['fields'][] = ['recipientKey' => 'k' . (string) ($f['recipient'] ?? ''), 'type' => (string) ($f['type'] ?? ''), 'page' => (int) ($f['page'] ?? 0),
                        'x' => (float) ($f['x'] ?? 0), 'y' => (float) ($f['y'] ?? 0), 'w' => (float) ($f['w'] ?? 0.2), 'h' => (float) ($f['h'] ?? 0.04),
                        'required' => $f['required'] ?? true, 'fkey' => isset($f['key']) ? (string) $f['key'] : null, 'options' => is_array($f['options'] ?? null) ? $f['options'] : []];
                }
            } else {
                return $this->error(L::t('Give a templateId or a fileId.'));
            }
            foreach (['title', 'message'] as $k) {
                if (isset($p[$k])) {
                    $in[$k] = (string) $p[$k];
                }
            }
            foreach (['sequential', 'allowReassign'] as $k) {
                if (isset($p[$k])) {
                    $in[$k] = (bool) $p[$k];
                }
            }
            foreach (['remindDays', 'expireDays'] as $k) {
                if (isset($p[$k])) {
                    $in[$k] = (int) $p[$k];
                }
            }
            if (isset($p['protectPassword']) && (string) $p['protectPassword'] !== '') {
                $in['protect'] = true;
                $in['protectPassword'] = (string) $p['protectPassword'];
            }
            $this->envelopes->savePrepare($env, $in, $allowExternal);
            $env = $this->store->envelope((int) $env['id']);
            if (!empty($p['send'])) {
                $this->envelopes->send($env);
                $env = $this->store->envelope((int) $env['id']);
            }
        } catch (PasswordRequiredException $e) {
            return $this->error($e->getMessage(), Http::STATUS_UNPROCESSABLE_ENTITY);
        } catch (\DomainException $e) {
            if ($env && $env['status'] === 'draft') {
                // Leave no half-made draft behind when the request was wrong.
                $this->envelopes->deleteDraft($this->store->envelope((int) $env['id']) ?? $env);
            }
            return $this->error($e->getMessage(), Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new DataResponse($this->full($env), Http::STATUS_CREATED);
    }

    #[NoAdminRequired]
    public function send(string $uid): DataResponse
    {
        $env = $this->store->envelopeByUid($uid);
        if (!$env || $env['owner_uid'] !== $this->me()->getUID()) {
            return $this->error(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        if (!$this->access->canSend($this->me())) {
            return $this->error(L::t('Your administrator has limited who can send documents for signature.'), Http::STATUS_FORBIDDEN);
        }
        try {
            $this->envelopes->send($env);
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new DataResponse($this->full($this->store->envelope((int) $env['id'])));
    }

    /** Remind everyone whose turn it is (or one recipient, with recipientId). */
    #[NoAdminRequired]
    #[UserRateLimit(limit: 30, period: 600)]
    public function remind(string $uid, int $recipientId = 0): DataResponse
    {
        $env = $this->managed($uid);
        if (!$env) {
            return $this->error(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $sent = 0;
        foreach ($this->store->recipients((int) $env['id']) as $r) {
            if (($recipientId === 0 || (int) $r['id'] === $recipientId) && empty($r['in_person']) && $this->envelopes->isActive($env, $r)) {
                $this->envelopes->invite($env, $r, true);
                $sent++;
            }
        }
        return new DataResponse(['reminded' => $sent]);
    }

    #[NoAdminRequired]
    public function void(string $uid, string $reason = ''): DataResponse
    {
        $env = $this->managed($uid);
        if (!$env) {
            return $this->error(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $u = $this->me();
        try {
            $this->envelopes->void($env, $reason, $u->getDisplayName() . ' (Nextcloud user ' . $u->getUID() . ', API)');
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), Http::STATUS_CONFLICT);
        }
        return new DataResponse($this->full($this->store->envelope((int) $env['id'])));
    }
}
