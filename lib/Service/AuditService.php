<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Db\Store;

/**
 * Append-only, hash-chained audit trail. Each event's hash covers the previous
 * event's hash, so editing or deleting any row breaks the chain.
 */
class AuditService
{
    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    public const LABELS = [
        'created' => 'Envelope created',
        'sent' => 'Envelope sent',
        'email_sent' => 'Signing request emailed',
        'notified' => 'Signing request sent in Nextcloud',
        'email_failed' => 'Email delivery failed',
        'reminder_sent' => 'Reminder sent',
        'viewed' => 'Document viewed',
        'consent' => 'Consented to electronic signing',
        'signed' => 'Document signed',
        'declined' => 'Signing declined',
        'voided' => 'Envelope voided',
        'completed' => 'Envelope completed',
        'sealed' => 'Signed PDF generated',
        'seal_failed' => 'Signed PDF generation failed',
        'digitally_sealed' => 'PDF digitally sealed',
        'unlocked' => 'PDF unlocked',
        'expired' => 'Envelope expired',
        'timestamped' => 'Trusted timestamp added',
        'timestamp_failed' => 'Trusted timestamp failed',
        'digital_seal_failed' => 'Digital seal not applied',
        'saved_to_files' => 'Signed PDF saved to Files',
        'transferred' => 'Envelope reassigned',
        'reassigned' => 'Signer changed',
        'in_person_ready' => 'Ready for in-person signing',
        'access_code_ok' => 'Access code accepted',
        'access_locked' => 'Locked after wrong access codes',
    ];

    public function __construct(private Store $store)
    {
    }

    public function log(int $envelopeId, ?int $recipientId, string $event, string $detail): void
    {
        $web = PHP_SAPI !== 'cli';
        $row = [
            'envelope_id' => $envelopeId,
            'recipient_id' => $recipientId,
            'event' => $event,
            'detail' => $detail,
            'ip' => $web ? Util::clientIp() : '',
            'user_agent' => $web ? Util::userAgent() : '',
            'created_at' => Util::now(),
            'prev_hash' => $this->store->lastAuditHash($envelopeId) ?? self::GENESIS,
        ];
        $row['hash'] = self::hash($row);
        $this->store->insert(Store::A, $row);
    }

    private static function hash(array $r): string
    {
        return hash('sha256', implode("\x1f", [
            $r['prev_hash'], $r['envelope_id'], $r['recipient_id'] ?? '', $r['event'], $r['detail'], $r['ip'] ?? '', $r['user_agent'] ?? '', $r['created_at'],
        ]));
    }

    public function events(int $envelopeId): array
    {
        return $this->store->auditEvents($envelopeId);
    }

    public function verify(int $envelopeId): bool
    {
        $prev = self::GENESIS;
        foreach ($this->events($envelopeId) as $e) {
            if ($e['prev_hash'] !== $prev || !hash_equals((string) $e['hash'], self::hash($e))) {
                return false;
            }
            $prev = $e['hash'];
        }
        return true;
    }

    public static function label(string $event): string
    {
        return self::LABELS[$event] ?? $event;
    }
    /** The event name in the reader's language, for pages (records keep the English label). */
    public static function labelL(string $event): string
    {
        return match ($event) {
            'created' => L::t('Envelope created'),
            'sent' => L::t('Envelope sent'),
            'email_sent' => L::t('Signing request emailed'),
            'notified' => L::t('Signing request sent in Nextcloud'),
            'email_failed' => L::t('Email delivery failed'),
            'reminder_sent' => L::t('Reminder sent'),
            'viewed' => L::t('Document viewed'),
            'consent' => L::t('Consented to electronic signing'),
            'signed' => L::t('Document signed'),
            'declined' => L::t('Signing declined'),
            'voided' => L::t('Envelope voided'),
            'completed' => L::t('Envelope completed'),
            'sealed' => L::t('Signed PDF generated'),
            'seal_failed' => L::t('Signed PDF generation failed'),
            'digitally_sealed' => L::t('PDF digitally sealed'),
            'unlocked' => L::t('PDF unlocked'),
            'expired' => L::t('Envelope expired'),
            'timestamped' => L::t('Trusted timestamp added'),
            'timestamp_failed' => L::t('Trusted timestamp failed'),
            'digital_seal_failed' => L::t('Digital seal not applied'),
            'saved_to_files' => L::t('Signed PDF saved to Files'),
            'transferred' => L::t('Envelope reassigned'),
            'reassigned' => L::t('Signer changed'),
            'in_person_ready' => L::t('Ready for in-person signing'),
            'access_code_ok' => L::t('Access code accepted'),
            'access_locked' => L::t('Locked after wrong access codes'),
            default => $event,
        };
    }
}
