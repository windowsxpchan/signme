<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

/** Small helpers for templates. */
final class View
{
    public const ENV_STATUS = ['draft' => 'Draft', 'sent' => 'Waiting for signatures', 'completed' => 'Completed', 'declined' => 'Declined', 'voided' => 'Voided', 'expired' => 'Expired'];
    public const REC_STATUS = ['created' => 'Not sent yet', 'sent' => 'Notified', 'viewed' => 'Viewed', 'signed' => 'Signed', 'declined' => 'Declined'];

    public static function badge(string $status, bool $recipient = false): string
    {
        $label = ($recipient ? self::REC_STATUS : self::ENV_STATUS)[$status] ?? $status;
        return '<span class="badge ' . Util::h($status) . '">' . Util::h($label) . '</span>';
    }

    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function date(?string $t): string
    {
        return $t ? gmdate('M j, Y', (int) strtotime($t)) : '—';
    }
}
