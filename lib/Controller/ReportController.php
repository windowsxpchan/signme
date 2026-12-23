<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\AccessService;
use OCA\SignMe\Service\L;
use OCA\SignMe\Service\ReportService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Http\TemplateResponse;
use OCP\IRequest;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserSession;

/** Sending statistics, for one's own envelopes or (for overseers) everyone's. */
class ReportController extends Controller
{
    use PageHelpers;

    public function __construct(
        IRequest $request,
        private IUserSession $session,
        private ReportService $reports,
        private AccessService $access,
        private IURLGenerator $urls,
    ) {
        parent::__construct('signme', $request);
    }

    private function me(): IUser
    {
        return $this->session->getUser();
    }

    private static function range(string $r): string
    {
        return in_array($r, ReportService::RANGES, true) ? $r : '90';
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function index(string $range = '90', string $scope = 'mine'): TemplateResponse
    {
        $me = $this->me();
        $range = self::range($range);
        $canOversee = $this->access->canOversee($me);
        $scope = $scope === 'all' && $canOversee ? 'all' : 'mine';
        return $this->page('reports', [
            'range' => $range,
            'scope' => $scope,
            'canOversee' => $canOversee,
            'report' => $this->reports->summary($this->reports->owners($me, $scope), $range),
        ]);
    }

    #[NoAdminRequired]
    #[NoCSRFRequired]
    public function export(string $range = '90', string $scope = 'mine'): Response
    {
        $me = $this->me();
        $range = self::range($range);
        $scope = $scope === 'all' && $this->access->canOversee($me) ? 'all' : 'mine';
        $csv = $this->reports->csv($this->reports->owners($me, $scope), $range);
        $r = new DataDownloadResponse($csv, 'signme-report-' . $scope . '-' . ($range === 'all' ? 'all' : $range . 'd') . '-' . gmdate('Y-m-d') . '.csv', 'text/csv; charset=utf-8');
        $r->addHeader('Cache-Control', 'private, no-store');
        return $r;
    }
}
