<?php
declare(strict_types=1);

namespace OCA\SignMe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Bulk sending: a batch sends one template to many people, each with their own envelope. */
class Version1700Date20261221180000 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('signme_batches')) {
            $t = $schema->createTable('signme_batches');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('template_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 200]);
            $t->addColumn('role', Types::STRING, ['notnull' => true, 'length' => 120]);
            // JSON: the people for the template's other roles and the per-envelope settings
            $t->addColumn('settings', Types::TEXT, ['notnull' => true]);
            $t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'running']);
            $t->addColumn('total', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->addColumn('created_at', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('finished_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['uid'], 'signme_batch_uid');
            $t->addIndex(['owner_uid'], 'signme_batch_owner');
            $changed = true;
        }
        if (!$schema->hasTable('signme_batch_items')) {
            $t = $schema->createTable('signme_batch_items');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('batch_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('email', Types::STRING, ['notnull' => false, 'length' => 255]);
            $t->addColumn('access_code', Types::STRING, ['notnull' => false, 'length' => 255]);
            $t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'queued']);
            $t->addColumn('envelope_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('error', Types::TEXT, ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['batch_id'], 'signme_bitem_batch');
            $changed = true;
        }
        $e = $schema->getTable('signme_envelopes');
        if (!$e->hasColumn('batch_id')) {
            $e->addColumn('batch_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
