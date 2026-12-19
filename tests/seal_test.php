<?php
// Standalone test for PDF digital seals: php tests/seal_test.php (needs the openssl extension).
declare(strict_types=1);

spl_autoload_register(function (string $c) {
    $p = 'OCA\\SignMe\\Pdf\\';
    if (str_starts_with($c, $p)) require __DIR__ . '/../lib/Pdf/' . substr($c, strlen($p)) . '.php';
});

use OCA\SignMe\Pdf\PdfSignatures;
use OCA\SignMe\Pdf\PdfStamper;

$out = __DIR__ . '/output';
@mkdir($out);
$cnf = ['config' => __DIR__ . '/../resources/openssl.cnf', 'digest_alg' => 'sha256'];
$key = openssl_pkey_new($cnf + ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]) or die("keygen failed\n");
$csr = openssl_csr_new(['commonName' => 'SignMe test seal', 'organizationName' => 'SignMe tests'], $key, $cnf) or die("csr failed\n");
$cert = openssl_csr_sign($csr, null, $key, 30, $cnf, random_int(1, PHP_INT_MAX)) or die("cert failed\n");
openssl_x509_export($cert, $certPem);
openssl_pkey_export($key, $keyPem, null, $cnf);

$signer = function (string $data) use ($certPem, $keyPem): string {
    $in = tempnam(sys_get_temp_dir(), 'sm');
    $o = tempnam(sys_get_temp_dir(), 'sm');
    file_put_contents($in, $data);
    $ok = openssl_cms_sign($in, $o, $certPem, $keyPem, null, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER);
    $der = (string) file_get_contents($o);
    unlink($in); unlink($o);
    if (!$ok) throw new RuntimeException('cms sign failed: ' . openssl_error_string());
    return $der;
};

$fail = 0;
$check = function (bool $cond, string $what) use (&$fail) { echo ($cond ? 'PASS ' : 'FAIL ') . $what . "\n"; if (!$cond) $fail++; };

foreach (['classic', 'xref-stream'] as $name) {
    $st = new PdfStamper((string) file_get_contents(__DIR__ . "/fixtures/$name.pdf"));
    $st->page(0)->text('Helvetica', 12, 72, 100, 'Stamped field');
    $st->appendPage()->text('Helvetica', 12, 72, 700, 'Certificate page');
    $st->sign($signer, 'SignMe test seal', 'Test');
    $pdf = $st->output();
    file_put_contents("$out/$name-sealed.pdf", $pdf);

    $sigs = PdfSignatures::inspect($pdf, sys_get_temp_dir());
    $s = PdfSignatures::covering($sigs);
    $check(count($sigs) === 1 && $s !== null, "$name: one signature covering the whole file");
    $check($s !== null && $s['valid'], "$name: signature is valid");
    $check(($s['signer'] ?? '') === 'SignMe test seal, SignMe tests', "$name: signer name read from certificate");
    $check(!empty($s['selfSigned']), "$name: self-signed detected");

    $bad = $pdf;
    $bad[200] = $bad[200] === 'X' ? 'Y' : 'X'; // inside the original document
    $s = PdfSignatures::covering(PdfSignatures::inspect($bad, sys_get_temp_dir()));
    $check($s !== null && !$s['valid'], "$name: one changed byte breaks the signature");
    $check(($s['signer'] ?? '') === 'SignMe test seal, SignMe tests', "$name: signer still named on a broken signature");

    $appended = $pdf . "1 0 obj\n<<>>\nendobj\n";
    $sigs = PdfSignatures::inspect($appended, sys_get_temp_dir());
    $check(PdfSignatures::covering($sigs) === null && $sigs[0]['valid'], "$name: appended changes are detected as not covered");
}
echo $fail ? "$fail FAILED\n" : "ALL PASSED\n";
exit($fail ? 1 : 0);
