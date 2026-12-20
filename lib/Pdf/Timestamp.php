<?php
declare(strict_types=1);

namespace OCA\SignMe\Pdf;

/**
 * RFC 3161 trusted timestamps on CMS signatures (CAdES / PAdES "signature timestamp").
 * A timestamp authority signs the SHA-256 of the seal's signature value together with the
 * time, and the token is stored as an unsigned attribute of the signer, where PDF readers
 * look for it.
 */
final class Timestamp
{
    public const OID_SIGNED_DATA = '1.2.840.113549.1.7.2';
    public const OID_TST_INFO = '1.2.840.113549.1.9.16.1.4';
    public const OID_TOKEN_ATTR = '1.2.840.113549.1.9.16.2.14';
    public const OID_SHA256 = '2.16.840.1.101.3.4.2.1';

    /** TimeStampReq for a SHA-256 hash, asking for the TSA certificate in the reply. */
    public static function request(string $hash, string $nonce): string
    {
        return Der::seq(
            Der::uint("\1"),
            Der::seq(Der::seq(Der::oid(self::OID_SHA256), "\x05\x00"), Der::wrap(0x04, $hash)),
            Der::uint($nonce),
            "\x01\x01\xff",
        );
    }

    /**
     * Checks a TimeStampResp and returns the token in it.
     * @throws PdfException when the TSA refused, or the token is not for this hash and nonce
     */
    public static function tokenFromResponse(string $resp, string $hash, string $nonce): string
    {
        try {
            $kids = Der::children(Der::element($resp));
            $status = Der::children($kids[0] ?? '');
            $code = ord(substr(Der::content($status[0] ?? "\x02\x01\xff"), -1));
        } catch (PdfException $e) {
            throw new PdfException('The timestamp service sent a reply that is not a timestamp');
        }
        if ($code > 1 || !isset($kids[1])) {
            throw new PdfException('The timestamp service refused the request (status ' . $code . ')');
        }
        $token = $kids[1];
        $info = self::info($token);
        if (!hash_equals($hash, $info['imprint'])) throw new PdfException('The timestamp is for a different document');
        if ($info['nonce'] !== null && ltrim($info['nonce'], "\0") !== ltrim($nonce, "\0")) {
            throw new PdfException('The timestamp reply does not match the request');
        }
        return $token;
    }

    /**
     * The contents of a timestamp token.
     * @return array{time: string, imprint: string, algorithm: string, nonce: ?string, certificates: list<string>}
     */
    public static function info(string $token): array
    {
        $ci = Der::children($token);
        if (Der::oidString($ci[0] ?? "\x06\x00") !== self::OID_SIGNED_DATA) throw new PdfException('Not a timestamp token');
        $sd = Der::children(Der::children($ci[1])[0]);
        $encap = Der::children($sd[2]);
        if (Der::oidString($encap[0]) !== self::OID_TST_INFO || !isset($encap[1])) throw new PdfException('Not a timestamp token');
        $tst = Der::children(Der::content(Der::children($encap[1])[0]));
        $mi = Der::children($tst[2]);
        $time = Der::content($tst[4]);
        if (!preg_match('/^(\d{4})(\d\d)(\d\d)(\d\d)(\d\d)(\d\d)(?:[.,]\d+)?Z$/', $time, $t)) throw new PdfException('Bad timestamp time');
        $nonce = null;
        foreach (array_slice($tst, 5) as $el) {
            if (Der::tag($el) === 0x02) {
                $nonce = Der::content($el);
                break;
            }
        }
        $certs = [];
        foreach ($sd as $el) {
            if (Der::tag($el) === 0xA0) {
                foreach (Der::children($el) as $c) {
                    if (Der::tag($c) === 0x30) $certs[] = $c;
                }
            }
        }
        return [
            'time' => "$t[1]-$t[2]-$t[3]T$t[4]:$t[5]:$t[6]Z",
            'imprint' => Der::content($mi[1]),
            'algorithm' => Der::oidString(Der::children($mi[0])[0]),
            'nonce' => $nonce,
            'certificates' => $certs,
        ];
    }

    /** The signer's signature value inside a CMS SignedData: what a signature timestamp covers. */
    public static function signatureValue(string $cms): string
    {
        foreach (self::signerInfo($cms)['kids'] as $el) {
            if (Der::tag($el) === 0x04) return Der::content($el);
        }
        throw new PdfException('The signature has no signature value');
    }

    /** Adds a timestamp token to the first signer of a CMS SignedData. */
    public static function embed(string $cms, string $token): string
    {
        $s = self::signerInfo($cms);
        $attr = Der::seq(Der::oid(self::OID_TOKEN_ATTR), Der::set($token));
        $kids = $s['kids'];
        $last = end($kids);
        if (Der::tag($last) === 0xA1) {
            $kids[count($kids) - 1] = Der::wrap(0xA1, Der::content($last) . $attr);
        } else {
            $kids[] = Der::wrap(0xA1, $attr);
        }
        $infos = $s['infos'];
        $infos[0] = Der::seq(...$kids);
        $sd = $s['sd'];
        $sd[count($sd) - 1] = Der::set(...$infos);
        return Der::seq($s['ci'][0], Der::wrap(0xA0, Der::seq(...$sd)));
    }

    /** The timestamp token on the first signer, if any. */
    public static function extract(string $cms): ?string
    {
        $kids = self::signerInfo($cms)['kids'];
        $last = end($kids);
        if (Der::tag($last) !== 0xA1) return null;
        foreach (Der::children($last) as $attr) {
            $a = Der::children($attr);
            if (Der::oidString($a[0]) === self::OID_TOKEN_ATTR) return Der::children($a[1])[0] ?? null;
        }
        return null;
    }

    /** Checks the TSA's signature on a token (the chain is reported, not trusted). */
    public static function verifyToken(string $token, string $tmpDir): bool
    {
        $files = [];
        try {
            foreach (['in' => $token, 'certs' => '', 'content' => ''] as $k => $bytes) {
                $files[$k] = tempnam($tmpDir, 'smtst') ?: throw new PdfException('Cannot create a temporary file');
                file_put_contents($files[$k], $bytes);
            }
            while (openssl_error_string() !== false);
            return openssl_cms_verify($files['in'], OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY, $files['certs'], [], null,
                $files['content'], null, null, OPENSSL_ENCODING_DER) === true;
        } finally {
            foreach ($files as $f) @unlink($f);
        }
    }

    /** Name of the timestamp authority: its time-stamping certificate that is not a CA. */
    public static function authority(array $info): ?string
    {
        $fallback = null;
        foreach ($info['certificates'] as $der) {
            $x = openssl_x509_parse("-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END CERTIFICATE-----\n");
            if (!$x) continue;
            $name = PdfSignatures::dn($x['subject'] ?? []);
            $fallback ??= $name;
            $isCa = str_contains((string) ($x['extensions']['basicConstraints'] ?? ''), 'CA:TRUE');
            if (!$isCa && str_contains((string) ($x['extensions']['extendedKeyUsage'] ?? ''), 'Time Stamping')) return $name;
        }
        return $fallback;
    }

    private static function signerInfo(string $cms): array
    {
        $ci = Der::children(Der::element($cms));
        if (Der::oidString($ci[0] ?? "\x06\x00") !== self::OID_SIGNED_DATA || !isset($ci[1])) throw new PdfException('Not a CMS signature');
        $sd = Der::children(Der::children($ci[1])[0]);
        $infos = Der::children(end($sd));
        if (!$infos) throw new PdfException('The signature has no signer');
        return ['ci' => $ci, 'sd' => $sd, 'infos' => $infos, 'kids' => Der::children($infos[0])];
    }
}
