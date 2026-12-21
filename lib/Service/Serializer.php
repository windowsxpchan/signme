<?php
declare(strict_types=1);

namespace OCA\SignMe\Service;

use OCP\IURLGenerator;

/** The public shape of envelopes, recipients and templates, shared by the REST API and webhooks. */
class Serializer
{
    public function __construct(private IURLGenerator $urls)
    {
    }

    public function envelope(array $env, ?array $recipients = null): array
    {
        $out = [
            'id' => (string) $env['uid'],
            'title' => (string) $env['title'],
            'status' => (string) $env['status'],
            'owner' => (string) $env['owner_uid'],
            'createdAt' => $env['created_at'] ?: null,
            'sentAt' => $env['sent_at'] ?: null,
            'completedAt' => $env['completed_at'] ?: null,
            'expiresAt' => $env['expires_at'] ?? null ?: null,
            'pageCount' => (int) $env['page_count'],
            'sequential' => (bool) $env['sequential'],
            'url' => $this->urls->linkToRouteAbsolute('signme.page.show', ['uid' => $env['uid']]),
        ];
        if (!empty($env['final_sha256'])) {
            $out['signedSha256'] = (string) $env['final_sha256'];
        }
        if ($recipients !== null) {
            $out['recipients'] = array_map([$this, 'recipient'], $recipients);
        }
        return $out;
    }

    public function recipient(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'email' => (string) $r['email'] ?: null,
            'userId' => $r['user_id'] ?: null,
            'role' => (string) ($r['role'] ?? '') ?: null,
            'order' => (int) $r['routing_order'],
            'status' => (string) $r['status'],
            'inPerson' => !empty($r['in_person']),
            'accessCode' => !empty($r['access_code']),
            'signedAt' => $r['signed_at'] ?: null,
            'declineReason' => $r['status'] === 'declined' ? ((string) $r['decline_reason'] ?: null) : null,
        ];
    }

    public function template(array $t, array $roles): array
    {
        return [
            'id' => (string) $t['uid'],
            'name' => (string) $t['name'],
            'title' => (string) $t['title'],
            'owner' => (string) $t['owner_uid'],
            'pageCount' => (int) $t['page_count'],
            'roles' => array_map(fn($r) => ['role' => (string) $r['role'], 'order' => (int) ($r['order'] ?? 1), 'inPerson' => !empty($r['inPerson'])], $roles),
            'updatedAt' => $t['updated_at'] ?: null,
        ];
    }
}
