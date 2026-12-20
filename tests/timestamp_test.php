<?php
// Standalone test for RFC 3161 timestamps: php tests/timestamp_test.php (needs the openssl extension).
// Set SIGNME_TSA_URL (e.g. http://timestamp.digicert.com) to also test against a live timestamp service.
declare(strict_types=1);

spl_autoload_register(function (string $c) {
    $p = 'OCA\\SignMe\\Pdf\\';
    if (str_starts_with($c, $p)) require __DIR__ . '/../lib/Pdf/' . substr($c, strlen($p)) . '.php';
});

use OCA\SignMe\Pdf\Der;
use OCA\SignMe\Pdf\PdfSignatures;
use OCA\SignMe\Pdf\PdfStamper;
use OCA\SignMe\Pdf\Timestamp;

$fail = 0;
$check = function (bool $cond, string $what) use (&$fail) { echo ($cond ? 'PASS ' : 'FAIL ') . $what . "\n"; if (!$cond) $fail++; };
$tmp = sys_get_temp_dir();

// DER basics
$check(Der::oidString(Der::oid(Timestamp::OID_TOKEN_ATTR)) === Timestamp::OID_TOKEN_ATTR, 'OID round trip');
$check(Der::content(Der::wrap(0x04, str_repeat('x', 300))) === str_repeat('x', 300), 'long length round trip');
$check(Der::uint("\x80") === "\x02\x02\x00\x80", 'positive INTEGER gets a leading zero');
$req = Timestamp::request(str_repeat("\1", 32), "\x12\x34");
$kids = Der::children($req);
$check(count($kids) === 4 && Der::content($kids[0]) === "\1" && $kids[3] === "\x01\x01\xff", 'request: version, imprint, nonce, certReq');
$check(Der::oidString(Der::children(Der::children($kids[1])[0])[0]) === Timestamp::OID_SHA256, 'request asks for SHA-256');

// A real DigiCert token, stored as a fixture
$token = (string) file_get_contents(__DIR__ . '/fixtures/tst-digicert.der');
$info = Timestamp::info($token);
$check((bool) preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $info['time']), 'token time parsed: ' . $info['time']);
$check(strlen($info['imprint']) === 32 && $info['algorithm'] === Timestamp::OID_SHA256, 'token imprint is SHA-256');
$check(str_contains((string) Timestamp::authority($info), 'DigiCert'), 'authority: ' . Timestamp::authority($info));
$check(Timestamp::verifyToken($token, $tmp), 'TSA signature on the token checks out');
$broken = $token;
$broken[strlen($broken) - 40] = chr(ord($broken[strlen($broken) - 40]) ^ 1);
$check(!Timestamp::verifyToken($broken, $tmp), 'a changed token fails its check');

// Seal a PDF, then embed tokens into its signature
$cnf = ['config' => __DIR__ . '/../resources/openssl.cnf', 'digest_alg' => 'sha256'];
$key = openssl_pkey_new($cnf + ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
$cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'SignMe test seal'], $key, $cnf), null, $key, 30, $cnf, 1);
openssl_x509_export($cert, $certPem);
openssl_pkey_export($key, $keyPem, null, $cnf);
$cms = function (string $data) use ($certPem, $keyPem): string {
    [$in, $o] = [tempnam(sys_get_temp_dir(), 'sm'), tempnam(sys_get_temp_dir(), 'sm')];
    file_put_contents($in, $data);
    openssl_cms_sign($in, $o, $certPem, $keyPem, null, OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER);
    $der = (string) file_get_contents($o);
    unlink($in); unlink($o);
    return $der;
};
$seal = function (callable $signer): string {
    $st = new PdfStamper((string) file_get_contents(__DIR__ . '/fixtures/classic.pdf'));
    $st->appendPage()->text('Helvetica', 12, 72, 700, 'Certificate page');
    $st->sign($signer, 'SignMe test seal', 'Test', 2 * PdfStamper::SIGNATURE_RESERVE);
    return PdfStamper::fillSignature($st->outputUnsigned(), $signer, 2 * PdfStamper::SIGNATURE_RESERVE);
};

$pdf = $seal(function (string $data) use ($cms, $token): string {
    $der = $cms($data);
    $with = Timestamp::embed($der, $token);
    $GLOBALS['roundtrip'] = Timestamp::extract($with) === $token && Timestamp::extract($der) === null
        && Timestamp::signatureValue($with) === Timestamp::signatureValue($der);
    return $with;
});
$check($GLOBALS['roundtrip'], 'embed and extract round trip, signature value unchanged');
$s = PdfSignatures::covering(PdfSignatures::inspect($pdf, $tmp));
$check($s !== null && $s['valid'], 'seal still valid with a timestamp attribute added');
$check(($s['timestamp']['time'] ?? null) === $info['time'], 'timestamp found by the verifier');
$check(isset($s['timestamp']) && $s['timestamp']['valid'] === false, 'a token for other data is reported as not checking out');

$url = getenv('SIGNME_TSA_URL') ?: '';
if ($url !== '') {
    $live = function (string $data) use ($url): string {
        $hash = hash('sha256', $data, true);
        $nonce = random_bytes(8);
        $resp = file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST',
            'header' => "Content-Type: application/timestamp-query\r\n", 'content' => Timestamp::request($hash, $nonce), 'timeout' => 20]]));
        return Timestamp::tokenFromResponse((string) $resp, $hash, $nonce);
    };
    $pdf = $seal(fn(string $data): string => Timestamp::embed($der = $cms($data), $live(Timestamp::signatureValue($der))));
    @mkdir(__DIR__ . '/output');
    file_put_contents(__DIR__ . '/output/timestamped.pdf', $pdf);
    $s = PdfSignatures::covering(PdfSignatures::inspect($pdf, $tmp));
    $check($s !== null && $s['valid'] && ($s['timestamp']['valid'] ?? false), "live: sealed and timestamped by $url (" . ($s['timestamp']['authority'] ?? '?') . ')');
    try {
        $hash = hash('sha256', 'x', true);
        $nonce = random_bytes(8);
        $resp = file_get_contents($url, false, stream_context_create(['http' => ['method' => 'POST',
            'header' => "Content-Type: application/timestamp-query\r\n", 'content' => Timestamp::request($hash, $nonce), 'timeout' => 20]]));
        Timestamp::tokenFromResponse((string) $resp, hash('sha256', 'y', true), $nonce);
        $check(false, 'live: reply for another hash is rejected');
    } catch (\OCA\SignMe\Pdf\PdfException $e) {
        $check(true, 'live: reply for another hash is rejected');
    }
} else {
    echo "SKIP live timestamp service test (set SIGNME_TSA_URL)\n";
}

echo $fail ? "$fail FAILED\n" : "ALL PASSED\n";
exit($fail ? 1 : 0);
