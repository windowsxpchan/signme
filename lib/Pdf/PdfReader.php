<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/**
 * Reads the object graph of an existing PDF: classic xref tables, xref streams,
 * hybrid files, object streams and incremental updates. Damaged files are
 * repaired by scanning for "N G obj" markers.
 */
final class PdfReader
{
    /** @var array<int, array{0:int,1:int,2:int}> num => [type(1|2), offset|objStm, gen|index] */
    private array $xref = [];
    private array $cache = [];
    private array $objStms = [];
    private array $resolving = [];
    private ?array $pageList = null;

    public PdfDict $trailer;
    public int $startxref = 0;
    public bool $xrefIsStream = false;
    public bool $repaired = false;
    /** Set when the file is encrypted and was opened with a password. Strings and streams are returned decrypted. */
    public ?PdfCrypt $crypt = null;
    private ?int $encryptNum = null;

    /** @throws PdfPasswordException when the file is encrypted and $password does not open it */
    public function __construct(public readonly string $data, ?string $password = null)
    {
        $hdr = strpos(substr($data, 0, 1024), '%PDF-');
        if ($hdr === false) throw new PdfException('This file is not a PDF.');
        $this->trailer = new PdfDict();

        try {
            $this->loadXref();
            $this->unlock($password);
            $this->assertUsable();
        } catch (PdfPasswordException $e) {
            throw $e;
        } catch (PdfException) {
            $this->repair();
            $this->unlock($password);
            $this->assertUsable();
        }
    }

    public function isEncrypted(): bool
    {
        return $this->trailer->has('Encrypt');
    }

    private function unlock(?string $password): void
    {
        $this->crypt = null;
        $ref = $this->trailer->get('Encrypt');
        if ($ref === null) return;
        $this->encryptNum = $ref instanceof PdfRef ? $ref->num : null;
        $enc = $this->resolve($ref);
        if (!$enc instanceof PdfDict) throw new PdfException('Damaged encryption dictionary');
        $id = $this->resolve($this->trailer->get('ID'));
        $id0 = is_array($id) && ($id[0] ?? null) instanceof PdfString ? $id[0]->value : '';
        // Files protected only against editing open with an empty password.
        $crypt = PdfCrypt::open($enc, $id0, '') ?? ($password !== null && $password !== '' ? PdfCrypt::open($enc, $id0, $password) : null);
        if ($crypt === null) throw new PdfPasswordException($password !== null && $password !== '');
        $this->crypt = $crypt;
        // Anything read before the key was known is still encrypted.
        $keep = $this->encryptNum !== null && array_key_exists($this->encryptNum, $this->cache) ? [$this->encryptNum => $this->cache[$this->encryptNum]] : [];
        $this->cache = $keep;
        $this->objStms = [];
        $this->pageList = null;
    }

    private function decryptValue(mixed $v, int $num, int $gen): mixed
    {
        if ($v instanceof PdfString) return new PdfString($this->crypt->decryptString($v->value, $num, $gen), $v->hex);
        if (is_array($v)) return array_map(fn($x) => $this->decryptValue($x, $num, $gen), $v);
        if ($v instanceof PdfDict) {
            $out = new PdfDict();
            $isSig = $v->name('Type') === 'Sig' || $v->name('Type') === 'DocTimeStamp';
            foreach ($v->e as $k => $x) {
                // A signature's /Contents is never encrypted.
                $out->e[$k] = ($isSig && $k === 'Contents') ? $x : $this->decryptValue($x, $num, $gen);
            }
            return $out;
        }
        if ($v instanceof PdfStream) {
            $type = $v->dict->name('Type');
            if ($type === 'XRef') return $v;
            $dict = $this->decryptValue($v->dict, $num, $gen);
            if ($type === 'Metadata' && !$this->crypt->encryptMetadata) return new PdfStream($dict, $v->data);
            return new PdfStream($dict, $this->crypt->decryptStream($v->data, $num, $gen));
        }
        return $v;
    }

    private function assertUsable(): void
    {
        $root = $this->resolve($this->trailer->get('Root'));
        if (!$root instanceof PdfDict || !$root->get('Pages')) throw new PdfException('PDF catalog not found');
        if (count($this->pages()) === 0) throw new PdfException('PDF has no pages');
    }

    // ---------------------------------------------------------------- xref

    private function loadXref(): void
    {
        $pos = strrpos($this->data, 'startxref');
        if ($pos === false) throw new PdfException('startxref not found');
        $off = (new PdfParser($this->data, $pos + 9))->parseValue();
        if (!is_int($off)) throw new PdfException('Invalid startxref');
        $this->startxref = $off;

        $seen = [];
        $first = true;
        while ($off !== null) {
            if (isset($seen[$off]) || $off < 0 || $off >= strlen($this->data)) {
                if ($first) throw new PdfException('Invalid xref offset');
                break;
            }
            $seen[$off] = true;
            $p = new PdfParser($this->data, $off);
            $p->skipWs();
            if (substr($this->data, $p->pos, 4) === 'xref') {
                $trailer = $this->readXrefTable($p);
                $stm = $trailer->get('XRefStm');
                if (is_int($stm)) {
                    try {
                        $this->readXrefStreamAt($stm);
                    } catch (PdfException) {
                        // a broken hybrid section is not fatal
                    }
                }
                $isStream = false;
            } else {
                $trailer = $this->readXrefStreamAt($off);
                $isStream = true;
            }
            if ($first) {
                $this->trailer = $trailer;
                $this->xrefIsStream = $isStream;
                $first = false;
            }
            $prev = $trailer->get('Prev');
            $off = is_int($prev) ? $prev : (is_float($prev) ? (int) $prev : null);
        }
    }

    private function readXrefTable(PdfParser $p): PdfDict
    {
        $p->pos += 4;
        $d = $this->data;
        while (true) {
            $p->skipWs();
            if (substr($d, $p->pos, 7) === 'trailer') {
                $p->pos += 7;
                $t = $p->parseValue();
                if (!$t instanceof PdfDict) throw new PdfException('Invalid trailer');
                return $t;
            }
            if (!preg_match('/\G(\d+)\s+(\d+)/', $d, $m, 0, $p->pos)) throw new PdfException('Invalid xref subsection');
            $p->pos += strlen($m[0]);
            $start = (int) $m[1];
            $count = (int) $m[2];
            for ($i = 0; $i < $count; $i++) {
                if (!preg_match('/\G\s*(\d{1,10})\s+(\d{1,5})\s+([nf])/', $d, $e, 0, $p->pos)) {
                    throw new PdfException('Invalid xref entry');
                }
                $p->pos += strlen($e[0]);
                $num = $start + $i;
                $offset = (int) $e[1];
                if ($e[3] === 'n' && $offset > 0 && !isset($this->xref[$num])) {
                    $this->xref[$num] = [1, $offset, (int) $e[2]];
                }
            }
        }
    }

    private function readXrefStreamAt(int $off): PdfDict
    {
        $p = new PdfParser($this->data, $off, fn(PdfRef $r) => $this->getObject($r->num));
        [, , $obj] = $p->parseIndirect();
        if (!$obj instanceof PdfStream || $obj->dict->name('Type') !== 'XRef') throw new PdfException('Expected xref stream');
        $dict = $obj->dict;
        $data = $this->decodeStream($obj);
        $w = $dict->get('W');
        if (!is_array($w) || count($w) < 3) throw new PdfException('Invalid xref stream /W');
        $w = array_map('intval', $w);
        $rowLen = $w[0] + $w[1] + $w[2];
        if ($rowLen <= 0) throw new PdfException('Invalid xref stream widths');
        $index = $dict->get('Index');
        if (!is_array($index)) $index = [0, (int) $dict->get('Size')];

        $pos = 0;
        $n = strlen($data);
        for ($s = 0; $s + 1 < count($index); $s += 2) {
            $start = (int) $index[$s];
            $count = (int) $index[$s + 1];
            for ($i = 0; $i < $count && $pos + $rowLen <= $n; $i++) {
                $f = [];
                $q = $pos;
                foreach ($w as $k => $width) {
                    $v = 0;
                    for ($b = 0; $b < $width; $b++) $v = ($v << 8) | ord($data[$q++]);
                    $f[$k] = $v;
                }
                $pos += $rowLen;
                $type = $w[0] === 0 ? 1 : $f[0];
                $num = $start + $i;
                if (isset($this->xref[$num])) continue;
                if ($type === 1) $this->xref[$num] = [1, $f[1], $f[2]];
                elseif ($type === 2) $this->xref[$num] = [2, $f[1], $f[2]];
            }
        }
        return $dict;
    }

    private function repair(): void
    {
        $this->xref = [];
        $this->cache = [];
        $this->objStms = [];
        $this->pageList = null;
        $this->repaired = true;
        $this->xrefIsStream = false;

        preg_match_all('/(?<![0-9])(\d{1,10})[ \t\r\n\f\x00]+(\d{1,5})[ \t\r\n\f\x00]+obj\b/', $this->data, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as $i => $whole) {
            $this->xref[(int) $m[1][$i][0]] = [1, $whole[1], (int) $m[2][$i][0]];
        }
        if (!$this->xref) throw new PdfException('The PDF is damaged and could not be read.');

        // Objects inside object streams.
        foreach (array_keys($this->xref) as $num) {
            try {
                $o = $this->getObject($num);
            } catch (PdfException) {
                continue;
            }
            if ($o instanceof PdfStream && $o->dict->name('Type') === 'ObjStm') {
                try {
                    [, $offsets] = $this->loadObjStm($num);
                    $idx = 0;
                    foreach ($offsets as $inner => $_) {
                        if (!isset($this->xref[$inner])) $this->xref[$inner] = [2, $num, $idx];
                        $idx++;
                    }
                } catch (PdfException) {
                }
            }
        }
        $this->cache = [];

        $trailer = null;
        if (preg_match_all('/trailer/', $this->data, $tm, PREG_OFFSET_CAPTURE)) {
            foreach (array_reverse($tm[0]) as $t) {
                try {
                    $d = (new PdfParser($this->data, $t[1] + 7))->parseValue();
                    if ($d instanceof PdfDict && $d->get('Root') instanceof PdfRef) {
                        $trailer = $d;
                        break;
                    }
                } catch (PdfException) {
                }
            }
        }
        if (!$trailer) {
            foreach (array_reverse(array_keys($this->xref), true) as $num) {
                try {
                    $o = $this->getObject($num);
                } catch (PdfException) {
                    continue;
                }
                if ($o instanceof PdfStream && $o->dict->name('Type') === 'XRef' && $o->dict->get('Root') instanceof PdfRef) {
                    $trailer = $o->dict;
                    break;
                }
            }
        }
        if (!$trailer) {
            foreach ($this->xref as $num => $entry) {
                try {
                    $o = $this->getObject($num);
                } catch (PdfException) {
                    continue;
                }
                if ($o instanceof PdfDict && $o->name('Type') === 'Catalog') {
                    $trailer = new PdfDict(['Root' => new PdfRef($num, $entry[0] === 1 ? $entry[2] : 0)]);
                    break;
                }
            }
        }
        if (!$trailer) throw new PdfException('The PDF is damaged and could not be read.');
        $trailer = new PdfDict($trailer->e);
        foreach (['Prev', 'XRefStm', 'W', 'Index', 'Filter', 'DecodeParms', 'Length', 'Type'] as $k) unset($trailer->e[$k]);
        $this->trailer = $trailer;
    }

    // ------------------------------------------------------------- objects

    public function getObject(int $num): mixed
    {
        if (array_key_exists($num, $this->cache)) return $this->cache[$num];
        $entry = $this->xref[$num] ?? null;
        if ($entry === null) return null;
        if (isset($this->resolving[$num])) throw new PdfException('Circular object reference');
        $this->resolving[$num] = true;
        try {
            if ($entry[0] === 1) {
                $value = $this->parseAt($entry[1], $num);
                if ($this->crypt !== null && $num !== $this->encryptNum) {
                    $value = $this->decryptValue($value, $num, $entry[2]);
                }
            } else {
                [$data, $offsets, $first] = $this->loadObjStm($entry[1]);
                if (!isset($offsets[$num])) throw new PdfException("Object $num missing from object stream");
                $value = (new PdfParser($data, $first + $offsets[$num]))->parseValue();
            }
        } finally {
            unset($this->resolving[$num]);
        }
        return $this->cache[$num] = $value;
    }

    private function parseAt(int $offset, int $expect): mixed
    {
        $resolver = fn(PdfRef $r) => $this->getObject($r->num);
        try {
            [$num, , $value] = (new PdfParser($this->data, $offset, $resolver))->parseIndirect();
            if ($num === $expect) return $value;
        } catch (PdfException) {
        }
        // Offset is wrong: look for the object header directly.
        if (preg_match_all('/(?<![0-9])' . $expect . '[ \t\r\n\f\x00]+\d{1,5}[ \t\r\n\f\x00]+obj\b/', $this->data, $m, PREG_OFFSET_CAPTURE)) {
            $last = end($m[0]);
            [, , $value] = (new PdfParser($this->data, $last[1], $resolver))->parseIndirect();
            return $value;
        }
        throw new PdfException("Object $expect not found");
    }

    /** @return array{0:string,1:array<int,int>,2:int} */
    private function loadObjStm(int $num): array
    {
        if (isset($this->objStms[$num])) return $this->objStms[$num];
        $stm = $this->getObject($num);
        if (!$stm instanceof PdfStream) throw new PdfException('Invalid object stream');
        $data = $this->decodeStream($stm);
        $n = (int) $this->resolve($stm->dict->get('N'));
        $first = (int) $this->resolve($stm->dict->get('First'));
        $p = new PdfParser(substr($data, 0, $first));
        $offsets = [];
        for ($i = 0; $i < $n; $i++) {
            $a = $p->readToken();
            $b = $p->readToken();
            if (!ctype_digit($a) || !ctype_digit($b)) break;
            $offsets[(int) $a] = (int) $b;
        }
        return $this->objStms[$num] = [$data, $offsets, $first];
    }

    public function resolve(mixed $v): mixed
    {
        $guard = 0;
        while ($v instanceof PdfRef) {
            if (++$guard > 32) throw new PdfException('Reference chain too long');
            $v = $this->getObject($v->num);
        }
        return $v;
    }

    public function maxObjectNumber(): int
    {
        return $this->xref ? max(array_keys($this->xref)) : 0;
    }

    /** @return array<int, array{0:int,1:int}> num => [offset, gen] for objects stored directly in the file */
    public function directEntries(): array
    {
        $out = [];
        foreach ($this->xref as $num => $e) if ($e[0] === 1) $out[$num] = [$e[1], $e[2]];
        return $out;
    }

    /** @return array<int, int> num => generation, for every object in use */
    public function objectNumbers(): array
    {
        $out = [];
        foreach ($this->xref as $num => $e) $out[$num] = $e[0] === 1 ? $e[2] : 0;
        ksort($out);
        return $out;
    }

    public function encryptObjectNumber(): ?int
    {
        return $this->encryptNum;
    }

    /** @return int[] */
    public function compressedObjectNumbers(): array
    {
        return array_keys(array_filter($this->xref, fn($e) => $e[0] === 2));
    }

    // ------------------------------------------------------------- streams

    public function decodeStream(PdfStream $s): string
    {
        $filters = $this->resolve($s->dict->get('Filter'));
        $parms = $this->resolve($s->dict->get('DecodeParms'));
        if ($filters === null) return $s->data;
        if (!is_array($filters)) {
            $filters = [$filters];
            $parms = [$parms];
        }
        $data = $s->data;
        foreach ($filters as $i => $f) {
            $f = $this->resolve($f);
            $name = $f instanceof PdfName ? $f->name : '';
            $p = is_array($parms) ? $this->resolve($parms[$i] ?? null) : null;
            $data = match ($name) {
                'FlateDecode', 'Fl' => self::unpredict(self::inflate($data), $p instanceof PdfDict ? $p : null),
                'ASCIIHexDecode', 'AHx' => self::asciiHex($data),
                default => throw new PdfException("Unsupported stream filter: $name"),
            };
        }
        return $data;
    }

    private static function asciiHex(string $data): string
    {
        $hex = preg_replace('/[^0-9A-Fa-f]/', '', explode('>', $data)[0]) ?? '';
        if (strlen($hex) % 2) $hex .= '0';
        return $hex === '' ? '' : (string) hex2bin($hex);
    }

    private static function inflate(string $data): string
    {
        $out = @gzuncompress($data);
        if ($out !== false) return $out;
        $out = @gzinflate(substr($data, 2));
        if ($out !== false) return $out;
        // Salvage as much as possible from a truncated/corrupt stream.
        $ctx = @inflate_init(ZLIB_ENCODING_DEFLATE);
        if ($ctx === false) throw new PdfException('Could not decompress stream');
        $out = '';
        for ($i = 2, $n = strlen($data); $i < $n; $i += 1024) {
            $chunk = @inflate_add($ctx, substr($data, $i, 1024), ZLIB_SYNC_FLUSH);
            if ($chunk === false) break;
            $out .= $chunk;
        }
        if ($out === '') throw new PdfException('Could not decompress stream');
        return $out;
    }

    private static function unpredict(string $data, ?PdfDict $parms): string
    {
        $pred = $parms ? (int) ($parms->get('Predictor') ?? 1) : 1;
        if ($pred < 10) {
            if ($pred === 2) throw new PdfException('TIFF predictor is not supported');
            return $data;
        }
        $colors = (int) ($parms->get('Colors') ?? 1);
        $bpc = (int) ($parms->get('BitsPerComponent') ?? 8);
        $cols = (int) ($parms->get('Columns') ?? 1);
        $bpp = max(1, intdiv($colors * $bpc + 7, 8));
        $rowLen = intdiv($colors * $bpc * $cols + 7, 8);
        $prev = array_fill(0, $rowLen, 0);
        $out = '';
        $n = strlen($data);
        for ($i = 0; $i < $n; $i += $rowLen + 1) {
            $type = ord($data[$i]);
            $row = array_values(unpack('C*', str_pad(substr($data, $i + 1, $rowLen), $rowLen, "\0")) ?: []);
            for ($j = 0; $j < $rowLen; $j++) {
                $left = $j >= $bpp ? $row[$j - $bpp] : 0;
                $up = $prev[$j];
                $ul = $j >= $bpp ? $prev[$j - $bpp] : 0;
                $row[$j] = match ($type) {
                    1 => $row[$j] + $left,
                    2 => $row[$j] + $up,
                    3 => $row[$j] + intdiv($left + $up, 2),
                    4 => $row[$j] + self::paeth($left, $up, $ul),
                    default => $row[$j],
                } & 0xFF;
            }
            $out .= pack('C*', ...$row);
            $prev = $row;
        }
        return $out;
    }

    private static function paeth(int $a, int $b, int $c): int
    {
        $p = $a + $b - $c;
        $pa = abs($p - $a);
        $pb = abs($p - $b);
        $pc = abs($p - $c);
        if ($pa <= $pb && $pa <= $pc) return $a;
        return $pb <= $pc ? $b : $c;
    }

    // --------------------------------------------------------------- pages

    /** @return list<array{ref:?PdfRef, dict:PdfDict, inherited:array<string,mixed>}> */
    public function pages(): array
    {
        if ($this->pageList !== null) return $this->pageList;
        $root = $this->resolve($this->trailer->get('Root'));
        $out = [];
        $visited = [];
        if ($root instanceof PdfDict) $this->walk($root->get('Pages'), [], 0, $visited, $out);
        return $this->pageList = $out;
    }

    private function walk(mixed $node, array $inh, int $depth, array &$visited, array &$out): void
    {
        if ($depth > 64) return;
        $ref = null;
        if ($node instanceof PdfRef) {
            if (isset($visited[$node->num])) return;
            $visited[$node->num] = true;
            $ref = $node;
            $node = $this->getObject($node->num);
        }
        if (!$node instanceof PdfDict) return;
        foreach (['Resources', 'MediaBox', 'CropBox', 'Rotate'] as $k) {
            if ($node->has($k)) $inh[$k] = $node->get($k);
        }
        $type = $node->name('Type');
        $kids = $this->resolve($node->get('Kids'));
        if ($type === 'Pages' || ($type !== 'Page' && is_array($kids))) {
            foreach ((array) $kids as $kid) $this->walk($kid, $inh, $depth + 1, $visited, $out);
            return;
        }
        $out[] = ['ref' => $ref, 'dict' => $node, 'inherited' => $inh];
    }

    /**
     * Visible page geometry as PDF.js shows it.
     * @return array{box:array{0:float,1:float,2:float,3:float}, rotate:int, width:float, height:float}
     */
    public function pageGeometry(int $index): array
    {
        $pages = $this->pages();
        if (!isset($pages[$index])) throw new PdfException("Page $index does not exist");
        $inh = $pages[$index]['inherited'];
        $media = $this->box($inh['MediaBox'] ?? null) ?? [0.0, 0.0, 612.0, 792.0];
        $crop = $this->box($inh['CropBox'] ?? null) ?? $media;
        $box = [max($media[0], $crop[0]), max($media[1], $crop[1]), min($media[2], $crop[2]), min($media[3], $crop[3])];
        if ($box[2] - $box[0] < 1 || $box[3] - $box[1] < 1) $box = $media;
        $rot = (int) round(((float) ($this->resolve($inh['Rotate'] ?? 0) ?? 0)) / 90) * 90;
        $rot = (($rot % 360) + 360) % 360;
        $w = $box[2] - $box[0];
        $h = $box[3] - $box[1];
        return ['box' => $box, 'rotate' => $rot, 'width' => $rot % 180 ? $h : $w, 'height' => $rot % 180 ? $w : $h];
    }

    private function box(mixed $v): ?array
    {
        $v = $this->resolve($v);
        if (!is_array($v) || count($v) < 4) return null;
        $n = array_map(fn($x) => (float) $this->resolve($x), array_slice($v, 0, 4));
        return [min($n[0], $n[2]), min($n[1], $n[3]), max($n[0], $n[2]), max($n[1], $n[3])];
    }
}
