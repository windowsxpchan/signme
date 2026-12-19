<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

/** Validates and normalises an adopted signature: drawn strokes or typed text. */
final class SignatureData
{
    public static function normalize(mixed $v): ?array
    {
        if (!is_array($v)) {
            return null;
        }
        $kind = $v['kind'] ?? '';
        if ($kind === 'type') {
            $text = trim((string) ($v['text'] ?? ''));
            if ($text === '' || strlen($text) > 120 || !preg_match('//u', $text)) {
                return null;
            }
            return ['kind' => 'type', 'text' => $text];
        }
        if ($kind !== 'draw' || !is_array($v['strokes'] ?? null)) {
            return null;
        }
        $out = [];
        $total = 0;
        foreach (array_slice($v['strokes'], 0, 400) as $stroke) {
            if (!is_array($stroke)) {
                continue;
            }
            $pts = [];
            foreach ($stroke as $p) {
                if (!is_array($p) || count($p) < 2 || !is_numeric($p[0]) || !is_numeric($p[1])) {
                    continue;
                }
                $x = (float) $p[0];
                $y = (float) $p[1];
                if (!is_finite($x) || !is_finite($y) || abs($x) > 10000 || abs($y) > 10000) {
                    continue;
                }
                $pts[] = [round($x, 1), round($y, 1)];
                if (++$total > 20000) {
                    return null;
                }
            }
            if ($pts) {
                $out[] = $pts;
            }
        }
        if ($total < 2) {
            return null;
        }
        return ['kind' => 'draw', 'strokes' => $out];
    }

    /** Small inline SVG for web views. */
    public static function svg(?array $sig, int $width = 180, int $height = 56): string
    {
        if (!$sig) {
            return '';
        }
        if ($sig['kind'] === 'type') {
            return '<span class="signme-typed" style="font-size:' . (int) ($height * 0.5) . 'px">' . Util::h($sig['text']) . '</span>';
        }
        $xs = $ys = [];
        $d = '';
        foreach ($sig['strokes'] as $st) {
            foreach ($st as $i => [$x, $y]) {
                $xs[] = $x;
                $ys[] = $y;
                $d .= ($i ? 'L' : 'M') . $x . ' ' . $y . ' ';
            }
        }
        $minX = min($xs) - 3;
        $minY = min($ys) - 3;
        $w = max(max($xs) - $minX + 3, 1);
        $h = max(max($ys) - $minY + 3, 1);
        return sprintf('<svg class="signme-sig" width="%d" height="%d" viewBox="%s %s %s %s" preserveAspectRatio="xMidYMid meet"><path d="%s" fill="none" stroke="#0d1a73" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/></svg>',
            $width, $height, $minX, $minY, $w, $h, Util::h(trim($d)));
    }
}
