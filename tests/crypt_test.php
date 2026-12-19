<?php
// Standalone test for password-protected PDFs: php tests/crypt_test.php (needs the openssl extension).
// Builds RC4-40, RC4-128 and AES-128 files with an encryptor written here from the PDF spec,
// and AES-256 files with the app's own PdfCrypt::create, then checks they open, rewrite and seal.
declare(strict_types=1);

spl_autoload_register(function (string $c) {
    $p = 'OCA\\SignMe\\Pdf\\';
    if (str_starts_with($c, $p)) require __DIR__ . '/../lib/Pdf/' . substr($c, strlen($p)) . '.php';
});

use OCA\SignMe\Pdf\Pdf;
use OCA\SignMe\Pdf\PdfCrypt;
use OCA\SignMe\Pdf\PdfDict;
use OCA\SignMe\Pdf\PdfName;
use OCA\SignMe\Pdf\PdfPasswordException;
use OCA\SignMe\Pdf\PdfReader;
use OCA\SignMe\Pdf\PdfSignatures;
use OCA\SignMe\Pdf\PdfStamper;
use OCA\SignMe\Pdf\PdfStream;
use OCA\SignMe\Pdf\PdfString;
use OCA\SignMe\Pdf\PdfWriter;

$out = __DIR__ . '/output';
@mkdir($out);
$fail = 0;
$check = function (bool $cond, string $what) use (&$fail) { echo ($cond ? 'PASS ' : 'FAIL ') . $what . "\n"; if (!$cond) $fail++; };
$text = function (PdfReader $r): string {
    $s = '';
    foreach ($r->pages() as $p) {
        $c = $r->resolve($p['dict']->get('Contents'));
        foreach (is_array($c) ? $c : [$c] as $x) {
            $x = $r->resolve($x);
            if ($x instanceof PdfStream) $s .= $r->decodeStream($x);
        }
    }
    return $s;
};

// ------------------------------------------------- legacy test encryptor
const PAD = "\x28\xBF\x4E\x5E\x4E\x75\x8A\x41\x64\x00\x4E\x56\xFF\xFA\x01\x08\x2E\x2E\x00\xB6\xD0\x68\x3E\x80\x2F\x0C\xA9\xFE\x64\x53\x69\x7A";

function legacyEncrypt(string $pdf, string $user, string $owner, int $r, string $method): string
{
    $rd = new PdfReader($pdf);
    $len = $r === 2 ? 5 : 16;
    $p = -3904;
    $id0 = random_bytes(16);
    $pad = fn($s) => substr(substr($s, 0, 32) . PAD, 0, 32);
    $xk = function ($k, $i) { $o = ''; foreach (str_split($k) as $c) $o .= chr(ord($c) ^ $i); return $o; };
    // Algorithm 3: /O
    $ok = md5($pad($owner), true);
    if ($r >= 3) for ($i = 0; $i < 50; $i++) $ok = md5($ok, true);
    $ok = substr($ok, 0, $len);
    $o = PdfCrypt::rc4($ok, $pad($user));
    if ($r >= 3) for ($i = 1; $i <= 19; $i++) $o = PdfCrypt::rc4($xk($ok, $i), $o);
    // Algorithm 2: file key
    $key = md5($pad($user) . $o . pack('V', $p & 0xFFFFFFFF) . $id0, true);
    if ($r >= 3) for ($i = 0; $i < 50; $i++) $key = md5(substr($key, 0, $len), true);
    $key = substr($key, 0, $len);
    // Algorithms 4/5: /U
    if ($r === 2) {
        $u = PdfCrypt::rc4($key, PAD);
    } else {
        $u = PdfCrypt::rc4($key, md5(PAD . $id0, true));
        for ($i = 1; $i <= 19; $i++) $u = PdfCrypt::rc4($xk($key, $i), $u);
        $u .= str_repeat("\0", 16);
    }
    $objKey = function (int $num, int $gen) use ($key, $method, $len) {
        $k = $key . substr(pack('V', $num), 0, 3) . substr(pack('V', $gen), 0, 2) . ($method === 'AESV2' ? 'sAlT' : '');
        return substr(md5($k, true), 0, min($len + 5, 16));
    };
    $enc = function (string $s, int $num, int $gen) use ($objKey, $method) {
        $k = $objKey($num, $gen);
        if ($method === 'RC4') return PdfCrypt::rc4($k, $s);
        $iv = random_bytes(16);
        return $iv . openssl_encrypt($s, 'aes-128-cbc', $k, OPENSSL_RAW_DATA, $iv);
    };
    $walk = function ($v, $num, $gen) use (&$walk, $enc) {
        if ($v instanceof PdfString) return new PdfString($enc($v->value, $num, $gen), true);
        if (is_array($v)) return array_map(fn($x) => $walk($x, $num, $gen), $v);
        if ($v instanceof PdfDict) { $d = new PdfDict(); foreach ($v->e as $k => $x) $d->e[$k] = $walk($x, $num, $gen); return $d; }
        if ($v instanceof PdfStream) return new PdfStream($walk($v->dict, $num, $gen), $enc($v->data, $num, $gen));
        return $v;
    };
    $buf = "%PDF-1.6\n";
    $offs = [];
    $max = 0;
    foreach ($rd->objectNumbers() as $num => $gen) {
        $max = max($max, $num);
        $obj = $rd->getObject($num);
        if ($obj === null || ($obj instanceof PdfStream && in_array($obj->dict->name('Type'), ['XRef', 'ObjStm'], true))) continue;
        $offs[$num] = strlen($buf);
        $buf .= "$num $gen obj\n" . Pdf::serialize($walk($obj, $num, $gen)) . "\nendobj\n";
    }
    $encNum = ++$max;
    $ed = ['Filter' => new PdfName('Standard'), 'R' => $r, 'O' => new PdfString($o, true), 'U' => new PdfString($u, true), 'P' => $p];
    if ($method === 'AESV2') {
        $ed += ['V' => 4, 'Length' => 128, 'StmF' => new PdfName('StdCF'), 'StrF' => new PdfName('StdCF'),
            'CF' => new PdfDict(['StdCF' => new PdfDict(['CFM' => new PdfName('AESV2'), 'Length' => 16, 'AuthEvent' => new PdfName('DocOpen')])])];
    } else {
        $ed += ['V' => $r === 2 ? 1 : 2, 'Length' => $len * 8];
    }
    $offs[$encNum] = strlen($buf);
    $buf .= "$encNum 0 obj\n" . Pdf::serialize(new PdfDict($ed)) . "\nendobj\n";
    $xref = strlen($buf);
    $buf .= "xref\n0 " . ($max + 1) . "\n0000000000 65535 f\r\n";
    for ($n = 1; $n <= $max; $n++) $buf .= isset($offs[$n]) ? sprintf("%010d 00000 n\r\n", $offs[$n]) : "0000000000 65535 f\r\n";
    $tr = new PdfDict(['Size' => $max + 1, 'Root' => $rd->trailer->get('Root'), 'Encrypt' => new \OCA\SignMe\Pdf\PdfRef($encNum),
        'ID' => [new PdfString($id0, true), new PdfString($id0, true)]]);
    return $buf . "trailer\n" . Pdf::serialize($tr) . "\nstartxref\n$xref\n%%EOF\n";
}

// ------------------------------------------------------------- the tests
$cnf = ['config' => __DIR__ . '/../resources/openssl.cnf', 'digest_alg' => 'sha256'];
$key = openssl_pkey_new($cnf + ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'SignMe test seal'], $key, $cnf), null, $key, 30, $cnf, 1);
openssl_x509_export($cert, $certPem);
openssl_pkey_export($key, $keyPem, null, $cnf);
$signer = function (string $data) use ($certPem, $keyPem): string {
    $in = tempnam(sys_get_temp_dir(), 'sm'); $o = tempnam(sys_get_temp_dir(), 'sm');
    file_put_contents($in, $data);
    openssl_cms_sign($in, $o, $certPem, $keyPem, null, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER);
    $der = (string) file_get_contents($o); unlink($in); unlink($o);
    return $der;
};

foreach (['classic', 'xref-stream'] as $fx) {
    $plain = (string) file_get_contents(__DIR__ . "/fixtures/$fx.pdf");
    $plainText = $text(new PdfReader($plain));
    $variants = [
        'rc4-40' => fn() => legacyEncrypt($plain, 'user pw', 'owner pw', 2, 'RC4'),
        'rc4-128' => fn() => legacyEncrypt($plain, 'user pw', 'owner pw', 3, 'RC4'),
        'aes-128' => fn() => legacyEncrypt($plain, 'user pw', 'owner pw', 4, 'AESV2'),
        'aes-256' => function () use ($plain) { [$c, $d] = PdfCrypt::create('user pw', 'owner pw'); return PdfWriter::rewrite(new PdfReader($plain), $c, $d); },
        'owner-only' => fn() => legacyEncrypt($plain, '', 'owner pw', 4, 'AESV2'),
    ];
    foreach ($variants as $name => $make) {
        $enc = $make();
        file_put_contents("$out/$fx-$name.pdf", $enc);
        $label = "$fx $name";
        $userPw = $name === 'owner-only' ? null : 'user pw';
        if ($userPw !== null) {
            try { new PdfReader($enc); $check(false, "$label: refuses with no password"); }
            catch (PdfPasswordException $e) { $check(!$e->passwordGiven, "$label: refuses with no password"); }
            try { new PdfReader($enc, 'wrong'); $check(false, "$label: refuses a wrong password"); }
            catch (PdfPasswordException $e) { $check($e->passwordGiven, "$label: refuses a wrong password"); }
        }
        $r = new PdfReader($enc, $userPw);
        $check($r->crypt !== null && $text($r) === $plainText, "$label: opens with the user password, same content");
        $r2 = new PdfReader($enc, 'owner pw');
        $check($text($r2) === $plainText, "$label: opens with the owner password");
        $unlocked = PdfWriter::rewrite($r);
        $u = new PdfReader($unlocked);
        $check(!$u->isEncrypted() && $text($u) === $plainText && count($u->pages()) === count($r->pages()), "$label: unlocked copy is plain and intact");

        // Seal the unlocked copy, then protect it and fill the seal afterwards (the app's order).
        $st = new PdfStamper($unlocked);
        $st->page(0)->text('Helvetica', 12, 72, 100, 'Signed');
        $st->appendPage()->text('Helvetica', 12, 72, 700, 'Certificate');
        $st->sign($signer, 'SignMe test seal', 'Test');
        [$c, $d] = PdfCrypt::create('reader pw', random_bytes(16));
        $locked = PdfStamper::fillSignature(PdfWriter::rewrite(new PdfReader($st->outputUnsigned()), $c, $d), $signer);
        file_put_contents("$out/$fx-$name-signed-locked.pdf", $locked);
        $sigs = PdfSignatures::inspect($locked, sys_get_temp_dir());
        $check(count($sigs) === 1 && $sigs[0]['valid'] && $sigs[0]['wholeFile'], "$label: protected signed copy has a valid seal over the whole file");
        $l = new PdfReader($locked, 'reader pw');
        $check(str_contains($text($l), 'Signed') && count($l->pages()) === count($r->pages()) + 1, "$label: protected signed copy opens with its password");
        try { new PdfReader($locked); $check(false, "$label: protected signed copy needs its password"); }
        catch (PdfPasswordException) { $check(true, "$label: protected signed copy needs its password"); }
    }
}

echo $fail ? "\n$fail FAILED\n" : "\nALL PASSED\n";
exit($fail ? 1 : 0);
