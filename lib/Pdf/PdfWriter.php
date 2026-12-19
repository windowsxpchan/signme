<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/**
 * Writes a complete new copy of a document: every object, uncompressed object
 * structure, one classic xref table. Used to store an unlocked copy of a
 * password-protected PDF, and to password-protect a finished PDF.
 */
final class PdfWriter
{
    /**
     * @param PdfCrypt|null $crypt encrypt the copy with this (from PdfCrypt::create)
     * @param PdfDict|null $encryptDict the /Encrypt dictionary that goes with $crypt
     */
    public static function rewrite(PdfReader $r, ?PdfCrypt $crypt = null, ?PdfDict $encryptDict = null): string
    {
        $rootRef = $r->trailer->get('Root');
        if (!$rootRef instanceof PdfRef) throw new PdfException('Document catalog is not indirect');
        $skip = $r->encryptObjectNumber();

        $buf = "%PDF-1.7\n%\xE2\xE3\xCF\xD3\n";
        $offsets = [];
        $max = 0;
        foreach ($r->objectNumbers() as $num => $gen) {
            $max = max($max, $num);
            if ($num === $skip) continue;
            $obj = $r->getObject($num);
            if ($obj === null) continue;
            if ($obj instanceof PdfStream && in_array($obj->dict->name('Type'), ['XRef', 'ObjStm'], true)) continue;
            // Linearization hints describe the old layout.
            if ($obj instanceof PdfDict && $obj->has('Linearized')) continue;
            if ($crypt !== null && $num === $rootRef->num && $obj instanceof PdfDict) {
                // AES-256 is an Adobe extension to PDF 1.7.
                $obj = new PdfDict($obj->e);
                $obj->set('Extensions', new PdfDict(['ADBE' => new PdfDict(['BaseVersion' => new PdfName('1.7'), 'ExtensionLevel' => 8])]));
            }
            if ($crypt !== null) $obj = self::encryptValue($crypt, $obj, $num, $gen);
            $offsets[$num] = [strlen($buf), $gen];
            $buf .= "$num $gen obj\n" . Pdf::serialize($obj) . "\nendobj\n";
        }

        $trailer = new PdfDict(['Root' => $rootRef]);
        $info = $r->trailer->get('Info');
        if ($info instanceof PdfRef && isset($offsets[$info->num])) $trailer->set('Info', $info);
        $id = $r->resolve($r->trailer->get('ID'));
        $first = is_array($id) && ($id[0] ?? null) instanceof PdfString ? $id[0]->value : random_bytes(16);
        $trailer->set('ID', [new PdfString($first, true), new PdfString(random_bytes(16), true)]);
        if ($crypt !== null && $encryptDict !== null) {
            $num = ++$max;
            $offsets[$num] = [strlen($buf), 0];
            $buf .= "$num 0 obj\n" . Pdf::serialize($encryptDict) . "\nendobj\n";
            $trailer->set('Encrypt', new PdfRef($num));
        }
        $trailer->set('Size', $max + 1);

        $xoff = strlen($buf);
        $buf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f\r\n";
        for ($n = 1; $n <= $max; $n++) {
            $buf .= isset($offsets[$n]) ? sprintf("%010d %05d n\r\n", $offsets[$n][0], $offsets[$n][1]) : "0000000000 65535 f\r\n";
        }
        return $buf . "trailer\n" . Pdf::serialize($trailer) . "\nstartxref\n$xoff\n%%EOF\n";
    }

    private static function encryptValue(PdfCrypt $c, mixed $v, int $num, int $gen): mixed
    {
        if ($v instanceof PdfString) return new PdfString($c->encryptString($v->value, $num, $gen), true);
        if (is_array($v)) return array_map(fn($x) => self::encryptValue($c, $x, $num, $gen), $v);
        if ($v instanceof PdfDict) {
            $out = new PdfDict();
            $isSig = $v->name('Type') === 'Sig';
            foreach ($v->e as $k => $x) {
                // A signature's /Contents stays unencrypted, so it can be filled in after encryption.
                $out->e[$k] = ($isSig && $k === 'Contents') ? $x : self::encryptValue($c, $x, $num, $gen);
            }
            return $out;
        }
        if ($v instanceof PdfStream) {
            return new PdfStream(self::encryptValue($c, $v->dict, $num, $gen), $c->encryptStream($v->data, $num, $gen));
        }
        return $v;
    }
}
