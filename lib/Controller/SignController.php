<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\L;
use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\EnvelopeService;
use OCA\SignMe\Service\FileService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\BruteForceProtection;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;
use OCP\Util;

/**
 * Signing. Nextcloud users sign at /r/{rid} while signed in as that recipient;
 * outside people sign at /s/{token}, where the secret link is the credential.
 */
class SignController extends Controller
{
    use PageHelpers;

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private Store $store,
        private EnvelopeService $envelopes,
        private FileService $files,
        private IURLGenerator $urls,
    ) {
        parent::__construct('signme', $request);
    }

    // ------------------------------------------------------------ loading

    /** @return array{0:array,1:array}|null */
    private function forUser(int $rid): ?array
    {
        $user = $this->session->getUser();
        $r = $this->store->recipient($rid);
        if (!$user || !$r || $r['user_id'] !== $user->getUID() || $r['status'] === 'created') {
            return null;
        }
        $env = $this->store->envelope((int) $r['envelope_id']);
        return $env && $env['status'] !== 'draft' ? [$env, $r] : null;
    }

    /** @return array{0:array,1:array}|null */
    private function forToken(string $token): ?array
    {
        $r = $this->store->recipientByToken('token_hash', $token);
        if (!$r || !empty($r['user_id'])) {
            return null;
        }
        $env = $this->store->envelope((int) $r['envelope_id']);
        return $env && $env['status'] !== 'draft' ? [$env, $r] : null;
    }

    private function base(bool $public, string $key): array
    {
        $p = $public ? ['token' => $key] : ['rid' => (int) $key];
        $pre = $public ? 'signme.sign.public' : 'signme.sign.user';
        return [
            'pdfUrl' => $this->urls->linkToRoute($pre . 'File', $p),
            'consentUrl' => $this->urls->linkToRoute($pre . 'Consent', $p),
            'submitUrl' => $this->urls->linkToRoute($pre . 'Submit', $p),
            'declineUrl' => $this->urls->linkToRoute($pre . 'Decline', $p),
            'pageUrl' => $this->urls->linkToRoute($pre . 'Page', $p),
            'workerUrl' => $this->urls->linkTo('signme', 'js/vendor/pdf.worker.min.mjs'),
        ];
    }

    private function render(array $env, array $r, bool $public, string $key): Response
    {
        $owner = $this->envelopes->owner($env);
        $title = (string) $env['title'];
        if (!$this->envelopes->isActive($env, $r)) {
            $state = match (true) {
                $r['status'] === 'signed' && $env['status'] === 'completed' => 'completed',
                $r['status'] === 'signed' => 'signed',
                $r['status'] === 'declined' || $env['status'] === 'declined' => 'declined',
                $env['status'] === 'voided' => 'voided',
                $env['status'] === 'expired' => 'expired',
                default => 'waiting',
            };
            $params = [
                'state' => $state, 'env' => $env, 'r' => $r, 'owner' => $owner,
                'showUrl' => $public ? null : $this->urls->linkToRoute('signme.page.show', ['uid' => $env['uid']]),
            ];
            return $public ? $this->publicTemplate('sign_status', $params, $title) : $this->page('sign_status', $params);
        }

        $this->envelopes->markViewed($env, $r);
        $r = $this->store->recipient((int) $r['id']);
        $fields = $this->store->fieldsFor((int) $r['id']);
        Util::addScript('signme', 'signme-sign');
        $params = [
            'env' => $env, 'r' => $r, 'owner' => $owner,
            'config' => $this->base($public, $key) + [
                'name' => $r['name'],
                'consented' => (bool) $r['consent_at'],
                'fields' => array_map(fn($f) => [
                    'id' => (int) $f['id'], 'type' => $f['type'], 'page' => (int) $f['page'],
                    'x' => (float) $f['x'], 'y' => (float) $f['y'], 'w' => (float) $f['w'], 'h' => (float) $f['h'], 'required' => (bool) $f['required'],
                ], $fields),
            ],
        ];
        return $public
            ? $this->publicTemplate('sign', $params, $title, Http::STATUS_OK, true)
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

    private function doSubmit(?array $pair, bool $public, string $key): JSONResponse
    {
        if (!$pair) {
            return $this->fail(L::t('Not found'), Http::STATUS_NOT_FOUND);
        }
        [$env, $r] = $pair;
        $values = $this->request->getParam('fields');
        try {
            $this->envelopes->submit($env, $r, is_array($values) ? $values : []);
        } catch (\DomainException $e) {
            return $this->fail($e->getMessage(), $this->envelopes->isActive($env, $r) ? Http::STATUS_UNPROCESSABLE_ENTITY : Http::STATUS_CONFLICT);
        }
        return new JSONResponse(['ok' => true, 'redirect' => $this->base($public, $key)['pageUrl']]);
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

    private function doDecline(?array $pair, bool $public, string $key): JSONResponse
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
        return new JSONResponse(['ok' => true, 'redirect' => $this->base($public, $key)['pageUrl']]);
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
        return $pair ? $this->render($pair[0], $pair[1], false, (string) $rid) : $this->gone(false);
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
        return $this->doSubmit($this->forUser($rid), false, (string) $rid);
    }

    #[NoAdminRequired]
    public function userDecline(int $rid): JSONResponse
    {
        return $this->doDecline($this->forUser($rid), false, (string) $rid);
    }

    // ------------------------------------------------------ outside signers

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicPage(string $token): Response
    {
        $pair = $this->forToken($token);
        return $pair ? $this->render($pair[0], $pair[1], true, $token) : $this->gone(true);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicFile(string $token, int $download = 0): Response
    {
        $pair = $this->forToken($token);
        return $pair ? $this->original($pair[0], $pair[1], (bool) $download) : $this->gone(true);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicConsent(string $token): JSONResponse
    {
        return $this->doConsent($this->forToken($token));
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicSubmit(string $token): JSONResponse
    {
        return $this->doSubmit($this->forToken($token), true, $token);
    }

    #[PublicPage]
    #[BruteForceProtection(action: 'signme_token')]
    public function publicDecline(string $token): JSONResponse
    {
        return $this->doDecline($this->forToken($token), true, $token);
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
}
