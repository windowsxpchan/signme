<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCP\IDateTimeFormatter;
use OCP\IL10N;
use OCP\L10N\IFactory;
use OCP\Server;

/**
 * Translations. Strings are English source text: L::t('Sign in order'), with %s or %1$s
 * placeholders, and L::n('%n page', '%n pages', $count) for plurals.
 * L::in() renders something (an email) in another person's language.
 * Records that are evidence (audit trail details, the certificate of completion) stay English.
 */
final class L
{
    private static ?IL10N $l = null;

    public static function l(): IL10N
    {
        return self::$l ??= Server::get(IFactory::class)->get('signme');
    }

    public static function t(string $text, array $params = []): string
    {
        return self::l()->t($text, $params);
    }

    public static function n(string $singular, string $plural, int $count, array $params = []): string
    {
        return self::l()->n($singular, $plural, $count, $params);
    }

    /** Runs $fn with translations in $lang (null: the current language). */
    public static function in(?string $lang, callable $fn): mixed
    {
        if ($lang === null || $lang === '') {
            return $fn();
        }
        $prev = self::$l;
        self::$l = Server::get(IFactory::class)->get('signme', $lang);
        try {
            return $fn();
        } finally {
            self::$l = $prev;
        }
    }

    /** Language code for a Nextcloud user ('' when unknown). */
    public static function langOf(?string $uid): string
    {
        if (!$uid) {
            return '';
        }
        $user = Server::get(\OCP\IUserManager::class)->get($uid);
        return $user ? Server::get(IFactory::class)->getUserLanguage($user) : '';
    }

    /** Localised date and time, e.g. for pages and emails. */
    public static function time(?string $t): string
    {
        if (!$t) {
            return '—';
        }
        return Server::get(IDateTimeFormatter::class)->formatDateTime((int) strtotime($t), 'medium', 'short', null, self::l());
    }

    public static function date(?string $t): string
    {
        if (!$t) {
            return '—';
        }
        return Server::get(IDateTimeFormatter::class)->formatDate((int) strtotime($t), 'medium', null, self::l());
    }
}
