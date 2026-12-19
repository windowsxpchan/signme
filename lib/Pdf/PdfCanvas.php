<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/**
 * Builds a PDF content stream. Coordinates are in points with the origin at the
 * bottom-left of the page *as displayed* (rotation is handled by PdfStamper).
 * Only the standard 14 fonts are used, so nothing has to be embedded.
 */
final class PdfCanvas
{
    public string $ops = '';
    /** @var array<string,string> resource name => base font */
    public array $fonts = [];

    private const RES = [
        'Helvetica' => 'SMF1', 'Helvetica-Bold' => 'SMF2', 'Helvetica-Oblique' => 'SMF3',
        'Times-BoldItalic' => 'SMF4', 'Courier' => 'SMF5', 'Times-Roman' => 'SMF6',
    ];

    /** Helvetica advance widths for bytes 32..126 (Adobe AFM). */
    private const HELV = [278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015,
        667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611,
        278, 278, 278, 469, 556, 333,
        556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500,
        334, 260, 334, 584];

    public function __construct(public readonly float $width, public readonly float $height) {}

    /** UTF-8 -> WinAnsi (CP1252), which the standard fonts use. */
    public static function encode(string $utf8): string
    {
        $utf8 = preg_replace('/[\x00-\x1F\x7F]/', ' ', $utf8) ?? '';
        $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $utf8);
        if ($s !== false) return $s;
        $out = '';
        foreach (preg_split('//u', $utf8, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $ch) {
            $c = @iconv('UTF-8', 'Windows-1252//TRANSLIT', $ch);
            $out .= ($c === false || $c === '') ? '?' : $c;
        }
        return $out;
    }

    public static function textWidth(string $font, float $size, string $utf8): float
    {
        $enc = self::encode($utf8);
        if ($font === 'Courier') return strlen($enc) * 0.6 * $size;
        $factor = match (true) {
            str_starts_with($font, 'Helvetica-Bold') => 1.05,
            str_starts_with($font, 'Times') => 0.93,
            default => 1.0,
        };
        $w = 0;
        $n = strlen($enc);
        for ($i = 0; $i < $n; $i++) {
            $o = ord($enc[$i]);
            $w += ($o >= 32 && $o <= 126) ? self::HELV[$o - 32] : 556;
        }
        return $w * $factor * $size / 1000;
    }

    /** Largest font size (<= $max) at which a single line fits in w x h. */
    public static function fitSize(string $font, string $text, float $w, float $h, float $max = 14, float $min = 4): float
    {
        $size = min($max, $h * 0.72);
        $tw = self::textWidth($font, 1, $text);
        if ($tw > 0) $size = min($size, $w / $tw);
        return max($min, $size);
    }

    /** @return list<string> */
    public static function wrap(string $font, float $size, string $text, float $maxW): array
    {
        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [''] as $para) {
            $line = '';
            foreach (preg_split('/ +/', $para) ?: [] as $word) {
                $try = $line === '' ? $word : "$line $word";
                if (self::textWidth($font, $size, $try) <= $maxW) {
                    $line = $try;
                    continue;
                }
                if ($line !== '') $lines[] = $line;
                $line = $word;
                while ($line !== '' && self::textWidth($font, $size, $line) > $maxW) { // break very long words
                    $chars = preg_split('//u', $line, -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $cut = '';
                    while ($chars && self::textWidth($font, $size, $cut . $chars[0]) <= $maxW) $cut .= array_shift($chars);
                    if ($cut === '') $cut = (string) array_shift($chars);
                    $lines[] = $cut;
                    $line = implode('', $chars);
                }
            }
            $lines[] = $line;
        }
        return $lines;
    }

    private function font(string $base): string
    {
        $res = self::RES[$base] ?? throw new PdfException("Unknown font $base");
        $this->fonts[$res] = $base;
        return $res;
    }

    private static function rgb(array $c): string
    {
        return Pdf::num($c[0]) . ' ' . Pdf::num($c[1]) . ' ' . Pdf::num($c[2]);
    }

    public function text(string $font, float $size, float $x, float $y, string $utf8, array $rgb = [0, 0, 0]): void
    {
        $res = $this->font($font);
        $this->ops .= sprintf("BT %s rg /%s %s Tf %s %s Td %s Tj ET\n",
            self::rgb($rgb), $res, Pdf::num($size), Pdf::num($x), Pdf::num($y), Pdf::literal(self::encode($utf8)));
    }

    public function rect(float $x, float $y, float $w, float $h, ?array $fill = null, ?array $stroke = null, float $lw = 0.5): void
    {
        if (!$fill && !$stroke) return;
        $s = 'q ';
        if ($fill) $s .= self::rgb($fill) . ' rg ';
        if ($stroke) $s .= self::rgb($stroke) . ' RG ' . Pdf::num($lw) . ' w ';
        $s .= sprintf('%s %s %s %s re ', Pdf::num($x), Pdf::num($y), Pdf::num($w), Pdf::num($h));
        $s .= ($fill && $stroke) ? 'B' : ($fill ? 'f' : 'S');
        $this->ops .= $s . " Q\n";
    }

    public function line(float $x1, float $y1, float $x2, float $y2, array $rgb = [0, 0, 0], float $lw = 0.5): void
    {
        $this->ops .= sprintf("q %s RG %s w %s %s m %s %s l S Q\n", self::rgb($rgb), Pdf::num($lw),
            Pdf::num($x1), Pdf::num($y1), Pdf::num($x2), Pdf::num($y2));
    }

    public function clip(float $x, float $y, float $w, float $h): void
    {
        $this->ops .= sprintf("q %s %s %s %s re W n\n", Pdf::num($x), Pdf::num($y), Pdf::num($w), Pdf::num($h));
    }

    public function restore(): void
    {
        $this->ops .= "Q\n";
    }

    public function checkmark(float $x, float $y, float $w, float $h, array $rgb = [0.05, 0.1, 0.45]): void
    {
        $s = min($w, $h);
        $ox = $x + ($w - $s) / 2;
        $oy = $y + ($h - $s) / 2;
        $p = fn($a, $b) => Pdf::num($ox + $a * $s) . ' ' . Pdf::num($oy + $b * $s);
        $this->ops .= sprintf("q %s RG %s w 1 J 1 j %s m %s l %s l S Q\n", self::rgb($rgb), Pdf::num(max(0.8, $s * 0.12)),
            $p(0.18, 0.52), $p(0.42, 0.25), $p(0.84, 0.8));
    }

    /**
     * Draws hand-drawn signature strokes (canvas pixel coordinates, y down),
     * scaled to fit and centred in the box, as smooth vector curves.
     * @param list<list<array{0:float,1:float}>> $strokes
     */
    public function strokes(array $strokes, float $x, float $y, float $w, float $h, array $rgb = [0.05, 0.1, 0.45]): void
    {
        $minX = $minY = INF;
        $maxX = $maxY = -INF;
        foreach ($strokes as $st) foreach ($st as [$px, $py]) {
            $minX = min($minX, $px); $maxX = max($maxX, $px);
            $minY = min($minY, $py); $maxY = max($maxY, $py);
        }
        if (!is_finite($minX)) return;
        $sw = max($maxX - $minX, 1);
        $sh = max($maxY - $minY, 1);
        $scale = min(($w * 0.92) / $sw, ($h * 0.86) / $sh);
        $ox = $x + ($w - $sw * $scale) / 2;
        $top = $y + $h - ($h - $sh * $scale) / 2;
        $tx = fn(float $px) => Pdf::num($ox + ($px - $minX) * $scale);
        $ty = fn(float $py) => Pdf::num($top - ($py - $minY) * $scale);
        $lw = max(0.5, min(2.4, 2.6 * $scale));

        $s = sprintf("q %s RG %s w 1 J 1 j\n", self::rgb($rgb), Pdf::num($lw));
        foreach ($strokes as $st) {
            $n = count($st);
            if ($n === 0) continue;
            $s .= $tx($st[0][0]) . ' ' . $ty($st[0][1]) . " m\n";
            if ($n === 1) {
                $s .= $tx($st[0][0] + 0.5) . ' ' . $ty($st[0][1] + 0.5) . " l\n";
            } else {
                $cx = $st[0][0];
                $cy = $st[0][1];
                for ($i = 1; $i < $n - 1; $i++) { // quadratic midpoint smoothing, emitted as cubic Béziers
                    [$qx, $qy] = $st[$i];
                    $mx = ($qx + $st[$i + 1][0]) / 2;
                    $my = ($qy + $st[$i + 1][1]) / 2;
                    $s .= sprintf("%s %s %s %s %s %s c\n",
                        $tx($cx + 2 / 3 * ($qx - $cx)), $ty($cy + 2 / 3 * ($qy - $cy)),
                        $tx($mx + 2 / 3 * ($qx - $mx)), $ty($my + 2 / 3 * ($qy - $my)),
                        $tx($mx), $ty($my));
                    $cx = $mx;
                    $cy = $my;
                }
                $s .= $tx($st[$n - 1][0]) . ' ' . $ty($st[$n - 1][1]) . " l\n";
            }
            $s .= "S\n";
        }
        $this->ops .= $s . "Q\n";
    }
}
