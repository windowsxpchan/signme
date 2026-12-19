<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/**
 * Adds content to an existing PDF with an *incremental update*: the original
 * bytes are kept untouched and new/changed objects are appended after them,
 * followed by a new cross-reference section.
 */
final class PdfStamper
{
    private PdfReader $reader;
    private int $next;
    /** @var array<int, array{0:int,1:string}> num => [gen, body] */
    private array $out = [];
    /** @var array<string, PdfRef> */
    private array $fontRefs = [];
    /** @var array<int, PdfCanvas> */
    private array $pageCanvases = [];
    /** @var list<PdfCanvas> */
    private array $newPages = [];
    private bool $built = false;

    public function __construct(string $pdf)
    {
        $this->reader = new PdfReader($pdf);
        $size = $this->reader->trailer->get('Size');
        $this->next = max(is_int($size) ? $size : 0, $this->reader->maxObjectNumber() + 1);
    }

    public function pageCount(): int
    {
        return count($this->reader->pages());
    }

    /** Canvas over an existing page, sized to the page as displayed. */
    public function page(int $index): PdfCanvas
    {
        if (!isset($this->pageCanvases[$index])) {
            $g = $this->reader->pageGeometry($index);
            $this->pageCanvases[$index] = new PdfCanvas($g['width'], $g['height']);
        }
        return $this->pageCanvases[$index];
    }

    /** Canvas for a brand new page appended at the end of the document. */
    public function appendPage(float $width = 612, float $height = 792): PdfCanvas
    {
        return $this->newPages[] = new PdfCanvas($width, $height);
    }

    private function add(string $body): PdfRef
    {
        $num = $this->next++;
        $this->out[$num] = [0, $body];
        return new PdfRef($num);
    }

    private function addStream(string $content): PdfRef
    {
        $z = gzcompress($content, 6);
        return $this->add("<</Length " . strlen($z) . " /Filter /FlateDecode>>\nstream\n" . $z . "\nendstream");
    }

    private function fontRef(string $base): PdfRef
    {
        return $this->fontRefs[$base] ??= $this->add('<</Type /Font /Subtype /Type1 /BaseFont ' . Pdf::name($base) . ' /Encoding /WinAnsiEncoding>>');
    }

    private function fontDict(PdfCanvas $c, ?PdfDict $base = null): PdfDict
    {
        $d = new PdfDict($base?->e ?? []);
        foreach ($c->fonts as $res => $baseFont) $d->set($res, $this->fontRef($baseFont));
        return $d;
    }

    /** Matrix mapping display space (origin bottom-left, y up) to the page's user space. */
    private static function displayMatrix(array $g): string
    {
        [$x0, $y0, $x1, $y1] = $g['box'];
        $m = match ($g['rotate']) {
            90 => [0, 1, -1, 0, $x1, $y0],
            180 => [-1, 0, 0, -1, $x1, $y1],
            270 => [0, -1, 1, 0, $x0, $y1],
            default => [1, 0, 0, 1, $x0, $y0],
        };
        return implode(' ', array_map(fn($v) => Pdf::num($v), $m)) . ' cm';
    }

    private function build(): void
    {
        if ($this->built) return;
        $this->built = true;
        $pages = $this->reader->pages();

        foreach ($this->pageCanvases as $i => $canvas) {
            if ($canvas->ops === '') continue;
            $page = $pages[$i];
            if (!$page['ref'] instanceof PdfRef) throw new PdfException('Page object is not indirect');
            $dict = new PdfDict($page['dict']->e);

            $res = $this->reader->resolve($page['inherited']['Resources'] ?? null);
            $res = new PdfDict($res instanceof PdfDict ? $res->e : []);
            $font = $this->reader->resolve($res->get('Font'));
            $res->set('Font', $this->fontDict($canvas, $font instanceof PdfDict ? $font : null));
            $dict->set('Resources', $res);

            $contents = $dict->get('Contents');
            $list = [];
            if ($contents instanceof PdfRef) {
                $resolved = $this->reader->resolve($contents);
                $list = is_array($resolved) ? $resolved : [$contents];
            } elseif (is_array($contents)) {
                $list = $contents;
            }
            $pre = $this->addStream("q\n");
            $post = $this->addStream("Q\nq\n" . self::displayMatrix($this->reader->pageGeometry($i)) . "\n" . $canvas->ops . "Q\n");
            $dict->set('Contents', array_merge([$pre], $list, [$post]));
            $this->out[$page['ref']->num] = [$page['ref']->gen, Pdf::serialize($dict)];
        }

        if ($this->newPages) {
            $root = $this->reader->resolve($this->reader->trailer->get('Root'));
            $pagesRef = $root instanceof PdfDict ? $root->get('Pages') : null;
            if (!$pagesRef instanceof PdfRef) throw new PdfException('Page tree root is not indirect');
            $pagesNode = $this->reader->resolve($pagesRef);
            if (!$pagesNode instanceof PdfDict) throw new PdfException('Invalid page tree');
            $kids = $this->reader->resolve($pagesNode->get('Kids'));
            $kids = is_array($kids) ? $kids : [];
            foreach ($this->newPages as $canvas) {
                $box = [0, 0, $canvas->width, $canvas->height];
                $content = $this->addStream($canvas->ops);
                $page = new PdfDict([
                    'Type' => new PdfName('Page'),
                    'Parent' => $pagesRef,
                    'MediaBox' => $box,
                    'CropBox' => $box,
                    'Rotate' => 0,
                    'Resources' => new PdfDict(['Font' => $this->fontDict($canvas)]),
                    'Contents' => $content,
                ]);
                $kids[] = $this->add(Pdf::serialize($page));
            }
            $node = new PdfDict($pagesNode->e);
            $node->set('Kids', $kids);
            $node->set('Count', (int) $this->reader->resolve($pagesNode->get('Count')) + count($this->newPages));
            $this->out[$pagesRef->num] = [$pagesRef->gen, Pdf::serialize($node)];
        }

        // A repaired file gets a full xref table, so objects that lived in object streams are re-emitted.
        if ($this->reader->repaired) {
            foreach ($this->reader->compressedObjectNumbers() as $num) {
                if (!isset($this->out[$num])) $this->out[$num] = [0, Pdf::serialize($this->reader->getObject($num))];
            }
        }
    }

    public function output(): string
    {
        $this->build();
        $r = $this->reader;
        $buf = $r->data;
        if (!str_ends_with($buf, "\n")) $buf .= "\n";

        ksort($this->out);
        $offsets = [];
        foreach ($this->out as $num => [$gen, $body]) {
            $offsets[$num] = [strlen($buf), $gen];
            $buf .= "$num $gen obj\n$body\nendobj\n";
        }

        $trailer = new PdfDict(['Root' => $r->trailer->get('Root')]);
        if ($r->trailer->get('Info') instanceof PdfRef) $trailer->set('Info', $r->trailer->get('Info'));
        $id = $r->resolve($r->trailer->get('ID'));
        $first = (is_array($id) && ($id[0] ?? null) instanceof PdfString) ? $id[0]->value : random_bytes(16);
        $trailer->set('ID', [new PdfString($first, true), new PdfString(random_bytes(16), true)]);

        if ($r->xrefIsStream && !$r->repaired) {
            $xnum = $this->next++;
            $xoff = strlen($buf);
            $offsets[$xnum] = [$xoff, 0];
            ksort($offsets);
            $rows = '';
            foreach ($offsets as [$off, $gen]) $rows .= pack('CNn', 1, $off, $gen);
            $trailer->set('Type', new PdfName('XRef'));
            $trailer->set('Size', $this->next);
            $trailer->set('W', [1, 4, 2]);
            $trailer->set('Index', self::runs(array_keys($offsets)));
            $trailer->set('Prev', $r->startxref);
            $trailer->set('Length', strlen($rows));
            $buf .= "$xnum 0 obj\n" . Pdf::serialize($trailer) . "\nstream\n" . $rows . "\nendstream\nendobj\n";
            return $buf . "startxref\n$xoff\n%%EOF\n";
        }

        if ($r->repaired) {
            $offsets = $offsets + $r->directEntries();
        } else {
            $trailer->set('Prev', $r->startxref);
        }
        ksort($offsets);
        $trailer->set('Size', $this->next);
        $xoff = strlen($buf);
        $buf .= "xref\n";
        if ($r->repaired) $offsets = [0 => null] + $offsets;
        $keys = array_keys($offsets);
        for ($i = 0, $n = count($keys); $i < $n;) {
            $j = $i;
            while ($j + 1 < $n && $keys[$j + 1] === $keys[$j] + 1) $j++;
            $buf .= $keys[$i] . ' ' . ($j - $i + 1) . "\n";
            for ($k = $i; $k <= $j; $k++) {
                $e = $offsets[$keys[$k]];
                $buf .= $e === null ? "0000000000 65535 f\r\n" : sprintf("%010d %05d n\r\n", $e[0], $e[1]);
            }
            $i = $j + 1;
        }
        return $buf . "trailer\n" . Pdf::serialize($trailer) . "\nstartxref\n$xoff\n%%EOF\n";
    }

    /** @param int[] $nums sorted @return int[] [start, count, start, count, ...] */
    private static function runs(array $nums): array
    {
        $out = [];
        $start = $prev = null;
        foreach ($nums as $n) {
            if ($start === null) {
                $start = $prev = $n;
            } elseif ($n === $prev + 1) {
                $prev = $n;
            } else {
                array_push($out, $start, $prev - $start + 1);
                $start = $prev = $n;
            }
        }
        if ($start !== null) array_push($out, $start, $prev - $start + 1);
        return $out;
    }
}
