<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

final class Util
{
    public static function now(): string
    {
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    public static function fmtTime(?string $t): string
    {
        return $t ? gmdate('M j, Y g:i A', (int) strtotime($t)) . ' UTC' : '—';
    }

    public static function randomId(int $bytes = 10): string
    {
        return bin2hex(random_bytes($bytes));
    }

    public static function clientIp(): string
    {
        return (string) \OCP\Server::get(\OCP\IRequest::class)->getRemoteAddress();
    }

    public static function userAgent(): string
    {
        return substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 400);
    }

    public static function h(?string $s): string
    {
        return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
