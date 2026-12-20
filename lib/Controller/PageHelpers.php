<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\L;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\ContentSecurityPolicy;
use OCP\AppFramework\Http\DataDisplayResponse;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\Template\PublicTemplateResponse;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\Util;

/** Shared response helpers for SignMe controllers. */
trait PageHelpers
{
    /** A page inside the logged-in Nextcloud layout. */
    protected function page(string $template, array $params, int $status = Http::STATUS_OK, bool $pdf = false): TemplateResponse
    {
        Util::addStyle('signme', 'signme');
        $r = new TemplateResponse('signme', $template, $params + ['urls' => $this->urls]);
        $r->setStatus($status);
        if ($pdf) {
            $r->setContentSecurityPolicy(self::pdfCsp());
        }
        return $r;
    }

    /** A page in the public (guest) layout, for people without an account. */
    protected function publicTemplate(string $template, array $params, string $title, int $status = Http::STATUS_OK, bool $pdf = false): PublicTemplateResponse
    {
        Util::addStyle('signme', 'signme');
        $r = new PublicTemplateResponse('signme', $template, $params + ['urls' => $this->urls, 'public' => true]);
        $r->setHeaderTitle($title);
        $r->setFooterVisible(true);
        $r->setStatus($status);
        if ($pdf) {
            $r->setContentSecurityPolicy(self::pdfCsp());
        }
        return $r;
    }

    /** PDF.js renders in a same-origin module worker. */
    protected static function pdfCsp(): ContentSecurityPolicy
    {
        $csp = new ContentSecurityPolicy();
        $csp->addAllowedWorkerSrcDomain("'self'");
        $csp->addAllowedImageDomain('blob:');
        $csp->addAllowedFontDomain('data:');
        return $csp;
    }

    protected function fail(string $message, int $status = Http::STATUS_UNPROCESSABLE_ENTITY): JSONResponse
    {
        return new JSONResponse(['ok' => false, 'error' => $message], $status);
    }

    protected function notFound(): TemplateResponse
    {
        return $this->page('message', ['title' => L::t('Not found'), 'text' => L::t('This envelope does not exist, or you do not have access to it.')], Http::STATUS_NOT_FOUND);
    }

    protected function redirect(string $route, array $params = []): RedirectResponse
    {
        return new RedirectResponse($this->urls->linkToRoute($route, $params));
    }

    protected function pdf(string $bytes, string $name, bool $download): Response
    {
        if ($download) {
            $r = new DataDownloadResponse($bytes, $name, 'application/pdf');
        } else {
            $r = new DataDisplayResponse($bytes, Http::STATUS_OK, ['Content-Type' => 'application/pdf']);
        }
        $r->addHeader('Cache-Control', 'private, no-store');
        $r->addHeader('X-Content-Type-Options', 'nosniff');
        return $r;
    }
}
