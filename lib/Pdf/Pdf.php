<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;


final class Pdf
{
    public static function serialize(mixed $v): string
    {
        if ($v === null) return 'null';
        if ($v === true) return 'true';
        if ($v === false) return 'false';
        if (is_int($v)) return (string) $v;
        if (is_float($v)) return self::num($v);
        if ($v instanceof PdfName) return self::name($v->name);
        if ($v instanceof PdfString) return $v->hex ? '<' . bin2hex($v->value) . '>' : self::literal($v->value);
        if ($v instanceof PdfRef) return $v->num . ' ' . $v->gen . ' R';
        if ($v instanceof PdfKeyword) return $v->word;
        if (is_array($v)) return '[' . implode(' ', array_map([self::class, 'serialize'], $v)) . ']';
        if ($v instanceof PdfDict) {
            $s = '<<';
            foreach ($v->e as $k => $x) {
                $s .= self::name((string) $k) . ' ' . self::serialize($x) . "\n";
            }
            return $s . '>>';
        }
        if ($v instanceof PdfStream) {
            $d = new PdfDict($v->dict->e);
            $d->set('Length', strlen($v->data));
            return self::serialize($d) . "\nstream\n" . $v->data . "\nendstream";
        }
        throw new PdfException('Cannot serialize value of type ' . get_debug_type($v));
    }

    public static function num(float|int $n): string
    {
        if (is_int($n)) return (string) $n;
        if (!is_finite($n)) return '0';
        $s = rtrim(rtrim(number_format($n, 4, '.', ''), '0'), '.');
        return ($s === '' || $s === '-0') ? '0' : $s;
    }

    public static function name(string $n): string
    {
        $out = '/';
        $len = strlen($n);
        for ($i = 0; $i < $len; $i++) {
            $c = $n[$i];
            $o = ord($c);
            $out .= ($o < 0x21 || $o > 0x7e || strpos('()<>[]{}/%#', $c) !== false) ? sprintf('#%02X', $o) : $c;
        }
        return $out;
    }

    public static function literal(string $bytes): string
    {
        return '(' . strtr($bytes, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)', "\r" => '\\r', "\n" => '\\n']) . ')';
    }
}
