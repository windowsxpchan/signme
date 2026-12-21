<?php
declare(strict_types=1);

namespace OCA\SignMe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Access codes, in-person signing, reassigning, field options and webhooks. */
class Version1600Date20261221120000 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        $add = function (string $table, string $col, string $type, array $opts) use ($schema, &$changed) {
            $t = $schema->getTable($table);
            if (!$t->hasColumn($col)) {
                $t->addColumn($col, $type, $opts);
                $changed = true;
            }
        };
        $add('signme_recipients', 'access_code', Types::STRING, ['notnull' => false, 'length' => 255]);
        $add('signme_recipients', 'access_failures', Types::INTEGER, ['notnull' => true, 'default' => 0]);
        $add('signme_recipients', 'in_person', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
        $add('signme_envelopes', 'allow_reassign', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
        $add('signme_templates', 'allow_reassign', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
        $add('signme_fields', 'fkey', Types::STRING, ['notnull' => false, 'length' => 40]);
        $add('signme_fields', 'options', Types::TEXT, ['notnull' => false]);

        if (!$schema->hasTable('signme_webhooks')) {
            $t = $schema->createTable('signme_webhooks');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('url', Types::STRING, ['notnull' => true, 'length' => 500]);
            $t->addColumn('secret', Types::TEXT, ['notnull' => true]);
            $t->addColumn('events', Types::TEXT, ['notnull' => true]);
            $t->addColumn('created_at', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('last_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('last_status', Types::INTEGER, ['notnull' => false]);
            $t->addColumn('last_error', Types::TEXT, ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['owner_uid'], 'signme_wh_owner');
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
