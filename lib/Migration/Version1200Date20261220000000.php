<?php
declare(strict_types=1);

namespace OCA\SignMe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Scheduled reminders and expiry dates. */
class Version1200Date20261220000000 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $changed = false;
        $e = $schema->getTable('signme_envelopes');
        if (!$e->hasColumn('remind_days')) {
            // 0 = no automatic reminders
            $e->addColumn('remind_days', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $changed = true;
        }
        if (!$e->hasColumn('expire_days')) {
            // 0 = never expires; turned into expires_at when the envelope is sent
            $e->addColumn('expire_days', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $changed = true;
        }
        if (!$e->hasColumn('expires_at')) {
            $e->addColumn('expires_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $changed = true;
        }
        $r = $schema->getTable('signme_recipients');
        if (!$r->hasColumn('reminders_sent')) {
            $r->addColumn('reminders_sent', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
