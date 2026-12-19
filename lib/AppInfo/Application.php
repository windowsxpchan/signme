<?php
declare(strict_types=1);

namespace OCA\SignMe\AppInfo;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCA\SignMe\Dashboard\PendingWidget;
use OCA\SignMe\Listener\LoadFilesScripts;
use OCA\SignMe\Listener\UserDeleted;
use OCA\SignMe\Notification\Notifier;
use OCA\SignMe\Search\EnvelopeSearch;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\User\Events\UserDeletedEvent;

class Application extends App implements IBootstrap
{
    public const APP_ID = 'signme';

    public function __construct(array $urlParams = [])
    {
        parent::__construct(self::APP_ID, $urlParams);
    }

    public function register(IRegistrationContext $context): void
    {
        $context->registerNotifierService(Notifier::class);
        $context->registerDashboardWidget(PendingWidget::class);
        $context->registerSearchProvider(EnvelopeSearch::class);
        $context->registerEventListener(LoadAdditionalScriptsEvent::class, LoadFilesScripts::class);
        $context->registerEventListener(UserDeletedEvent::class, UserDeleted::class);
    }

    public function boot(IBootContext $context): void
    {
    }
}
