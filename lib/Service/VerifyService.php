<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCA\SignMe\Db\Store;

/** Matches a PDF against completed envelopes by SHA-256. */
class VerifyService
{
    public function __construct(private Store $store, private AuditService $audit, private EnvelopeService $envelopes)
    {
    }

    /**
     * @return array{result:string,sha256:string,envelope?:array,owner?:array,recipients?:array,chainOk?:bool}
     *   result: genuine | original | nomatch
     */
    public function check(string $bytes): array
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
        $env = $this->store->envelopeByHash('original_sha256', $hash);
        if ($env && $env['status'] !== 'draft') {
            return ['result' => 'original', 'sha256' => $hash, 'envelope' => $env, 'owner' => $this->envelopes->owner($env)];
        }
        return ['result' => 'nomatch', 'sha256' => $hash];
    }

    /** A JSON-safe summary for the Files action and API. */
    public function summary(array $v): array
    {
        $out = ['result' => $v['result'], 'sha256' => $v['sha256']];
        if (isset($v['envelope'])) {
            $e = $v['envelope'];
            $out['title'] = $e['title'];
            $out['envelopeId'] = $e['uid'];
            $out['sender'] = $v['owner']['name'];
            $out['completedAt'] = $e['completed_at'] ? Util::fmtTime($e['completed_at']) : null;
        }
        if (isset($v['recipients'])) {
            $out['signers'] = array_map(fn($r) => ['name' => $r['name'], 'signedAt' => Util::fmtTime($r['signed_at'])], $v['recipients']);
            $out['auditIntact'] = $v['chainOk'];
        }
        return $out;
    }
}
