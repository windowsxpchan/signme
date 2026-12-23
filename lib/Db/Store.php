<?php
declare(strict_types=1);

namespace OCA\SignMe\Db;

use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

/** All database access for SignMe. Rows are returned as plain arrays. */
class Store
{
    public const E = 'signme_envelopes';
    public const R = 'signme_recipients';
    public const F = 'signme_fields';
    public const A = 'signme_audit';
    public const T = 'signme_templates';
    public const W = 'signme_webhooks';
    public const B = 'signme_batches';
    public const BI = 'signme_batch_items';

    public function __construct(private IDBConnection $db)
    {
    }

    public function db(): IDBConnection
    {
        return $this->db;
    }

    // ------------------------------------------------------------ generic

    private function one(string $table, array $where): ?array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from($table);
        foreach ($where as $col => $val) {
            $qb->andWhere($qb->expr()->eq($col, $qb->createNamedParameter($val, is_int($val) ? IQueryBuilder::PARAM_INT : IQueryBuilder::PARAM_STR)));
        }
        $qb->setMaxResults(1);
        $res = $qb->executeQuery();
        $row = $res->fetch();
        $res->closeCursor();
        return $row ?: null;
    }

    public function insert(string $table, array $data): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->insert($table);
        foreach ($data as $col => $val) {
            $qb->setValue($col, $qb->createNamedParameter($val, $this->type($val)));
        }
        $qb->executeStatement();
        return $qb->getLastInsertId();
    }

    /**
     * Updates one row. When $onlyIfStatus is given the update applies only while the row
     * still has one of those statuses, which makes state changes atomic.
     */
    public function update(string $table, int $id, array $data, ?array $onlyIfStatus = null): int
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update($table);
        foreach ($data as $col => $val) {
            $qb->set($col, $qb->createNamedParameter($val, $this->type($val)));
        }
        $qb->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        if ($onlyIfStatus !== null) {
            $qb->andWhere($qb->expr()->in('status', $qb->createNamedParameter($onlyIfStatus, IQueryBuilder::PARAM_STR_ARRAY)));
        }
        return $qb->executeStatement();
    }

    private function type(mixed $val): int
    {
        return match (true) {
            $val === null => IQueryBuilder::PARAM_NULL,
            is_int($val) => IQueryBuilder::PARAM_INT,
            is_bool($val) => IQueryBuilder::PARAM_BOOL,
            default => IQueryBuilder::PARAM_STR,
        };
    }

    private function all(IQueryBuilder $qb): array
    {
        $res = $qb->executeQuery();
        $rows = $res->fetchAll();
        $res->closeCursor();
        return $rows;
    }

    // ---------------------------------------------------------- templates

    public function template(int $id): ?array
    {
        return $this->one(self::T, ['id' => $id]);
    }

    public function templateByUid(string $uid): ?array
    {
        return $this->one(self::T, ['uid' => $uid]);
    }

    /** Templates owned by $uid, plus those shared with any of $groupIds. */
    public function templatesFor(string $uid, array $groupIds): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::T)->orderBy('name', 'ASC');
        $rows = $this->all($qb);
        return array_values(array_filter($rows, function ($t) use ($uid, $groupIds) {
            if ($t['owner_uid'] === $uid) return true;
            $g = json_decode((string) ($t['share_groups'] ?? ''), true);
            return is_array($g) && array_intersect($g, $groupIds);
        }));
    }

    public function templatesOwnedBy(string $uid): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::T)->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($uid)));
        return $this->all($qb);
    }

    public function deleteTemplate(int $id): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::T)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    // ---------------------------------------------------------- envelopes

    public function envelope(int $id): ?array
    {
        return $this->one(self::E, ['id' => $id]);
    }

    /** @return array[] */
    public function envelopesWithStatus(string $status): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::E)->where($qb->expr()->eq('status', $qb->createNamedParameter($status)));
        return $this->all($qb);
    }

    public function envelopeByUid(string $uid): ?array
    {
        return $this->one(self::E, ['uid' => $uid]);
    }

    public function envelopeByHash(string $column, string $hash): ?array
    {
        return in_array($column, ['final_sha256', 'original_sha256', 'upload_sha256'], true) ? $this->one(self::E, [$column => $hash]) : null;
    }

    /**
     * @param string[]|null $owners null = every owner (oversight); otherwise only these owners
     */
    public function listEnvelopes(?array $owners, string $viewer, ?string $status, int $limit = 500, ?string $search = null): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::E);
        if ($owners !== null) {
            $qb->andWhere($qb->expr()->in('owner_uid', $qb->createNamedParameter($owners ?: ['-'], IQueryBuilder::PARAM_STR_ARRAY)));
        }
        // Other people's drafts stay private.
        $qb->andWhere($qb->expr()->orX(
            $qb->expr()->neq('status', $qb->createNamedParameter('draft')),
            $qb->expr()->eq('owner_uid', $qb->createNamedParameter($viewer)),
        ));
        if ($status !== null) {
            $qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
        }
        if ($search !== null && $search !== '') {
            $qb->andWhere($qb->expr()->iLike('title', $qb->createNamedParameter('%' . $this->db->escapeLikeParameter($search) . '%')));
        }
        $qb->orderBy('id', 'DESC')->setMaxResults($limit);
        return $this->all($qb);
    }

    public function deleteEnvelope(int $id): void
    {
        foreach ([self::F, self::R, self::A] as $t) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($t)->where($qb->expr()->eq('envelope_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::E)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    public function envelopesOwnedBy(string $uid): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::E)->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($uid)));
        return $this->all($qb);
    }

    // --------------------------------------------------------- recipients

    public function recipients(int $envId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::R)
            ->where($qb->expr()->eq('envelope_id', $qb->createNamedParameter($envId, IQueryBuilder::PARAM_INT)))
            ->orderBy('routing_order')->addOrderBy('id');
        return $this->all($qb);
    }

    public function recipient(int $id): ?array
    {
        return $this->one(self::R, ['id' => $id]);
    }

    public function recipientByToken(string $column, string $token): ?array
    {
        if (!in_array($column, ['token_hash', 'download_token_hash'], true) || !preg_match('/^[a-f0-9]{48}$/', $token)) {
            return null;
        }
        return $this->one(self::R, [$column => hash('sha256', $token)]);
    }

    /** Envelopes waiting for this Nextcloud user's signature right now. */
    public function waitingFor(string $userId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('e.*')->selectAlias('r.id', 'rid')->selectAlias('r.status', 'rstatus')->selectAlias('r.sent_at', 'rsent_at')
            ->from(self::R, 'r')
            ->innerJoin('r', self::E, 'e', $qb->expr()->eq('e.id', 'r.envelope_id'))
            ->where($qb->expr()->eq('r.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->in('r.status', $qb->createNamedParameter(['sent', 'viewed'], IQueryBuilder::PARAM_STR_ARRAY)))
            ->andWhere($qb->expr()->eq('e.status', $qb->createNamedParameter('sent')))
            ->orderBy('r.id', 'DESC');
        return $this->all($qb);
    }

    /** Envelopes this user was asked to sign, any state. */
    public function receivedBy(string $userId, int $limit = 200): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('e.*')->selectAlias('r.id', 'rid')->selectAlias('r.status', 'rstatus')
            ->from(self::R, 'r')
            ->innerJoin('r', self::E, 'e', $qb->expr()->eq('e.id', 'r.envelope_id'))
            ->where($qb->expr()->eq('r.user_id', $qb->createNamedParameter($userId)))
            ->andWhere($qb->expr()->neq('e.status', $qb->createNamedParameter('draft')))
            ->andWhere($qb->expr()->neq('r.status', $qb->createNamedParameter('created')))
            ->orderBy('r.id', 'DESC')->setMaxResults($limit);
        return $this->all($qb);
    }

    public function deleteRecipientsAndFields(int $envId): void
    {
        foreach ([self::F, self::R] as $t) {
            $qb = $this->db->getQueryBuilder();
            $qb->delete($t)->where($qb->expr()->eq('envelope_id', $qb->createNamedParameter($envId, IQueryBuilder::PARAM_INT)))->executeStatement();
        }
    }

    // ------------------------------------------------------------- fields

    public function fields(int $envId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::F)
            ->where($qb->expr()->eq('envelope_id', $qb->createNamedParameter($envId, IQueryBuilder::PARAM_INT)))
            ->orderBy('page')->addOrderBy('id');
        return $this->all($qb);
    }

    public function fieldsFor(int $recipientId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::F)
            ->where($qb->expr()->eq('recipient_id', $qb->createNamedParameter($recipientId, IQueryBuilder::PARAM_INT)))
            ->orderBy('page')->addOrderBy('y')->addOrderBy('x');
        return $this->all($qb);
    }

    public function setFieldValue(int $id, ?string $value): void
    {
        $this->update(self::F, $id, ['value' => $value]);
    }

    public function field(int $id): ?array
    {
        return $this->one(self::F, ['id' => $id]);
    }

    public function clearFieldValues(int $recipientId): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->update(self::F)->set('value', $qb->createNamedParameter(null))
            ->where($qb->expr()->eq('recipient_id', $qb->createNamedParameter($recipientId, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    // ----------------------------------------------------------- webhooks

    public function webhooks(string $ownerUid): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::W)
            ->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($ownerUid)))
            ->orderBy('id');
        return $this->all($qb);
    }

    public function webhook(int $id): ?array
    {
        return $this->one(self::W, ['id' => $id]);
    }

    public function deleteWebhook(int $id): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::W)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)));
        $qb->executeStatement();
    }

    public function deleteWebhooksOf(string $ownerUid): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::W)->where($qb->expr()->eq('owner_uid', $qb->createNamedParameter($ownerUid)));
        $qb->executeStatement();
    }

    // -------------------------------------------------------------- audit

    public function auditEvents(int $envId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::A)
            ->where($qb->expr()->eq('envelope_id', $qb->createNamedParameter($envId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id');
        return $this->all($qb);
    }

    public function lastAuditHash(int $envId): ?string
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('hash')->from(self::A)
            ->where($qb->expr()->eq('envelope_id', $qb->createNamedParameter($envId, IQueryBuilder::PARAM_INT)))
            ->orderBy('id', 'DESC')->setMaxResults(1);
        $res = $qb->executeQuery();
        $h = $res->fetchOne();
        $res->closeCursor();
        return $h === false ? null : (string) $h;
    }

    // ------------------------------------------------------------ batches

    public function batch(int $id): ?array
    {
        return $this->one(self::B, ['id' => $id]);
    }

    public function batchByUid(string $uid): ?array
    {
        return $this->one(self::B, ['uid' => $uid]);
    }

    /** @param string[]|null $owners null = every owner */
    public function batches(?array $owners, int $limit = 200): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::B);
        if ($owners !== null) {
            $qb->where($qb->expr()->in('owner_uid', $qb->createNamedParameter($owners ?: ['-'], IQueryBuilder::PARAM_STR_ARRAY)));
        }
        $qb->orderBy('id', 'DESC')->setMaxResults($limit);
        return $this->all($qb);
    }

    public function batchItems(int $batchId, ?string $status = null, int $limit = 100000): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::BI)->where($qb->expr()->eq('batch_id', $qb->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)));
        if ($status !== null) {
            $qb->andWhere($qb->expr()->eq('status', $qb->createNamedParameter($status)));
        }
        $qb->orderBy('id', 'ASC')->setMaxResults($limit);
        return $this->all($qb);
    }

    public function batchEnvelopes(int $batchId): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::E)->where($qb->expr()->eq('batch_id', $qb->createNamedParameter($batchId, IQueryBuilder::PARAM_INT)));
        return $this->all($qb);
    }

    public function deleteBatch(int $id): void
    {
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::BI)->where($qb->expr()->eq('batch_id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
        $qb = $this->db->getQueryBuilder();
        $qb->delete(self::B)->where($qb->expr()->eq('id', $qb->createNamedParameter($id, IQueryBuilder::PARAM_INT)))->executeStatement();
    }

    /** Envelopes for reports: everything except drafts, optionally limited to owners and a sent-at range. */
    public function reportEnvelopes(?array $owners, ?string $from, ?string $to): array
    {
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')->from(self::E)->where($qb->expr()->neq('status', $qb->createNamedParameter('draft')));
        if ($owners !== null) {
            $qb->andWhere($qb->expr()->in('owner_uid', $qb->createNamedParameter($owners ?: ['-'], IQueryBuilder::PARAM_STR_ARRAY)));
        }
        if ($from !== null) {
            $qb->andWhere($qb->expr()->gte('sent_at', $qb->createNamedParameter($from)));
        }
        if ($to !== null) {
            $qb->andWhere($qb->expr()->lt('sent_at', $qb->createNamedParameter($to)));
        }
        $qb->orderBy('id', 'DESC')->setMaxResults(20000);
        return $this->all($qb);
    }

    /** Recipients of many envelopes at once, grouped by envelope id. */
    public function recipientsOf(array $envIds): array
    {
        $out = [];
        foreach (array_chunk(array_map('intval', $envIds), 500) as $chunk) {
            $qb = $this->db->getQueryBuilder();
            $qb->select('*')->from(self::R)->where($qb->expr()->in('envelope_id', $qb->createNamedParameter($chunk, IQueryBuilder::PARAM_INT_ARRAY)));
            foreach ($this->all($qb) as $r) {
                $out[(int) $r['envelope_id']][] = $r;
            }
        }
        return $out;
    }
}
