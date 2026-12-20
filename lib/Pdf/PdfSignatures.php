<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/**
 * Finds and checks PDF digital signatures (adbe.pkcs7.detached / ETSI.CAdES.detached).
 * Each signature is checked cryptographically against the bytes it covers; the
 * signer's certificate chain is reported, not trusted.
 */
final class PdfSignatures
{
    /**
     * @return list<array{valid: bool, wholeFile: bool, signer: ?string, issuer: ?string, selfSigned: bool,
     *   fingerprint: ?string, error: ?string, timestamp: ?array{time: ?string, authority: ?string, valid: bool}}>
     */
    public static function inspect(string $pdf, string $tmpDir): array
    {
        if (!preg_match_all('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $m, PREG_SET_ORDER)) {
            return [];
        }
        $len = strlen($pdf);
        $out = [];
        foreach ($m as $hit) {
            [$a, $b, $c, $d] = array_map('intval', array_slice($hit, 1));
            $res = ['valid' => false, 'wholeFile' => false, 'signer' => null, 'issuer' => null, 'selfSigned' => false,
                'fingerprint' => null, 'error' => null, 'timestamp' => null];
            if ($a !== 0 || $b <= 0 || $c <= $b || $c + $d > $len || ($pdf[$b] ?? '') !== '<' || ($pdf[$c - 1] ?? '') !== '>') {
                $out[] = ['error' => 'Malformed signature byte range'] + $res;
                continue;
            }
            $res['wholeFile'] = $c + $d === $len;
            $der = self::derOnly((string) hex2bin(preg_replace('/[^0-9a-fA-F]/', '', substr($pdf, $b + 1, $c - $b - 2))));
            if ($der === null) {
                $out[] = ['error' => 'Signature value is not valid DER'] + $res;
                continue;
            }
            $out[] = self::check($der, substr($pdf, 0, $b) . substr($pdf, $c, $d), $tmpDir) + $res;
        }
        return $out;
    }

    /** The signature whose byte range ends at the end of the file, if any. */
    public static function covering(array $sigs): ?array
    {
        foreach (array_reverse($sigs) as $s) {
            if ($s['wholeFile']) return $s;
        }
        return null;
    }

    private static function check(string $der, string $data, string $tmpDir): array
    {
        $files = [];
        $tmp = function (string $bytes = '') use (&$files, $tmpDir): string {
            $f = tempnam($tmpDir, 'smsig');
            if ($f === false) throw new \RuntimeException('Cannot create temporary file');
            file_put_contents($f, $bytes);
            return $files[] = $f;
        };
        try {
            $sigFile = $tmp($der);
            $dataFile = $tmp($data);
            $certFile = $tmp();
            while (openssl_error_string() !== false);
            // NOVERIFY: check the signature over the data, but don't require a trusted chain.
            $ok = openssl_cms_verify($dataFile, OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED, $certFile, [], null, null, null, $sigFile, OPENSSL_ENCODING_DER);
            $r = ['valid' => $ok === true, 'timestamp' => null];
            try {
                $token = Timestamp::extract($der);
                if ($token !== null) {
                    $ti = Timestamp::info($token);
                    $r['timestamp'] = [
                        'time' => $ti['time'],
                        'authority' => Timestamp::authority($ti),
                        'valid' => $ti['algorithm'] === Timestamp::OID_SHA256
                            && hash_equals(hash('sha256', Timestamp::signatureValue($der), true), $ti['imprint'])
                            && Timestamp::verifyToken($token, $tmpDir),
                    ];
                }
            } catch (PdfException $e) {
                $r['timestamp'] = ['time' => null, 'authority' => null, 'valid' => false];
            }
            if ($ok !== true) {
                $r['error'] = 'The signature does not match the document';
            }
            $pem = (string) file_get_contents($certFile);
            if (!str_contains($pem, "BEGIN CERTIFICATE")) {
                // Signature did not verify: still name the certificate it carries.
                $certs = [];
                $p7 = "-----BEGIN PKCS7-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PKCS7-----\n";
                if (openssl_pkcs7_read($p7, $certs) && $certs) $pem = (string) $certs[0];
            }
            if (preg_match('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $cm)) {
                $x = openssl_x509_parse($cm[0]);
                if ($x) {
                    $r['signer'] = self::dn($x['subject'] ?? []);
                    $r['issuer'] = self::dn($x['issuer'] ?? []);
                    $r['selfSigned'] = ($x['subject'] ?? null) == ($x['issuer'] ?? null);
                    $r['fingerprint'] = strtoupper((string) openssl_x509_fingerprint($cm[0], 'sha256'));
                }
            }
            return $r;
        } catch (\Throwable $e) {
            return ['valid' => false, 'error' => $e->getMessage()];
        } finally {
            foreach ($files as $f) @unlink($f);
        }
    }

    /** Readable "CN, O" from a parsed DN. */
    public static function dn(array $dn): string
    {
        $pick = fn($k) => is_array($dn[$k] ?? null) ? implode(', ', $dn[$k]) : ($dn[$k] ?? null);
        return implode(', ', array_filter([$pick('CN'), $pick('O')])) ?: '(unnamed)';
    }

    /** Cuts the zero padding after a DER SEQUENCE by reading its length header. */
    private static function derOnly(string $bin): ?string
    {
        if (strlen($bin) < 2 || ord($bin[0]) !== 0x30) return null;
        $l = ord($bin[1]);
        $head = 2;
        if ($l & 0x80) {
            $n = $l & 0x7f;
            if ($n < 1 || $n > 4 || strlen($bin) < 2 + $n) return null;
            $l = 0;
            for ($i = 0; $i < $n; $i++) $l = ($l << 8) | ord($bin[2 + $i]);
            $head += $n;
        }
        return strlen($bin) >= $head + $l ? substr($bin, 0, $head + $l) : null;
    }
}
