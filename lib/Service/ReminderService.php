<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Db\Store;
use Psr\Log\LoggerInterface;

/** Scheduled reminders and expiry, run by the hourly background job. */
class ReminderService
{
    /** Automatic reminders per recipient, so a forgotten envelope doesn't nag forever. */
    public const MAX_REMINDERS = 10;
    public const REMIND_CHOICES = [0, 1, 2, 3, 7];
    public const EXPIRE_CHOICES = [0, 7, 14, 30, 60, 90];

    public function __construct(private Store $store, private EnvelopeService $envelopes, private LoggerInterface $logger)
    {
    }

    /** @return array{expired: int, reminded: int} */
    public function run(int $now): array
    {
        $expired = 0;
        $reminded = 0;
        $nowIso = gmdate('Y-m-d\TH:i:s\Z', $now);
        foreach ($this->store->envelopesWithStatus('sent') as $env) {
            try {
                if (!empty($env['expires_at']) && $env['expires_at'] <= $nowIso) {
                    if ($this->envelopes->expire($env)) {
                        $expired++;
                    }
                    continue;
                }
                $days = (int) $env['remind_days'];
                if ($days <= 0) {
                    continue;
                }
                foreach ($this->envelopes->recipients((int) $env['id']) as $r) {
                    if ((int) $r['reminders_sent'] >= self::MAX_REMINDERS || !empty($r['in_person']) || !$this->envelopes->isActive($env, $r)) {
                        continue;
                    }
                    $last = strtotime((string) $r['sent_at']);
                    if ($last === false || $now - $last < $days * 86400 - 300) {
                        continue;
                    }
                    // Don't send a reminder in the last few hours before the envelope expires.
                    if (!empty($env['expires_at']) && strtotime($env['expires_at']) - $now < 6 * 3600) {
                        continue;
                    }
                    $this->envelopes->invite($env, $r, true, true);
                    $reminded++;
                }
            } catch (\Throwable $e) {
                $this->logger->error('SignMe: scheduled reminder failed for envelope ' . $env['uid'], ['exception' => $e, 'app' => 'signme']);
            }
        }
        return ['expired' => $expired, 'reminded' => $reminded];
    }

    public static function remindLabel(int $days): string
    {
        return match ($days) {
            0 => 'Off',
            1 => 'Every day',
            7 => 'Every week',
            default => "Every $days days",
        };
    }

    public static function expireLabel(int $days): string
    {
        return $days === 0 ? 'Never' : "$days days after sending";
    }
    /** Translated labels for pages. */
    public static function remindLabelL(int $days): string
    {
        return match ($days) {
            0 => L::t('Off'),
            1 => L::t('Every day'),
            7 => L::t('Every week'),
            default => L::n('Every %n day', 'Every %n days', $days),
        };
    }

    public static function expireLabelL(int $days): string
    {
        return $days === 0 ? L::t('Never') : L::n('%n day after sending', '%n days after sending', $days);
    }
}
