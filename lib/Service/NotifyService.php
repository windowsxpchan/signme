<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCP\Activity\IManager as IActivityManager;
use OCP\IURLGenerator;
use OCP\IUserManager;
use OCP\Mail\IMailer;
use OCP\Notification\IManager as INotificationManager;
use Psr\Log\LoggerInterface;

/** Email, Nextcloud notifications and activity stream entries. */
class NotifyService
{
    public function __construct(
        private IMailer $mailer,
        private INotificationManager $notifications,
        private IActivityManager $activity,
        private IURLGenerator $urls,
        private IUserManager $users,
        private LoggerInterface $logger,
        private BrandingService $branding,
    ) {
    }

    public function url(string $route, array $params = []): string
    {
        return $this->urls->linkToRouteAbsolute('signme.' . $route, $params);
    }

    /** @throws \Throwable when the mail could not be handed over */
    public function mail(string $email, string $name, string $subject, string $text, ?string $link = null, ?string $button = null): void
    {
        $t = $this->mailer->createEMailTemplate('signme.message', []);
        $t->setSubject($subject);
        $t->addHeader();
        $t->addHeading($subject);
        foreach (preg_split('/\n{2,}/', trim($text)) as $para) {
            $t->addBodyText(htmlspecialchars($para), $para);
        }
        if ($link && $button) {
            $t->addBodyButton($button, $link);
        }
        $company = $this->branding->company();
        $t->addFooter($company !== '' ? L::t('Sent by %s using SignMe for Nextcloud', [$company]) : '');
        $m = $this->mailer->createMessage();
        $m->setTo([$email => $name]);
        if ($company !== '') {
            $m->setFrom([\OCP\Util::getDefaultEmailAddress('noreply') => $company]);
        }
        $m->useTemplate($t);
        $failed = $this->mailer->send($m);
        if ($failed) {
            throw new \RuntimeException('The mail server rejected ' . implode(', ', $failed));
        }
    }

    /** Best-effort mail: logs and returns false on failure. */
    public function tryMail(string $email, string $name, string $subject, string $text, ?string $link = null, ?string $button = null): bool
    {
        if ($email === '') {
            return false;
        }
        try {
            $this->mail($email, $name, $subject, $text, $link, $button);
            return true;
        } catch (\Throwable $e) {
            $this->logger->warning('SignMe mail failed', ['exception' => $e, 'app' => 'signme']);
            return false;
        }
    }

    /**
     * @param string $subject one of the subjects Notifier::prepare understands
     * @param string $objectId recipient id for sign requests, envelope uid otherwise
     */
    public function notify(string $userId, string $subject, string $objectType, string $objectId, array $params): void
    {
        try {
            $n = $this->notifications->createNotification();
            $n->setApp('signme')
                ->setUser($userId)
                ->setDateTime(new \DateTime())
                ->setObject($objectType, $objectId)
                ->setSubject($subject, $params);
            $this->notifications->notify($n);
        } catch (\Throwable $e) {
            $this->logger->warning('SignMe notification failed', ['exception' => $e, 'app' => 'signme']);
        }
    }

    /** Removes notifications about an object, e.g. a sign request once it is signed. */
    public function dismiss(string $objectType, string $objectId, ?string $userId = null): void
    {
        try {
            $n = $this->notifications->createNotification();
            $n->setApp('signme')->setObject($objectType, $objectId);
            if ($userId) {
                $n->setUser($userId);
            }
            $this->notifications->markProcessed($n);
        } catch (\Throwable) {
        }
    }

    public function activity(string $affectedUser, ?string $author, string $subject, array $params, array $env): void
    {
        try {
            $e = $this->activity->generateEvent();
            $e->setApp('signme')
                ->setType('signme')
                ->setAffectedUser($affectedUser)
                ->setSubject($subject, $params)
                ->setObject('signme_envelope', (int) $env['id'], (string) $env['title'])
                ->setLink($this->url('page.show', ['uid' => $env['uid']]))
                ->setTimestamp(time());
            if ($author) {
                $e->setAuthor($author);
            }
            $this->activity->publish($e);
        } catch (\Throwable $ex) {
            $this->logger->warning('SignMe activity failed', ['exception' => $ex, 'app' => 'signme']);
        }
    }

    public function displayName(string $uid): string
    {
        return $this->users->getDisplayName($uid) ?? $uid;
    }

    public function emailOf(string $uid): string
    {
        return (string) ($this->users->get($uid)?->getEMailAddress() ?? '');
    }
}
