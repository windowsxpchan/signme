<?php
declare(strict_types=1);

namespace OCA\SignMe\Listener;

use OCA\SignMe\Db\Store;
use OCA\SignMe\Service\EnvelopeService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * When an account is deleted: its drafts go, envelopes still out for signature are voided
 * so signers are not left waiting, and finished records are kept for the audit trail.
 *
 * @template-implements IEventListener<Event>
 */
class UserDeleted implements IEventListener
{
    public function __construct(private Store $store, private EnvelopeService $envelopes, private \OCA\SignMe\Service\TemplateService $templates)
    {
    }

    public function handle(Event $event): void
    {
        if (!$event instanceof UserDeletedEvent) {
            return;
        }
        $uid = $event->getUser()->getUID();
        $this->store->deleteWebhooksOf($uid);
        foreach ($this->store->batches([$uid], 100000) as $b) {
            $this->store->deleteBatch((int) $b['id']);
        }
        foreach ($this->store->templatesOwnedBy($uid) as $t) {
            try {
                $this->templates->delete($t);
            } catch (\Throwable) {
            }
        }
        foreach ($this->store->envelopesOwnedBy($uid) as $env) {
            try {
                if ($env['status'] === 'draft') {
                    $this->envelopes->deleteDraft($env);
                } elseif ($env['status'] === 'sent') {
                    $this->envelopes->void($env, 'The sender\'s account was deleted.', 'the system');
                }
            } catch (\Throwable) {
            }
        }
    }
}
