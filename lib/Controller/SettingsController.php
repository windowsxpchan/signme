<?php
declare(strict_types=1);

namespace OCA\SignMe\Controller;

use OCA\SignMe\Service\AccessService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\JSONResponse;
use OCP\IRequest;

/** Admin-only (no NoAdminRequired attribute). */
class SettingsController extends Controller
{
    public function __construct(IRequest $request, private AccessService $access)
    {
        parent::__construct('signme', $request);
    }

    public function save(array $senderGroups = [], array $oversightGroups = [], bool $allowExternal = true): JSONResponse
    {
        $this->access->save($senderGroups, $oversightGroups, $allowExternal);
        return new JSONResponse(['ok' => true]);
    }
}
