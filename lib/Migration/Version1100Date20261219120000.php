<?php
declare(strict_types=1);

namespace OCA\SignMe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

/** Password-protected PDFs: the hash of a protected upload, and the password that protects the signed copy. */
class Version1100Date20261219120000 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();
        $t = $schema->getTable('signme_envelopes');
        $changed = false;
        if (!$t->hasColumn('upload_sha256')) {
            $t->addColumn('upload_sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addIndex(['upload_sha256'], 'signme_env_upload');
            $changed = true;
        }
        if (!$t->hasColumn('output_password')) {
            // Encrypted with the server secret; never sent back to a browser.
            $t->addColumn('output_password', Types::TEXT, ['notnull' => false]);
            $changed = true;
        }
        return $changed ? $schema : null;
    }
}
