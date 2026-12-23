<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\L;
use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\AccessService;
use OCA\SignMe\Service\AuditService;
use OCA\SignMe\Service\EnvelopeService;
use OCA\SignMe\Service\PasswordRequiredException;
use OCA\SignMe\Service\FileService;
use OCA\SignMe\Service\NotifyService;
use OCA\SignMe\Service\TemplateService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Collaboration\Collaborators\ISearch;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;
use OCP\Share\IShare;
use OCP\Util;

class PageController extends Controller
{
    use PageHelpers;

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private Store $store,
        private EnvelopeService $envelopes,
        private AccessService $access,
        private AuditService $audit,
        private FileService $files,
        private NotifyService $notify,
        private IURLGenerator $urls,
        private ISearch $collaborators,
        private TemplateService $templates,
        private \OCA\SignMe\Service\BulkService $bulk,
    ) {
        parent::__construct('signme', $request);
    }

    private function me(): IUser
    {
        return $this->session->getUser();
    }

    /** The envelope, if the current user may view it (owner, overseer or recipient). */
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

    private function owned(string $uid): ?array
    {
        $env = $this->store->envelopeByUid($uid);
        return $env && $env['owner_uid'] === $this->me()->getUID() ? $env : null;
    }

    private function actor(): string
    {
        return $this->me()->getDisplayName() . ' (Nextcloud user ' . $this->me()->getUID() . ')';
    }

    // ------------------------------------------------------------------ pages

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(string $view = 'inbox', string $status = ''): TemplateResponse
    {
        $me = $this->me();
        $uid = $me->getUID();
        $canSend = $this->access->canSend($me);
        $canOversee = $this->access->canOversee($me);
        $views = ['inbox', 'sent', 'drafts', 'all', 'templates', 'bulk'];
        if (!in_array($view, $views, true) || ($view === 'all' && !$canOversee) || (in_array($view, ['templates', 'bulk'], true) && !$canSend && !$this->store->batches([$uid], 1)) || (in_array($view, ['sent', 'drafts'], true) && !$canSend && !$this->store->envelopesOwnedBy($uid))) {
            $view = 'inbox';
        }
        $statuses = ['sent', 'completed', 'declined', 'voided', 'expired'];
        $status = in_array($status, $statuses, true) ? $status : '';

        $rows = match ($view) {
            'inbox' => $this->store->receivedBy($uid),
            'templates', 'bulk' => [],
            'drafts' => $this->store->listEnvelopes([$uid], $uid, 'draft'),
            'sent' => array_values(array_filter($this->store->listEnvelopes([$uid], $uid, $status ?: null), fn($e) => $e['status'] !== 'draft')),
            'all' => array_values(array_filter($this->store->listEnvelopes(null, $uid, $status ?: null), fn($e) => $e['status'] !== 'draft')),
        };
        if ($view === 'templates') {
            Util::addScript('signme', 'signme-templates');
        }
        $list = [];
        foreach ($rows as $e) {
            $recips = $this->store->recipients((int) $e['id']);
            $list[] = [
                'env' => $e,
                'owner' => $this->notify->displayName($e['owner_uid']),
                'signed' => count(array_filter($recips, fn($r) => $r['status'] === 'signed')),
                'total' => count($recips),
                'names' => implode(', ', array_map(fn($r) => $r['name'], $recips)),
                'myStatus' => $e['rstatus'] ?? null,
                'rid' => isset($e['rid']) ? (int) $e['rid'] : null,
            ];
        }
        return $this->page('index', [
            'view' => $view,
            'status' => $status,
            'list' => $list,
            'waiting' => count($this->store->waitingFor($uid)),
            'canSend' => $canSend,
            'canOversee' => $canOversee,
            'draftCount' => count($this->store->listEnvelopes([$uid], $uid, 'draft')),
            'templates' => $view === 'templates' ? $this->templates->listFor($me) : [],
            'batches' => $view === 'bulk' ? array_map(fn($b) => ['batch' => $b, 'stats' => $this->bulk->stats($b)], $this->store->batches([$uid])) : [],
            'shareGroups' => $view === 'templates' ? $this->templates->shareableGroups($me) : [],
            'templateConfig' => [
                'useUrl' => $this->urls->linkToRoute('signme.template.use', ['uid' => '__UID__']),
                'bulkUrl' => $this->urls->linkToRoute('signme.bulk.form', ['template' => '__UID__']),
                'updateUrl' => $this->urls->linkToRoute('signme.template.update', ['uid' => '__UID__']),
                'deleteUrl' => $this->urls->linkToRoute('signme.template.delete', ['uid' => '__UID__']),
            ],
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function newForm(): TemplateResponse
    {
        if (!$this->access->canSend($this->me())) {
            return $this->page('message', ['title' => L::t('Sending is not enabled for you'), 'text' => L::t('Your administrator has limited who can send documents for signature.')], Http::STATUS_FORBIDDEN);
        }
        Util::addScript('signme', 'signme-new');
        return $this->page('new', [
            'pdfs' => $this->files->recentPdfs($this->me()->getUID(), 30),
            'templates' => $this->templates->listFor($this->me()),
            'useUrl' => $this->urls->linkToRoute('signme.template.use', ['uid' => '__UID__']),
        ]);
    }

    /** Creates a draft from a PDF in Files (fileId) or an uploaded PDF (file). */
    #[NoAdminRequired]
    public function create(?int $fileId = null, ?string $password = null): JSONResponse
    {
        $me = $this->me();
        if (!$this->access->canSend($me)) {
            return $this->fail(L::t('Your administrator has limited who can send documents for signature.'), Http::STATUS_FORBIDDEN);
        }
        try {
            if ($fileId) {
                $file = $this->files->userPdf($me->getUID(), $fileId);
                if (!$file) {
                    return $this->fail(L::t('That PDF could not be found in your Files.'), Http::STATUS_NOT_FOUND);
                }
                if ($file->getSize() > FileService::MAX_BYTES) {
                    return $this->fail(L::t('Choose a PDF up to 25 MB.'));
                }
                $env = $this->envelopes->create($me, $file->getContent(), $file->getName(), $file->getId(), $password);
            } else {
                $up = $this->request->getUploadedFile('file');
                if (!is_array($up) || ($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
                    return $this->fail(L::t('Choose a PDF to upload.'));
                }
                if ($up['size'] > FileService::MAX_BYTES) {
                    return $this->fail(L::t('Choose a PDF up to 25 MB.'));
                }
                $env = $this->envelopes->create($me, (string) file_get_contents($up['tmp_name']), basename((string) $up['name']), null, $password);
            }
        } catch (PasswordRequiredException $e) {
            return new JSONResponse(['ok' => false, 'error' => $e->getMessage(), 'needsPassword' => true, 'wrongPassword' => $e->passwordGiven], Http::STATUS_UNPROCESSABLE_ENTITY);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        return new JSONResponse(['ok' => true, 'redirect' => $this->urls->linkToRoute('signme.page.prepare', ['uid' => $env['uid']])]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function prepare(string $uid, int $protect = 0): Response
    {
        $env = $this->owned($uid);
        if (!$env) {
            return $this->notFound();
        }
        if ($env['status'] !== 'draft') {
            return $this->redirect('signme.page.show', ['uid' => $uid]);
        }
        $recipients = $this->store->recipients((int) $env['id']);
        $fields = $this->store->fields((int) $env['id']);
        $from = $this->templates->byId($env['template_id'] !== null ? (int) $env['template_id'] : null);
        Util::addScript('signme', 'signme-prepare');
        return $this->page('prepare', [
            'env' => $env,
            'config' => [
                'pdfUrl' => $this->urls->linkToRoute('signme.page.file', ['uid' => $uid, 'which' => 'original']),
                'saveUrl' => $this->urls->linkToRoute('signme.page.savePrepare', ['uid' => $uid]),
                'sendUrl' => $this->urls->linkToRoute('signme.page.send', ['uid' => $uid]),
                'deleteUrl' => $this->urls->linkToRoute('signme.page.delete', ['uid' => $uid]),
                'usersUrl' => $this->urls->linkToRoute('signme.page.users'),
                'homeUrl' => $this->urls->linkToRoute('signme.page.index'),
                'workerUrl' => $this->urls->linkTo('signme', 'js/vendor/pdf.worker.min.mjs'),
                'allowExternal' => $this->access->allowExternal(),
                'me' => ['userId' => $this->me()->getUID(), 'name' => $this->me()->getDisplayName()],
                'title' => $env['title'],
                'message' => (string) $env['message'],
                'sequential' => (bool) $env['sequential'],
                'allowReassign' => !empty($env['allow_reassign']),
                'protected' => !empty($env['output_password']),
                'protectRequested' => $protect === 1 && empty($env['output_password']),
                'template' => $from ? ['name' => $from['name'], 'mine' => $from['owner_uid'] === $this->me()->getUID()] : null,
                'templateUrl' => $this->urls->linkToRoute('signme.template.saveFromDraft', ['uid' => $uid]),
                'templatesUrl' => $this->urls->linkToRoute('signme.page.index', ['view' => 'templates']),
                'remindDays' => (int) $env['remind_days'],
                'expireDays' => (int) $env['expire_days'],
                'recipients' => array_map(fn($r) => [
                    'id' => (int) $r['id'], 'userId' => $r['user_id'], 'name' => $r['name'], 'email' => (string) $r['email'], 'order' => (int) $r['routing_order'],
                    'role' => (string) ($r['role'] ?? ''), 'inPerson' => !empty($r['in_person']), 'hasCode' => !empty($r['access_code']),
                ], $recipients),
                'fields' => array_map(fn($f) => [
                    'id' => (int) $f['id'], 'recipientId' => (int) $f['recipient_id'], 'type' => $f['type'], 'page' => (int) $f['page'],
                    'x' => (float) $f['x'], 'y' => (float) $f['y'], 'w' => (float) $f['w'], 'h' => (float) $f['h'], 'required' => (bool) $f['required'],
                    'fkey' => (string) ($f['fkey'] ?? ''), 'options' => EnvelopeService::options($f) ?: new \stdClass(),
                ], $fields),
            ],
        ], Http::STATUS_OK, true);
    }

    #[NoAdminRequired]
    public function savePrepare(string $uid): JSONResponse
    {
        $env = $this->owned($uid);
        if (!$env) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        try {
            $this->envelopes->savePrepare($env, $this->request->getParams(), $this->access->allowExternal());
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage(), $env['status'] !== 'draft' ? Http::STATUS_CONFLICT : Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function send(string $uid): JSONResponse
    {
        $env = $this->owned($uid);
        if (!$env) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        if (!$this->access->canSend($this->me())) {
            return $this->fail(L::t('Your administrator has limited who can send documents for signature.'), Http::STATUS_FORBIDDEN);
        }
        try {
            $this->envelopes->send($env);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        return new JSONResponse(['ok' => true, 'redirect' => $this->urls->linkToRoute('signme.page.show', ['uid' => $uid])]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function show(string $uid): Response
    {
        $env = $this->viewable($uid);
        if (!$env) {
            return $this->notFound();
        }
        if ($env['status'] === 'draft') {
            return $this->redirect('signme.page.prepare', ['uid' => $uid]);
        }
        $me = $this->me();
        $recips = $this->store->recipients((int) $env['id']);
        $mine = null;
        foreach ($recips as $r) {
            if ($r['user_id'] === $me->getUID() && in_array($r['status'], ['sent', 'viewed'], true) && $this->envelopes->isActive($env, $r)) {
                $mine = (int) $r['id'];
            }
        }
        $fields = $this->store->fields((int) $env['id']);
        $sigs = [];
        $attachments = [];
        foreach ($fields as $f) {
            if ($f['type'] === 'signature' && $f['value'] && !isset($sigs[$f['recipient_id']])) {
                $sigs[$f['recipient_id']] = json_decode($f['value'], true);
            }
            $a = EnvelopeService::attachment($f);
            if ($a) {
                $attachments[(int) $f['recipient_id']][] = $a + ['url' => $this->urls->linkToRoute('signme.page.attachment', ['uid' => $uid, 'fid' => (int) $f['id']])];
            }
        }
        $isOwner = $env['owner_uid'] === $me->getUID();
        $host = [];
        foreach ($recips as $r) {
            if ($isOwner && !empty($r['in_person']) && $this->envelopes->isActive($env, $r)) {
                $host[(int) $r['id']] = $this->urls->linkToRoute('signme.sign.hostPage', ['uid' => $uid, 'rid' => (int) $r['id']]);
            }
        }
        $canManage = $this->access->canManage($me, $env);
        Util::addScript('signme', 'signme-show');
        return $this->page('show', [
            'env' => $env,
            'owner' => $this->envelopes->owner($env),
            'recipients' => $recips,
            'sigs' => $sigs,
            'events' => $this->audit->events((int) $env['id']),
            'chainOk' => $this->audit->verify((int) $env['id']),
            'canManage' => $canManage,
            'isOwner' => $isOwner,
            'signRid' => $mine,
            'attachments' => $attachments,
            'hostUrls' => $host,
            'reassignConfig' => [
                'usersUrl' => $this->urls->linkToRoute('signme.page.users'),
                'allowExternal' => $this->access->allowExternal(),
            ],
            'signedFileUrl' => $env['signed_file_id'] && $env['owner_uid'] === $me->getUID()
                ? $this->urls->linkToRoute('files.view.showFile', ['fileid' => (int) $env['signed_file_id']]) : null,
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function file(string $uid, string $which, int $download = 0): Response
    {
        $env = $which === 'original' ? $this->owned($uid) ?? $this->viewable($uid) : $this->viewable($uid);
        if (!$env || !in_array($which, ['original', 'signed'], true) || ($which === 'signed' && $env['status'] !== 'completed')) {
            return $this->notFound();
        }
        $bytes = $this->files->get($env['uid'], $which);
        if ($bytes === null) {
            return $this->notFound();
        }
        $name = $which === 'signed' ? FileService::signedName((string) $env['title']) : (string) $env['original_name'];
        return $this->pdf($bytes, $name, (bool) $download);
    }

    /** A file a signer attached, for people who can view the envelope. */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function attachment(string $uid, int $fid): Response
    {
        $env = $this->viewable($uid);
        $f = $env ? $this->store->field($fid) : null;
        $meta = $f && (int) $f['envelope_id'] === (int) $env['id'] ? EnvelopeService::attachment($f) : null;
        $bytes = $meta ? $this->files->getBlob($env['uid'], EnvelopeService::attachmentBlob($fid)) : null;
        if ($bytes === null || !hash_equals((string) $meta['sha256'], hash('sha256', $bytes))) {
            return $this->notFound();
        }
        $r = new \OCP\AppFramework\Http\DataDownloadResponse($bytes, (string) $meta['name'], (string) $meta['mime']);
        $r->addHeader('Cache-Control', 'private, no-store');
        $r->addHeader('X-Content-Type-Options', 'nosniff');
        return $r;
    }

    /** The sender (or an overseer) changes who signs for a recipient who hasn't signed yet. */
    #[NoAdminRequired]
    public function reassign(string $uid, int $rid): JSONResponse
    {
        $env = $this->managed($uid);
        $r = $env ? $this->store->recipient($rid) : null;
        if (!$env || !$r || (int) $r['envelope_id'] !== (int) $env['id']) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        $p = $this->request->getParams();
        $to = trim((string) ($p['userId'] ?? '')) !== '' ? ['userId' => (string) $p['userId']] : [
            'name' => (string) ($p['name'] ?? ''), 'email' => (string) ($p['email'] ?? ''),
            'inPerson' => !empty($p['inPerson']), 'useCode' => !empty($p['useCode']), 'accessCode' => (string) ($p['accessCode'] ?? ''),
        ];
        try {
            $this->envelopes->reassign($env, $r, $to, (string) ($p['reason'] ?? ''), $this->actor(), false);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function void(string $uid, string $reason = ''): JSONResponse
    {
        $env = $this->managed($uid);
        if (!$env) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        try {
            $this->envelopes->void($env, $reason, $this->actor());
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage(), Http::STATUS_CONFLICT);
        }
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function remind(string $uid, int $rid): JSONResponse
    {
        $env = $this->managed($uid);
        $r = $env ? $this->store->recipient($rid) : null;
        if (!$env || !$r || (int) $r['envelope_id'] !== (int) $env['id']) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        if (!$this->envelopes->isActive($env, $r)) {
            return $this->fail(L::t('This recipient cannot be reminded right now.'), Http::STATUS_CONFLICT);
        }
        $this->envelopes->invite($env, $r, true);
        return new JSONResponse(['ok' => true]);
    }

    #[NoAdminRequired]
    public function seal(string $uid): JSONResponse
    {
        $env = $this->managed($uid);
        if (!$env || $env['status'] !== 'completed') {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        if (!empty($env['final_sha256'])) {
            // Re-sealing would produce a different file and orphan the copies already handed out.
            return $this->fail(L::t('This document has already been sealed.'), Http::STATUS_CONFLICT);
        }
        return $this->envelopes->seal((int) $env['id'])
            ? new JSONResponse(['ok' => true])
            : $this->fail(L::t('The signed PDF could not be generated. See the audit trail for details.'), Http::STATUS_INTERNAL_SERVER_ERROR);
    }

    #[NoAdminRequired]
    public function delete(string $uid): JSONResponse
    {
        $env = $this->owned($uid);
        if (!$env) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        try {
            $this->envelopes->deleteDraft($env);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage(), Http::STATUS_CONFLICT);
        }
        return new JSONResponse(['ok' => true, 'redirect' => $this->urls->linkToRoute('signme.page.index', ['view' => 'drafts'])]);
    }

    // -------------------------------------------------------------- JSON APIs

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function pdfs(): JSONResponse
    {
        return new JSONResponse(['ok' => true, 'files' => $this->files->recentPdfs($this->me()->getUID())]);
    }

    /** User search for the recipient picker; respects the instance's sharing restrictions. */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function users(string $search = ''): JSONResponse
    {
        $search = trim($search);
        if ($search === '') {
            return new JSONResponse(['ok' => true, 'users' => []]);
        }
        [$result] = $this->collaborators->search($search, [IShare::TYPE_USER], false, 10, 0);
        $out = [];
        foreach (array_merge($result['exact']['users'] ?? [], $result['users'] ?? []) as $u) {
            $id = (string) ($u['value']['shareWith'] ?? '');
            if ($id === '' || isset($out[$id])) {
                continue;
            }
            $out[$id] = ['userId' => $id, 'name' => (string) ($u['label'] ?? $id), 'email' => $this->notify->emailOf($id)];
        }
        return new JSONResponse(['ok' => true, 'users' => array_values($out)]);
    }
}
