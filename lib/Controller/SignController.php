<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\L;
use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\BrandingService;
use OCA\SignMe\Service\EnvelopeService;
use OCA\SignMe\Service\FileService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Util;

/**
 * Signing, in three modes:
 *  - user:   Nextcloud users sign at /r/{rid} while signed in as that recipient;
 *  - public: outside people sign at /s/{token}, where the secret link is the credential
 *            (plus an access code when the sender set one);
 *  - host:   the sender hosts an in-person signer on their own device at /envelopes/{uid}/host/{rid}.
 */
class SignController extends Controller
{
    use PageHelpers;

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private ISession $phpSession,
        private Store $store,
        private EnvelopeService $envelopes,
        private FileService $files,
        private IURLGenerator $urls,
        private IUserManager $users,
        private BrandingService $branding,
    ) {
        parent::__construct('signme', $request);
    }

    // ------------------------------------------------------------ loading

    /** @return array{0:array,1:array}|null */
    private function forUser(int $rid): ?array
    {
        $user = $this->session->getUser();
        $r = $this->store->recipient($rid);
        if (!$user || !$r || $r['user_id'] !== $user->getUID() || $r['status'] === 'created' || !empty($r['in_person'])) {
            return null;
        }
        $env = $this->store->envelope((int) $r['envelope_id']);
        return $env && $env['status'] !== 'draft' ? [$env, $r] : null;
    }

    /** @return array{0:array,1:array}|null */
    private function forToken(string $token): ?array
    {
        $r = $this->store->recipientByToken('token_hash', $token);
        if (!$r || !empty($r['user_id']) || !empty($r['in_person'])) {
            return null;
        }
        $env = $this->store->envelope((int) $r['envelope_id']);
        return $env && $env['status'] !== 'draft' ? [$env, $r] : null;
    }

    /** Only the envelope's owner can host an in-person signer. */
    private function forHost(string $uid, int $rid): ?array
    {
        $user = $this->session->getUser();
        $env = $this->store->envelopeByUid($uid);
        $r = $this->store->recipient($rid);
        if (!$user || !$env || !$r || $env['owner_uid'] !== $user->getUID() || (int) $r['envelope_id'] !== (int) $env['id']
            || empty($r['in_person']) || $r['status'] === 'created' || $env['status'] === 'draft') {
            return null;
        }
        return [$env, $r];
    }

    private static function sessionKey(array $r): string
    {
        return 'signme_ac_' . (int) $r['id'];
    }

    /** Whether an outside signer has entered the access code (when one is needed) in this browser session. */
    private function codeOk(array $r): bool
    {
        if (empty($r['access_code'])) {
            return true;
        }
        $have = (string) $this->phpSession->get(self::sessionKey($r));
        return $have !== '' && hash_equals(hash('sha256', $r['token_hash'] . $r['access_code']), $have);
    }

    private function needCode(): JSONResponse
    {
        return $this->fail(L::t('Enter the access code first.'), Http::STATUS_FORBIDDEN);
    }

    private function base(string $mode, array $key): array
    {
        $pre = 'signme.sign.' . $mode;
        $u = fn(string $what) => $this->urls->linkToRoute($pre . $what, $key);
        return [
            'pdfUrl' => $u('File'),
            'consentUrl' => $u('Consent'),
            'submitUrl' => $u('Submit'),
            'declineUrl' => $u('Decline'),
            'attachUrl' => $u('Attach'),
            'reassignUrl' => $mode === 'host' ? null : $u('Reassign'),
            'pageUrl' => $u('Page'),
            'workerUrl' => $this->urls->linkTo('signme', 'js/vendor/pdf.worker.min.mjs'),
        ];
    }

    private function render(array $env, array $r, string $mode, array $key): Response
    {
        $owner = $this->envelopes->owner($env);
        $title = (string) $env['title'];
        $guest = $mode !== 'user';
        $brand = $this->branding->forPage();
        if (!$this->envelopes->isActive($env, $r)) {
            $state = match (true) {
                $r['status'] === 'signed' && $mode === 'host' => 'hosted',
                $r['status'] === 'signed' && $env['status'] === 'completed' => 'completed',
                $r['status'] === 'signed' => 'signed',
                $r['status'] === 'declined' || $env['status'] === 'declined' => 'declined',
                $env['status'] === 'voided' => 'voided',
                $env['status'] === 'expired' => 'expired',
                default => 'waiting',
            };
            $params = [
                'state' => $state, 'env' => $env, 'r' => $r, 'owner' => $owner, 'brand' => $brand,
                'showUrl' => $mode === 'public' ? null : $this->urls->linkToRoute('signme.page.show', ['uid' => $env['uid']]),
            ];
            return $guest ? $this->publicTemplate('sign_status', $params, $brand['company'] ?: $title) : $this->page('sign_status', $params);
        }

        $this->envelopes->markViewed($env, $r);
        $r = $this->store->recipient((int) $r['id']);
        $fields = $this->store->fieldsFor((int) $r['id']);
        Util::addScript('signme', 'signme-sign');
        $params = [
            'env' => $env, 'r' => $r, 'owner' => $owner, 'brand' => $brand, 'hosted' => $mode === 'host',
            'canReassign' => $mode !== 'host' && !empty($env['allow_reassign']) && empty($r['access_code']),
            'config' => $this->base($mode, $key) + [
                'name' => $r['name'],
                'consented' => (bool) $r['consent_at'],
                'hosted' => $mode === 'host',
                'maxAttachment' => EnvelopeService::MAX_ATTACHMENT,
                'fields' => array_map(fn($f) => [
                    'id' => (int) $f['id'], 'type' => $f['type'], 'page' => (int) $f['page'],
                    'x' => (float) $f['x'], 'y' => (float) $f['y'], 'w' => (float) $f['w'], 'h' => (float) $f['h'], 'required' => (bool) $f['required'],
                    'fkey' => (string) $f['fkey'], 'options' => EnvelopeService::options($f) ?: new \stdClass(),
                    'attachment' => EnvelopeService::attachment($f),
                ], $fields),
            ],
        ];
        return $guest
            ? $this->publicTemplate('sign', $params, $brand['company'] ?: $title, Http::STATUS_OK, true)
            : $this->page('sign', $params, Http::STATUS_OK, true);
    }

    private function original(array $env, array $r, bool $download): Response
    {
        $bytes = $this->files->get($env['uid'], 'original');
        if ($bytes === null || !in_array($r['status'], ['sent', 'viewed', 'signed'], true)) {
            return new JSONResponse(['ok' => false], Http::STATUS_NOT_FOUND);
        }
        return $this->pdf($bytes, (string) $env['original_name'], $download);
    }

    private function doSubmit(?array $pair, string $mode, array $key): JSONResponse
    {
        if (!$pair) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        [$env, $r] = $pair;
        $values = $this->request->getParam('fields');
        $host = null;
        if ($mode === 'host') {
            $u = $this->session->getUser();
            $host = $u->getDisplayName() . ' (Nextcloud user ' . $u->getUID() . ')';
        }
        try {
            $this->envelopes->submit($env, $r, is_array($values) ? $values : [], $host);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage(), $this->envelopes->isActive($env, $r) ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_CONFLICT);
        }
        return new JSONResponse(['ok' => true, 'redirect' => $this->base($mode, $key)['pageUrl']]);
    }

    private function doConsent(?array $pair): JSONResponse
    {
        if (!$pair) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        [$env, $r] = $pair;
        if (!$this->envelopes->isActive($env, $r)) {
            return $this->fail(L::t('This document can no longer be signed.'), Http::STATUS_CONFLICT);
        }
        $this->envelopes->consent($env, $r);
        return new JSONResponse(['ok' => true]);
    }

    private function doDecline(?array $pair, string $mode, array $key): JSONResponse
    {
        if (!$pair) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        [$env, $r] = $pair;
        if (!$this->envelopes->isActive($env, $r)) {
            return $this->fail(L::t('This document can no longer be declined.'), Http::STATUS_CONFLICT);
        }
        try {
            $this->envelopes->decline($env, $r, (string) $this->request->getParam('reason', ''));
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage(), Http::STATUS_CONFLICT);
        }
        return new JSONResponse(['ok' => true, 'redirect' => $this->base($mode, $key)['pageUrl']]);
    }

    /** Upload (multipart "file") or, with remove=1, clear an attachment field. */
    private function doAttach(?array $pair): JSONResponse
    {
        if (!$pair) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        [$env, $r] = $pair;
        $fieldId = (int) $this->request->getParam('field', 0);
        if ((int) $this->request->getParam('remove', 0) === 1) {
            $this->envelopes->removeAttachment($env, $r, $fieldId);
            return new JSONResponse(['ok' => true]);
        }
        $up = $this->request->getUploadedFile('file');
        if (!is_array($up) || ($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
            return $this->fail(L::t('Attach a PDF, PNG or JPEG file of up to 10 MB.'));
        }
        if ($up['size'] > EnvelopeService::MAX_ATTACHMENT) {
            return $this->fail(L::t('Attach a PDF, PNG or JPEG file of up to 10 MB.'));
        }
        try {
            $meta = $this->envelopes->attach($env, $r, $fieldId, (string) $up['name'], (string) file_get_contents($up['tmp_name']));
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        return new JSONResponse(['ok' => true, 'attachment' => $meta]);
    }

    /** A signer passes their request on to someone else (name + email). */
    private function doReassign(?array $pair, string $by): JSONResponse
    {
        if (!$pair) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        [$env, $r] = $pair;
        $name = trim((string) $this->request->getParam('name', ''));
        $email = trim((string) $this->request->getParam('email', ''));
        $to = ['name' => $name, 'email' => $email];
        // Someone with a Nextcloud account signs there, signed in.
        $matches = $email !== '' ? array_values(array_filter($this->users->getByEmail($email), fn($u) => $u->isEnabled())) : [];
        if (count($matches) === 1) {
            $to = ['userId' => $matches[0]->getUID()];
        }
        try {
            $this->envelopes->reassign($env, $r, $to, (string) $this->request->getParam('reason', ''), $by, true);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage());
        }
        $this->phpSession->remove(self::sessionKey($r));
        return new JSONResponse(['ok' => true, 'message' => L::t('Thank you. We have let %1$s know, and the sender has been told.', [$name !== '' ? $name : $email])]);
    }

    private function gone(bool $public): Response
    {
        $params = ['title' => L::t('Link not valid'), 'text' => L::t('This signing link is invalid or has been replaced by a newer one. Use the most recent email you received, or ask the sender to resend it.')];
        $r = $public ? $this->publicTemplate('message', $params, 'SignMe', Http::STATUS_NOT_FOUND) : $this->notFound();
        if ($public) {
            $r->throttle(['action' => 'signme_token']);
        }
        return $r;
    }

    // --------------------------------------------------- Nextcloud recipients

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function userPage(int $rid): Response
    {
        $pair = $this->forUser($rid);
        return $pair ? $this->render($pair[0], $pair[1], 'user', ['rid' => $rid]) : $this->gone(false);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function userFile(int $rid, int $download = 0): Response
    {
        $pair = $this->forUser($rid);
        return $pair ? $this->original($pair[0], $pair[1], (bool) $download) : $this->gone(false);
    }

    #[NoAdminRequired]
    public function userConsent(int $rid): JSONResponse
    {
        return $this->doConsent($this->forUser($rid));
    }

    #[NoAdminRequired]
    public function userSubmit(int $rid): JSONResponse
    {
        return $this->doSubmit($this->forUser($rid), 'user', ['rid' => $rid]);
    }

    #[NoAdminRequired]
    public function userDecline(int $rid): JSONResponse
    {
        return $this->doDecline($this->forUser($rid), 'user', ['rid' => $rid]);
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 60, period: 600)]
    public function userAttach(int $rid): JSONResponse
    {
        return $this->doAttach($this->forUser($rid));
    }

    #[NoAdminRequired]
    #[UserRateLimit(limit: 10, period: 600)]
    public function userReassign(int $rid): JSONResponse
    {
        $pair = $this->forUser($rid);
        return $this->doReassign($pair, $pair ? $pair[1]['name'] : '');
    }

    // ------------------------------------------------------ outside signers

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicPage(string $token): Response
    {
        $pair = $this->forToken($token);
        if (!$pair) {
            return $this->gone(true);
        }
        if (!$this->codeOk($pair[1]) && $this->envelopes->isActive($pair[0], $pair[1])) {
            return $this->accessForm($pair[0], $pair[1], $token, null);
        }
        return $this->render($pair[0], $pair[1], 'public', ['token' => $token]);
    }

    private function accessForm(array $env, array $r, string $token, ?string $error, int $status = Http::STATUS_OK): Response
    {
        $brand = $this->branding->forPage();
        $locked = (int) $r['access_failures'] >= EnvelopeService::MAX_ACCESS_FAILURES;
        return $this->publicTemplate('access_code', [
            'env' => $env, 'r' => $r, 'owner' => $this->envelopes->owner($env), 'brand' => $brand, 'locked' => $locked, 'error' => $error,
            'action' => $this->urls->linkToRoute('signme.sign.publicAccess', ['token' => $token]),
        ], $brand['company'] ?: (string) $env['title'], $status);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_access_code')]
    #[AnonRateLimit(limit: 20, period: 600)]
    public function publicAccess(string $token, string $code = ''): Response
    {
        $pair = $this->forToken($token);
        if (!$pair) {
            return $this->gone(true);
        }
        [$env, $r] = $pair;
        if (empty($r['access_code']) || !$this->envelopes->isActive($env, $r)) {
            return $this->redirect('signme.sign.publicPage', ['token' => $token]);
        }
        $ok = $this->envelopes->checkAccessCode($env, $r, $code);
        if ($ok === true) {
            $this->phpSession->set(self::sessionKey($r), hash('sha256', $r['token_hash'] . $r['access_code']));
            return $this->redirect('signme.sign.publicPage', ['token' => $token]);
        }
        $res = $this->accessForm($env, $this->store->recipient((int) $r['id']), $token,
            $ok === null ? null : L::t('That access code is not right. Check it with the sender and try again.'), Http::STATUS_FORBIDDEN);
        $res->throttle(['action' => 'signme_access_code']);
        return $res;
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicFile(string $token, int $download = 0): Response
    {
        $pair = $this->forToken($token);
        if ($pair && !$this->codeOk($pair[1])) {
            return $this->needCode();
        }
        return $pair ? $this->original($pair[0], $pair[1], (bool) $download) : $this->gone(true);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicConsent(string $token): JSONResponse
    {
        $pair = $this->forToken($token);
        return $pair && !$this->codeOk($pair[1]) ? $this->needCode() : $this->doConsent($pair);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicSubmit(string $token): JSONResponse
    {
        $pair = $this->forToken($token);
        return $pair && !$this->codeOk($pair[1]) ? $this->needCode() : $this->doSubmit($pair, 'public', ['token' => $token]);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicDecline(string $token): JSONResponse
    {
        $pair = $this->forToken($token);
        return $pair && !$this->codeOk($pair[1]) ? $this->needCode() : $this->doDecline($pair, 'public', ['token' => $token]);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_token')]
    #[AnonRateLimit(limit: 60, period: 600)]
    public function publicAttach(string $token): JSONResponse
    {
        $pair = $this->forToken($token);
        return $pair && !$this->codeOk($pair[1]) ? $this->needCode() : $this->doAttach($pair);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_token')]
    #[AnonRateLimit(limit: 10, period: 600)]
    public function publicReassign(string $token): JSONResponse
    {
        $pair = $this->forToken($token);
        if ($pair && !$this->codeOk($pair[1])) {
            return $this->needCode();
        }
        return $this->doReassign($pair, $pair ? $pair[1]['name'] : '');
    }

    /** Signed copy for an outside signer, from the completion email. */
    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'signme_token')]
    public function download(string $token): Response
    {
        $r = $this->store->recipientByToken('download_token_hash', $token);
        $env = $r ? $this->store->envelope((int) $r['envelope_id']) : null;
        $bytes = $env && $env['status'] === 'completed' ? $this->files->get($env['uid'], 'signed') : null;
        if ($bytes === null) {
            return $this->gone(true);
        }
        return $this->pdf($bytes, FileService::signedName((string) $env['title']), true);
    }

    // ------------------------------------------------- in person (hosted)

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function hostPage(string $uid, int $rid): Response
    {
        $pair = $this->forHost($uid, $rid);
        return $pair ? $this->render($pair[0], $pair[1], 'host', ['uid' => $uid, 'rid' => $rid]) : $this->notFound();
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function hostFile(string $uid, int $rid, int $download = 0): Response
    {
        $pair = $this->forHost($uid, $rid);
        return $pair ? $this->original($pair[0], $pair[1], (bool) $download) : $this->notFound();
    }

    #[NoAdminRequired]
    public function hostConsent(string $uid, int $rid): JSONResponse
    {
        return $this->doConsent($this->forHost($uid, $rid));
    }

    #[NoAdminRequired]
    public function hostSubmit(string $uid, int $rid): JSONResponse
    {
        return $this->doSubmit($this->forHost($uid, $rid), 'host', ['uid' => $uid, 'rid' => $rid]);
    }

    #[NoAdminRequired]
    public function hostDecline(string $uid, int $rid): JSONResponse
    {
        return $this->doDecline($this->forHost($uid, $rid), 'host', ['uid' => $uid, 'rid' => $rid]);
    }

    #[NoAdminRequired]
    public function hostAttach(string $uid, int $rid): JSONResponse
    {
        return $this->doAttach($this->forHost($uid, $rid));
    }
}
