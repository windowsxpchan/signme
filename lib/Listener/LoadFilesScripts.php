<?php
declare(strict_types=1);

namespace OCA\SignMe\Listener;

use OCA\Files\Event\LoadAdditionalScriptsEvent;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\Util;

/** Adds "Request signatures" and "Verify signature" to PDFs in Files. @template-implements IEventListener<Event> */
class LoadFilesScripts implements IEventListener
{
    public function handle(Event $event): void
    {
        if (!$event instanceof LoadAdditionalScriptsEvent) {
            return;
        }
        Util::addInitScript('signme', 'signme-files');
        Util::addStyle('signme', 'signme-files');
    }
}
