<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Pdf\PdfException;
use OCA\SignMe\Pdf\PdfSignatures;
use OCA\SignMe\Pdf\PdfStamper;
use OCA\SignMe\Pdf\Timestamp;
use OCP\Http\Client\IClientService;
use OCP\Defaults;
use OCP\IAppConfig;
use OCP\ITempManager;
use OCP\IURLGenerator;
use OCP\Security\ICrypto;

/**
 * The certificate SignMe seals completed documents with (a PDF digital signature).
 * Mode "self": a self-signed certificate generated on this server (the default).
 * Mode "custom": a certificate + key imported from a PKCS#12 file.
 * Mode "off": no digital seal.
 * The private key is stored encrypted with Nextcloud's secret.
 */
class SealService
{
    public const MODES = ['self', 'custom', 'off'];
    private const APP = 'signme';

    public function __construct(
        private IAppConfig $config,
        private ICrypto $crypto,
        private ITempManager $temp,
        private Defaults $defaults,
        private IURLGenerator $urls,
        private IClientService $http,
    ) {
    }

    /** Result of the timestamp added by the last signing, or why it failed. */
    public ?array $lastTimestamp = null;
    public ?string $timestampError = null;

    /** URL of the RFC 3161 timestamp service, or '' when timestamps are off. */
    public function tsaUrl(): string
    {
        return $this->config->getValueString(self::APP, 'tsa_url', '');
    }

    /**
     * Turns trusted timestamps on (after a test request to the service) or off.
     * @return array{time: string, authority: ?string}|null the test timestamp
     */
    public function setTsa(bool $enabled, string $url): ?array
    {
        if (!$enabled) {
            $this->config->setValueString(self::APP, 'tsa_url', '');
            return null;
        }
        $url = trim($url);
        if (!preg_match('#^https?://[^\s/]+#i', $url) || strlen($url) > 500) {
            throw new SealException(L::t('Enter the web address of a timestamp service, starting with http:// or https://.'));
        }
        try {
            $t = $this->timestamp($url, random_bytes(32));
        } catch (\Throwable $e) {
            throw new SealException(L::t('That timestamp service did not work: %s', [$e->getMessage()]));
        }
        $this->config->setValueString(self::APP, 'tsa_url', $url);
        $i = Timestamp::info($t);
        return ['time' => $i['time'], 'authority' => Timestamp::authority($i)];
    }

    /** Asks the timestamp service to timestamp $data (only its SHA-256 leaves this server). Returns the token. */
    public function timestamp(string $url, string $data): string
    {
        $hash = hash('sha256', $data, true);
        $nonce = random_bytes(8);
        $resp = $this->http->newClient()->post($url, [
            'body' => Timestamp::request($hash, $nonce),
            'headers' => ['Content-Type' => 'application/timestamp-query', 'Accept' => 'application/timestamp-reply'],
            'timeout' => 20,
        ]);
        $token = Timestamp::tokenFromResponse((string) $resp->getBody(), $hash, $nonce);
        if (!Timestamp::verifyToken($token, $this->tempDir())) {
            throw new PdfException('the timestamp\'s own signature does not check out');
        }
        return $token;
    }

    public function mode(): string
    {
        $m = $this->config->getValueString(self::APP, 'seal_mode', 'self');
        return in_array($m, self::MODES, true) ? $m : 'self';
    }

    public function setMode(string $mode): void
    {
        if (!in_array($mode, self::MODES, true)) throw new SealException(L::t('Unknown seal mode.'));
        if ($mode === 'custom' && $this->stored('custom') === null) {
            throw new SealException(L::t('Upload a certificate first.'));
        }
        $this->config->setValueString(self::APP, 'seal_mode', $mode);
    }

    /** Certificate details for the admin page and the certificate of completion, or null when sealing is off. */
    public function info(?string $mode = null): ?array
    {
        $mode ??= $this->mode();
        if ($mode === 'off') return null;
        $s = $this->stored($mode);
        if ($s === null) return null;
        $x = openssl_x509_parse($s['cert']) ?: [];
        return [
            'mode' => $mode,
            'subject' => PdfSignatures::dn($x['subject'] ?? []),
            'issuer' => PdfSignatures::dn($x['issuer'] ?? []),
            'selfSigned' => ($x['subject'] ?? null) == ($x['issuer'] ?? null),
            'validFrom' => isset($x['validFrom_time_t']) ? gmdate('Y-m-d', (int) $x['validFrom_time_t']) : null,
            'validTo' => isset($x['validTo_time_t']) ? gmdate('Y-m-d', (int) $x['validTo_time_t']) : null,
            'expired' => isset($x['validTo_time_t']) && $x['validTo_time_t'] < time(),
            'fingerprint' => strtoupper((string) openssl_x509_fingerprint($s['cert'], 'sha256')),
        ];
    }

    /**
     * Signing callback for PdfStamper::sign(), or null when sealing is off.
     * @return array{sign: callable(string): string, name: string, info: array}|null
     */
    public function signer(): ?array
    {
        $mode = $this->mode();
        if ($mode === 'off') return null;
        if ($mode === 'self' && $this->stored('self') === null) $this->generate();
        $s = $this->stored($mode);
        $info = $this->info($mode);
        if ($s === null || $info === null) throw new SealException('No seal certificate is configured.');
        if ($info['expired']) throw new SealException('The seal certificate expired on ' . $info['validTo'] . '.');
        $key = $this->crypto->decrypt($s['key']);
        $tsa = $this->tsaUrl();
        $this->lastTimestamp = $this->timestampError = null;
        return [
            'sign' => function (string $data) use ($s, $key, $tsa): string {
                $der = $this->cmsSign($data, $s['cert'], $key, $s['chain']);
                if ($tsa === '') return $der;
                // A missing timestamp never blocks sealing: the seal is applied without one and the audit trail says why.
                try {
                    $token = $this->timestamp($tsa, Timestamp::signatureValue($der));
                    $i = Timestamp::info($token);
                    $this->lastTimestamp = ['time' => $i['time'], 'authority' => Timestamp::authority($i), 'url' => $tsa];
                    return Timestamp::embed($der, $token);
                } catch (\Throwable $e) {
                    $this->timestampError = $e->getMessage();
                    return $der;
                }
            },
            'name' => preg_replace('/,.*$/', '', $info['subject']),
            'info' => $info + ['tsa' => $tsa !== '' ? (string) parse_url($tsa, PHP_URL_HOST) : null],
            // Room for the timestamp token and its certificates.
            'reserve' => $tsa !== '' ? 2 * PdfStamper::SIGNATURE_RESERVE : PdfStamper::SIGNATURE_RESERVE,
        ];
    }

    /** Creates (or replaces) this server's self-signed seal certificate, valid for 10 years. */
    public function generate(): void
    {
        $cnf = ['config' => __DIR__ . '/../../resources/openssl.cnf', 'digest_alg' => 'sha256'];
        $this->clearErrors();
        $key = openssl_pkey_new($cnf + ['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 3072]);
        if ($key === false) throw new SealException('Could not create a key: ' . $this->lastError());
        $host = parse_url($this->urls->getAbsoluteURL('/'), PHP_URL_HOST) ?: 'localhost';
        $dn = ['commonName' => 'SignMe document seal', 'organizationName' => mb_substr($this->defaults->getName() . ' (' . $host . ')', 0, 64)];
        $csr = openssl_csr_new($dn, $key, $cnf);
        $cert = $csr ? openssl_csr_sign($csr, null, $key, 3650, $cnf, random_int(1, PHP_INT_MAX)) : false;
        if ($cert === false || !openssl_x509_export($cert, $certPem) || !openssl_pkey_export($key, $keyPem, null, $cnf)) {
            throw new SealException('Could not create the certificate: ' . $this->lastError());
        }
        $this->store('self', $certPem, $keyPem, '');
    }

    /** Imports a certificate and private key from a PKCS#12 (.p12 / .pfx) file. */
    public function import(string $p12, string $password): void
    {
        $this->clearErrors();
        if (!openssl_pkcs12_read($p12, $parts, $password)) {
            throw new SealException(L::t('Could not open the certificate file. Check the password. Files exported with old encryption (RC2/3DES) may need re-exporting with AES.'));
        }
        if (empty($parts['cert']) || empty($parts['pkey'])) throw new SealException(L::t('The file must contain both a certificate and its private key.'));
        if (!openssl_x509_check_private_key($parts['cert'], $parts['pkey'])) throw new SealException(L::t('The private key does not belong to the certificate.'));
        $x = openssl_x509_parse($parts['cert']);
        if (!$x || ($x['validTo_time_t'] ?? 0) < time()) throw new SealException(L::t('That certificate has expired.'));
        if (!openssl_pkey_export($parts['pkey'], $keyPem, null, ['config' => __DIR__ . '/../../resources/openssl.cnf'])) {
            throw new SealException('Could not read the private key: ' . $this->lastError());
        }
        $chain = implode("\n", array_map('trim', $parts['extracerts'] ?? []));
        $this->store('custom', $parts['cert'], $keyPem, $chain);
        $this->config->setValueString(self::APP, 'seal_mode', 'custom');
    }

    private function store(string $mode, string $cert, string $keyPem, string $chain): void
    {
        $this->config->setValueString(self::APP, "seal_{$mode}_cert", $cert, lazy: true);
        $this->config->setValueString(self::APP, "seal_{$mode}_chain", $chain, lazy: true);
        $this->config->setValueString(self::APP, "seal_{$mode}_key", $this->crypto->encrypt($keyPem), lazy: true, sensitive: true);
        $known = $this->knownFingerprints();
        $known[] = strtoupper((string) openssl_x509_fingerprint($cert, 'sha256'));
        $this->config->setValueString(self::APP, 'seal_history', json_encode(array_values(array_unique($known))), lazy: true);
    }

    /** SHA-256 fingerprints of every seal certificate this server has used. @return string[] */
    public function knownFingerprints(): array
    {
        $v = json_decode($this->config->getValueString(self::APP, 'seal_history', '[]', lazy: true), true);
        return is_array($v) ? array_values(array_filter($v, 'is_string')) : [];
    }

    /** @return array{cert: string, key: string, chain: string}|null */
    private function stored(string $mode): ?array
    {
        if ($mode === 'off') return null;
        $cert = $this->config->getValueString(self::APP, "seal_{$mode}_cert", '', lazy: true);
        $key = $this->config->getValueString(self::APP, "seal_{$mode}_key", '', lazy: true);
        if ($cert === '' || $key === '') return null;
        return ['cert' => $cert, 'key' => $key, 'chain' => $this->config->getValueString(self::APP, "seal_{$mode}_chain", '', lazy: true)];
    }

    private function cmsSign(string $data, string $cert, string $key, string $chain): string
    {
        $dir = $this->temp->getTempBaseDir();
        $files = [];
        try {
            foreach (['in' => $data, 'out' => '', 'chain' => $chain] as $k => $bytes) {
                $files[$k] = tempnam($dir, 'smseal') ?: throw new SealException('Cannot create a temporary file.');
                file_put_contents($files[$k], $bytes);
            }
            $this->clearErrors();
            $ok = openssl_cms_sign($files['in'], $files['out'], $cert, $key, null,
                OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER, $chain !== '' ? $files['chain'] : null);
            $der = (string) file_get_contents($files['out']);
            if (!$ok || $der === '') throw new SealException('Signing failed: ' . $this->lastError());
            return $der;
        } finally {
            foreach ($files as $f) @unlink($f);
        }
    }

    public function tempDir(): string
    {
        return $this->temp->getTempBaseDir();
    }

    private function clearErrors(): void
    {
        while (openssl_error_string() !== false);
    }

    private function lastError(): string
    {
        $last = 'unknown OpenSSL error';
        while (($e = openssl_error_string()) !== false) $last = $e;
        return $last;
    }
}
