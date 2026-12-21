<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

/** Small helpers for templates. */
final class View
{
    public static function envStatus(string $status): string
    {
        return match ($status) {
            'draft' => L::t('Draft'),
            'sent' => L::t('Waiting for signatures'),
            'completed' => L::t('Completed'),
            'declined' => L::t('Declined'),
            'voided' => L::t('Voided'),
            'expired' => L::t('Expired'),
            default => $status,
        };
    }

    public static function recipientStatus(string $status): string
    {
        return match ($status) {
            'created' => L::t('Not sent yet'),
            'sent' => L::t('Notified'),
            'viewed' => L::t('Viewed'),
            'signed' => L::t('Signed'),
            'declined' => L::t('Declined'),
            default => $status,
        };
    }

    public static function badge(string $status, bool $recipient = false): string
    {
        $label = $recipient ? self::recipientStatus($status) : self::envStatus($status);
        return '<span class="badge ' . Util::h($status) . '">' . Util::h($label) . '</span>';
    }

    public static function json(array $data): string
    {
        return (string) json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function date(?string $t): string
    {
        return L::date($t);
    }

    public static function time(?string $t): string
    {
        return L::time($t);
    }

    /** Inline CSS variables for the organisation colour on pages signers see (empty when none is set). */
    public static function brandStyle(?array $brand): string
    {
        $c = (string) ($brand['color'] ?? '');
        return preg_match('/^#[0-9a-f]{6}$/', $c) ? "--sm-brand: $c; --sm-brand-text: {$brand['textColor']}; --signme-accent: $c; --color-primary-element: $c; --color-primary-element-hover: $c; --color-primary-element-text: {$brand['textColor']}" : '';
    }
}
