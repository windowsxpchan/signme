<?php
declare(strict_types=1);

namespace OCA\SignMe\Activity;

use OCP\Activity\Exceptions\UnknownActivityException;
use OCP\Activity\IEvent;
use OCP\Activity\IProvider;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\L10N\IFactory;

class Provider implements IProvider
{
    public function __construct(private IFactory $l10n, private IURLGenerator $urls, private IUserManager $users)
    {
    }

    public function parse($language, IEvent $event, ?IEvent $previousEvent = null): IEvent
    {
        if ($event->getApp() !== 'signme') {
            throw new UnknownActivityException();
        }
        $l = $this->l10n->get('signme', $language);
        $p = $event->getSubjectParameters();
        $doc = ['type' => 'highlight', 'id' => (string) $event->getObjectId(), 'name' => (string) ($p['title'] ?? ''), 'link' => $event->getLink()];
        $user = function (?string $uid): array {
            $uid = (string) $uid;
            return ['type' => 'user', 'id' => $uid, 'name' => $this->users->getDisplayName($uid) ?? $uid];
        };
        $name = ['type' => 'highlight', 'id' => 'name', 'name' => (string) ($p['name'] ?? '')];

        [$text, $params] = match ($event->getSubject()) {
            'envelope_sent' => [$l->t('You sent {document} for signature'), ['document' => $doc]],
            'request_received' => [$l->t('{user} asked you to sign {document}'), ['user' => $user($p['sender'] ?? $event->getAuthor()), 'document' => $doc]],
            'you_signed' => [$l->t('You signed {document}'), ['document' => $doc]],
            'recipient_signed' => [$l->t('{name} signed {document}'), ['name' => $name, 'document' => $doc]],
            'recipient_declined' => [$l->t('{name} declined to sign {document}'), ['name' => $name, 'document' => $doc]],
            'envelope_expired' => [$l->t('{document} expired before everyone signed'), ['document' => $doc]],
            'envelope_completed' => [$l->t('Everyone has signed {document}'), ['document' => $doc]],
            default => throw new UnknownActivityException(),
        };
        $plain = $text;
        foreach ($params as $k => $v) {
            $plain = str_replace('{' . $k . '}', $v['name'], $plain);
        }
        $event->setRichSubject($text, $params);
        $event->setParsedSubject($plain);
        $event->setIcon($this->urls->getAbsoluteURL($this->urls->imagePath('signme', 'app-dark.svg')));
        return $event;
    }
}
