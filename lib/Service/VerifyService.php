<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Db\Store;
use OCA\SignMe\Pdf\PdfSignatures;

/** Matches a PDF against completed envelopes by SHA-256. */
class VerifyService
{
    public function __construct(private Store $store, private AuditService $audit, private EnvelopeService $envelopes, private SealService $seal)
    {
    }

    /**
     * @return array{result:string,sha256:string,envelope?:array,owner?:array,recipients?:array,chainOk?:bool}
     *   result: genuine | original | nomatch
     */
    public function check(string $bytes): array
    {
        return $this->match($bytes) + ['seal' => $this->sealOf($bytes)];
    }

    /**
     * The digital signature covering the end of the file (or the last one found), with a plain-language status.
     * @return array{ok: bool, text: string, signer: ?string, fingerprint: ?string, ours: bool}|null
     */
    public function sealOf(string $bytes): ?array
    {
        $sigs = PdfSignatures::inspect($bytes, $this->seal->tempDir());
        if (!$sigs) return null;
        $s = PdfSignatures::covering($sigs) ?? end($sigs);
        $ours = $s['fingerprint'] !== null && in_array($s['fingerprint'], $this->seal->knownFingerprints(), true);
        $who = $s['signer'] ? '"' . $s['signer'] . '"' . ($ours ? ' ' . L::t('(this Nextcloud\'s seal)') : '') : L::t('an unknown signer');
        if ($s['valid'] && $s['wholeFile']) {
            $text = L::t('Digital seal intact: sealed by %s, nothing changed since.', [$who]);
        } elseif ($s['valid']) {
            $text = L::t('The PDF was changed after it was sealed by %s.', [$who]);
        } else {
            $text = L::t('Digital seal broken: this PDF no longer matches the seal by %s.', [$who]);
        }
        $ts = $s['timestamp'] ?? null;
        if ($ts !== null) {
            $text .= ' ' . ($ts['valid']
                ? L::t('Trusted timestamp from %1$s: sealed %2$s.', [$ts['authority'] ?? L::t('a timestamp service'), L::time($ts['time'])])
                : L::t('It carries a trusted timestamp that does not check out.'));
        }
        return ['ok' => $s['valid'] && $s['wholeFile'], 'text' => $text, 'timestamp' => $ts, 'signer' => $s['signer'], 'fingerprint' => $s['fingerprint'], 'ours' => $ours];
    }

    private function match(string $bytes): array
    {
        $hash = hash('sha256', $bytes);
        $env = $this->store->envelopeByHash('final_sha256', $hash);
        if ($env && $env['status'] === 'completed') {
            return [
                'result' => 'genuine',
                'sha256' => $hash,
                'envelope' => $env,
                'owner' => $this->envelopes->owner($env),
                'recipients' => $this->store->recipients((int) $env['id']),
                'chainOk' => $this->audit->verify((int) $env['id']),
            ];
        }
        $env = $this->store->envelopeByHash('original_sha256', $hash) ?? $this->store->envelopeByHash('upload_sha256', $hash);
        if ($env && $env['status'] !== 'draft') {
            return ['result' => 'original', 'sha256' => $hash, 'envelope' => $env, 'owner' => $this->envelopes->owner($env)];
        }
        return ['result' => 'nomatch', 'sha256' => $hash];
    }

    /** A JSON-safe summary for the Files action and API. */
    public function summary(array $v): array
    {
        $out = ['result' => $v['result'], 'sha256' => $v['sha256'], 'seal' => $v['seal'] ?? null];
        if (isset($v['envelope'])) {
            $e = $v['envelope'];
            $out['title'] = $e['title'];
            $out['envelopeId'] = $e['uid'];
            $out['sender'] = $v['owner']['name'];
            $out['completedAt'] = $e['completed_at'] ? L::time($e['completed_at']) : null;
        }
        if (isset($v['recipients'])) {
            $out['signers'] = array_map(fn($r) => ['name' => $r['name'], 'signedAt' => L::time($r['signed_at'])], $v['recipients']);
            $out['auditIntact'] = $v['chainOk'];
        }
        return $out;
    }
}
