<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\L;
use OCA\SignMe\Service\FileService;
use OCA\SignMe\Service\VerifyService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUserSession;

/** Anyone can check whether a PDF is an unmodified completed document. */
class VerifyController extends Controller
{
    use PageHelpers;

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private VerifyService $verify,
        private FileService $files,
        private IURLGenerator $urls,
    ) {
        parent::__construct('signme', $request);
    }

    private function view(array $params, int $status = Http::STATUS_OK): Response
    {
        $params += ['result' => null, 'postUrl' => $this->urls->linkToRoute('signme.verify.upload')];
        return $this->session->isLoggedIn()
            ? $this->page('verify', $params, $status)
            : $this->publicTemplate('verify', $params, L::t('Verify a signed document'), $status);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function form(): Response
    {
        return $this->view([]);
    }

    #[PublicPage]
    #[AnonRateLimit(limit: 20, period: 300)]
    public function upload(): Response
    {
        $up = $this->request->getUploadedFile('file');
        if (!is_array($up) || ($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
            return $this->view(['error' => 'Choose a PDF to check.'], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        if ($up['size'] > FileService::MAX_BYTES) {
            return $this->view(['error' => 'That file is larger than 25 MB.'], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        $result = $this->verify->check((string) file_get_contents($up['tmp_name']));
        // The uploaded file is never stored.
        return $this->view(['result' => $result, 'fileName' => basename((string) $up['name'])]);
    }

    /** Verifies a PDF from the user's Files; used by the Files action. */
    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function file(int $fileId): JSONResponse
    {
        $user = $this->session->getUser();
        $file = $user ? $this->files->userPdf($user->getUID(), $fileId) : null;
        if (!$file) {
            return $this->fail(L::t('That PDF could not be found in your Files.'), Http::STATUS_NOT_FOUND);
        }
        if ($file->getSize() > FileService::MAX_BYTES * 2) {
            return $this->fail(L::t('That file is too large to check.'));
        }
        $summary = $this->verify->summary($this->verify->check($file->getContent()));
        if (isset($summary['envelopeId'])) {
            $summary['url'] = $this->urls->linkToRoute('signme.page.show', ['uid' => $summary['envelopeId']]);
        }
        return new JSONResponse(['ok' => true] + $summary);
    }
}
