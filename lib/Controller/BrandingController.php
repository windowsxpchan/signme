<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\BrandingService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\Response;
use OCP\IRequest;

/** The organisation's logo, shown on signing pages to people without an account. */
class BrandingController extends Controller
{
    public function __construct(IRequest $request, private BrandingService $branding)
    {
        parent::__construct('signme', $request);
    }

    #[PublicPage]
    #[NoCSRFRequired]
    public function logo(): Response
    {
        $logo = $this->branding->logo();
        if ($logo === null) {
            return new Response(Http::STATUS_NOT_FOUND);
        }
        [$bytes, $mime] = $logo;
        $r = new DataDisplayResponse($bytes, Http::STATUS_OK, ['Content-Type' => $mime]);
        $r->addHeader('X-Content-Type-Options', 'nosniff');
        $r->addHeader('Content-Disposition', 'inline; filename="logo"');
        $r->cacheFor(86400 * 30); // the URL carries a version, so a new logo gets a new URL
        return $r;
    }
}
