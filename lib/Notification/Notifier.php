<?php
declare(strict_types=1);

namespace OCA\SignMe\Notification;

use OCA\SignMe\Db\Store;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use OCP\Notification\AlreadyProcessedException;
use OCP\Notification\INotification;
use OCP\Notification\INotifier;
use OCP\Notification\UnknownNotificationException;

class Notifier implements INotifier
{
    public function __construct(
        private IFactory $l10n,
        private IURLGenerator $urls,
        private IUserManager $users,
        private Store $store,
    ) {
    }

    public function getID(): string
    {
        return 'signme';
    }

    public function getName(): string
    {
        return $this->l10n->get('signme')->t('Signatures');
    }

    public function prepare(INotification $n, string $languageCode): INotification
    {
        if ($n->getApp() !== 'signme') {
            throw new UnknownNotificationException();
        }
        $l = $this->l10n->get('signme', $languageCode);
        $p = $n->getSubjectParameters();
        $title = (string) ($p['title'] ?? '');
        $doc = ['type' => 'highlight', 'id' => (string) $n->getObjectId(), 'name' => $title];
        $n->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath('signme', 'app-dark.svg')));

        switch ($n->getSubject()) {
            case 'sign_request':
            case 'sign_reminder':
                $r = $this->store->recipient((int) $n->getObjectId());
                $env = $r ? $this->store->envelope((int) $r['envelope_id']) : null;
                if (!$r || !$env || $env['status'] !== 'sent' || !in_array($r['status'], ['sent', 'viewed'], true)) {
                    throw new AlreadyProcessedException();
                }
                $sender = (string) ($p['sender'] ?? $env['owner_uid']);
                $senderName = $this->users->getDisplayName($sender) ?? $sender;
                $link = $this->urls->linkToRouteAbsolute('signme.sign.userPage', ['rid' => (int) $r['id']]);
                $text = $n->getSubject() === 'sign_reminder'
                    ? $l->t('Reminder: {user} asked you to sign {document}')
                    : $l->t('{user} asked you to sign {document}');
                $n->setRichSubject($text, [
                    'user' => ['type' => 'user', 'id' => $sender, 'name' => $senderName],
                    'document' => $doc,
                ]);
                $n->setParsedSubject(str_replace(['{user}', '{document}'], [$senderName, $title], $text));
                $n->setLink($link);
                $action = $n->createAction();
                $action->setLabel('sign')->setParsedLabel($l->t('Review and sign'))->setLink($link, 'WEB')->setPrimary(true);
                $n->addParsedAction($action);
                return $n;

            case 'completed':
            case 'declined':
            case 'voided':
            case 'expired':
                $text = match ($n->getSubject()) {
                    'completed' => $l->t('Everyone has signed {document}'),
                    'declined' => $l->t('{name} declined to sign {document}'),
                    'voided' => $l->t('{document} was voided by the sender'),
                    'expired' => $l->t('{document} expired before everyone signed'),
                };
                $name = (string) ($p['name'] ?? '');
                $n->setRichSubject($text, ['document' => $doc] + ($name !== '' ? ['name' => ['type' => 'highlight', 'id' => 'name', 'name' => $name]] : []));
                $n->setParsedSubject(str_replace(['{document}', '{name}'], [$title, $name], $text));
                $n->setLink($this->urls->linkToRouteAbsolute('signme.page.show', ['uid' => (string) ($p['uid'] ?? $n->getObjectId())]));
                return $n;
        }
        throw new UnknownNotificationException();
    }
}
