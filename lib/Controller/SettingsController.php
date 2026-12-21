<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\L;
use OCA\SignMe\Service\AccessService;
use OCA\SignMe\Service\BrandingService;
use OCA\SignMe\Service\SealException;
use OCA\SignMe\Service\SealService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Admin-only (no NoAdminRequired attribute). */
class SettingsController extends Controller
{
    public function __construct(IRequest $request, private AccessService $access, private SealService $seal, private BrandingService $branding)
    {
        parent::__construct('signme', $request);
    }

    public function save(array $senderGroups = [], array $oversightGroups = [], bool $allowExternal = true, int $remindDays = 3, int $expireDays = 0): JSONResponse
    {
        try {
            $this->access->saveDefaults($remindDays, $expireDays);
        } catch (\InvalidArgumentException $e) {
            return new JSONResponse(['ok' => false, 'error' => $e->getMessage()], 400);
        }
        $this->access->save($senderGroups, $oversightGroups, $allowExternal);
        return new JSONResponse(['ok' => true]);
    }

    public function branding(string $company = '', string $color = ''): JSONResponse
    {
        try {
            $this->branding->save($company, $color);
        } catch (\DomainException $e) {
            return new JSONResponse(['ok' => false, 'error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new JSONResponse(['ok' => true] + $this->branding->forPage());
    }

    public function brandingLogo(): JSONResponse
    {
        $up = $this->request->getUploadedFile('logo');
        if (!is_array($up) || ($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name']) || $up['size'] > 512 * 1024) {
            return new JSONResponse(['ok' => false, 'error' => L::t('Choose a PNG or JPEG image of up to 512 KB.')], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        try {
            $this->branding->setLogo((string) file_get_contents($up['tmp_name']));
        } catch (\DomainException $e) {
            return new JSONResponse(['ok' => false, 'error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new JSONResponse(['ok' => true] + $this->branding->forPage());
    }

    public function brandingLogoDelete(): JSONResponse
    {
        $this->branding->removeLogo();
        return new JSONResponse(['ok' => true] + $this->branding->forPage());
    }

    /** Switch seal mode; "regenerate" replaces the self-signed certificate. */
    public function sealMode(string $mode, bool $regenerate = false): JSONResponse
    {
        try {
            if ($mode === 'self' && ($regenerate || $this->seal->info('self') === null)) {
                $this->seal->generate();
            }
            $this->seal->setMode($mode);
        } catch (SealException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new JSONResponse(['ok' => true, 'mode' => $this->seal->mode(), 'info' => $this->seal->info()]);
    }

    public function timestamp(bool $enabled = false, string $url = ''): JSONResponse
    {
        try {
            $test = $this->seal->setTsa($enabled, $url);
        } catch (SealException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new JSONResponse(['ok' => true, 'url' => $this->seal->tsaUrl(), 'test' => $test]);
    }

    public function sealUpload(string $password = ''): JSONResponse
    {
        $up = $this->request->getUploadedFile('p12');
        if (!is_array($up) || ($up['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($up['tmp_name'])) {
            return new JSONResponse(['error' => L::t('Choose a .p12 or .pfx file.')], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        if ($up['size'] > 1024 * 1024) {
            return new JSONResponse(['error' => L::t('That file is too large to be a certificate.')], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        try {
            $this->seal->import((string) file_get_contents($up['tmp_name']), $password);
        } catch (SealException $e) {
            return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
        }
        return new JSONResponse(['ok' => true, 'mode' => $this->seal->mode(), 'info' => $this->seal->info()]);
    }
}