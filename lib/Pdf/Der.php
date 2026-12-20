<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/** Just enough DER (ASN.1) reading and writing for CMS signatures and RFC 3161 timestamps. */
final class Der
{
    /** @return array{0: int, 1: int, 2: int} tag, header length, content length of the element at $o */
    public static function header(string $d, int $o = 0): array
    {
        if ($o + 2 > strlen($d)) throw new PdfException('Truncated DER');
        $tag = ord($d[$o]);
        if (($tag & 0x1f) === 0x1f) throw new PdfException('Unsupported DER tag');
        $l = ord($d[$o + 1]);
        $head = 2;
        if ($l & 0x80) {
            $n = $l & 0x7f;
            if ($n < 1 || $n > 4 || $o + 2 + $n > strlen($d)) throw new PdfException('Bad DER length');
            $l = 0;
            for ($i = 0; $i < $n; $i++) $l = ($l << 8) | ord($d[$o + 2 + $i]);
            $head += $n;
        }
        if ($o + $head + $l > strlen($d)) throw new PdfException('Truncated DER');
        return [$tag, $head, $l];
    }

    /** The whole element (tag, length and content) starting at $o. */
    public static function element(string $d, int $o = 0): string
    {
        [, $h, $l] = self::header($d, $o);
        return substr($d, $o, $h + $l);
    }

    public static function tag(string $el): int
    {
        return ord($el[0]);
    }

    public static function content(string $el): string
    {
        [, $h, $l] = self::header($el);
        return substr($el, $h, $l);
    }

    /** @return list<string> the elements inside a constructed element */
    public static function children(string $el): array
    {
        $c = self::content($el);
        $out = [];
        for ($o = 0, $n = strlen($c); $o < $n;) {
            $e = self::element($c, $o);
            $out[] = $e;
            $o += strlen($e);
        }
        return $out;
    }

    public static function wrap(int $tag, string $content): string
    {
        $n = strlen($content);
        if ($n < 0x80) return chr($tag) . chr($n) . $content;
        $len = ltrim(pack('N', $n), "\0");
        return chr($tag) . chr(0x80 | strlen($len)) . $len . $content;
    }

    public static function seq(string ...$items): string
    {
        return self::wrap(0x30, implode('', $items));
    }

    public static function set(string ...$items): string
    {
        return self::wrap(0x31, implode('', $items));
    }

    public static function oid(string $dotted): string
    {
        $p = array_map('intval', explode('.', $dotted));
        $out = chr(40 * $p[0] + $p[1]);
        foreach (array_slice($p, 2) as $v) {
            $b = chr($v & 0x7f);
            while ($v >>= 7) $b = chr(0x80 | ($v & 0x7f)) . $b;
            $out .= $b;
        }
        return self::wrap(0x06, $out);
    }

    public static function oidString(string $el): string
    {
        $c = self::content($el);
        if ($c === '') return '';
        $parts = [intdiv(ord($c[0]), 40), ord($c[0]) % 40];
        $v = 0;
        for ($i = 1, $n = strlen($c); $i < $n; $i++) {
            $v = ($v << 7) | (ord($c[$i]) & 0x7f);
            if (!(ord($c[$i]) & 0x80)) {
                $parts[] = $v;
                $v = 0;
            }
        }
        return implode('.', $parts);
    }

    /** A non-negative INTEGER from big-endian bytes. */
    public static function uint(string $bytes): string
    {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || (ord($bytes[0]) & 0x80)) $bytes = "\0" . $bytes;
        return self::wrap(0x02, $bytes);
    }
}
