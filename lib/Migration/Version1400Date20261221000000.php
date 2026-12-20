<?php
declare(strict_types=1);

namespace OCA\SignMe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Reusable templates, and signer roles on recipients. */
class Version1400Date20261221000000 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        if (!$schema->hasTable('signme_templates')) {
            $t = $schema->createTable('signme_templates');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 200]);
            $t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 200]);
            $t->addColumn('message', Types::TEXT, ['notnull' => false]);
            $t->addColumn('sequential', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('remind_days', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('expire_days', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('protect', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('page_count', Types::INTEGER, ['notnull' => true, 'default' => 1]);
            $t->addColumn('original_name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('original_sha256', Types::STRING, ['notnull' => true, 'length' => 64]);
            // JSON: [{role, order, userId?, name?, email?}] and [{r: role index, type, page, x, y, w, h, required}]
            $t->addColumn('roles', Types::TEXT, ['notnull' => true]);
            $t->addColumn('fields', Types::TEXT, ['notnull' => true]);
            // JSON list of group ids the template is shared with
            $t->addColumn('share_groups', Types::TEXT, ['notnull' => false]);
            $t->addColumn('created_at', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('updated_at', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['uid'], 'signme_tpl_uid');
            $t->addIndex(['owner_uid'], 'signme_tpl_owner');
            $changed = true;
        }
        $e = $schema->getTable('signme_envelopes');
        if (!$e->hasColumn('template_id')) {
            $e->addColumn('template_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
            $changed = true;
        }
        $r = $schema->getTable('signme_recipients');
        if (!$r->hasColumn('role')) {
            $r->addColumn('role', Types::STRING, ['notnull' => false, 'length' => 120]);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
