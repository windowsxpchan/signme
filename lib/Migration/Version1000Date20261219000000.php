<?php
declare(strict_types=1);

namespace OCA\SignMe\Migration;

use Closure;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Types;
use OCP\Migration\IOutput;
use OCP\Migration\SimpleMigrationStep;

class Version1000Date20261219000000 extends SimpleMigrationStep
{
    public function changeSchema(IOutput $output, Closure $schemaClosure, array $options): ?ISchemaWrapper
    {
        /** @var ISchemaWrapper $schema */
        $schema = $schemaClosure();

        if (!$schema->hasTable('signme_envelopes')) {
            $t = $schema->createTable('signme_envelopes');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('uid', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('owner_uid', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('title', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('message', Types::TEXT, ['notnull' => false]);
            $t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'draft']);
            $t->addColumn('sequential', Types::SMALLINT, ['notnull' => true, 'default' => 0]);
            $t->addColumn('original_name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('original_sha256', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('final_sha256', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('page_count', Types::INTEGER, ['notnull' => true, 'default' => 0]);
            $t->addColumn('source_file_id', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('signed_file_id', Types::BIGINT, ['notnull' => false]);
            $t->addColumn('created_at', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('sent_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('completed_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->setPrimaryKey(['id']);
            $t->addUniqueIndex(['uid'], 'signme_env_uid');
            $t->addIndex(['owner_uid'], 'signme_env_owner');
            $t->addIndex(['final_sha256'], 'signme_env_final');
            $t->addIndex(['original_sha256'], 'signme_env_orig');
        }

        if (!$schema->hasTable('signme_recipients')) {
            $t = $schema->createTable('signme_recipients');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('envelope_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('user_id', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('name', Types::STRING, ['notnull' => true, 'length' => 255]);
            $t->addColumn('email', Types::STRING, ['notnull' => false, 'length' => 255]);
            $t->addColumn('routing_order', Types::INTEGER, ['notnull' => true, 'default' => 1]);
            $t->addColumn('status', Types::STRING, ['notnull' => true, 'length' => 16, 'default' => 'created']);
            $t->addColumn('token_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('download_token_hash', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('sent_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('viewed_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('consent_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('signed_at', Types::STRING, ['notnull' => false, 'length' => 32]);
            $t->addColumn('ip', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('user_agent', Types::STRING, ['notnull' => false, 'length' => 512]);
            $t->addColumn('decline_reason', Types::TEXT, ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['envelope_id'], 'signme_rec_env');
            $t->addIndex(['user_id'], 'signme_rec_user');
            $t->addIndex(['token_hash'], 'signme_rec_token');
            $t->addIndex(['download_token_hash'], 'signme_rec_dl');
        }

        if (!$schema->hasTable('signme_fields')) {
            $t = $schema->createTable('signme_fields');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('envelope_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('recipient_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('type', Types::STRING, ['notnull' => true, 'length' => 16]);
            $t->addColumn('page', Types::INTEGER, ['notnull' => true]);
            $t->addColumn('x', Types::FLOAT, ['notnull' => true]);
            $t->addColumn('y', Types::FLOAT, ['notnull' => true]);
            $t->addColumn('w', Types::FLOAT, ['notnull' => true]);
            $t->addColumn('h', Types::FLOAT, ['notnull' => true]);
            $t->addColumn('required', Types::SMALLINT, ['notnull' => true, 'default' => 1]);
            $t->addColumn('value', Types::TEXT, ['notnull' => false]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['envelope_id'], 'signme_fld_env');
            $t->addIndex(['recipient_id'], 'signme_fld_rec');
        }

        if (!$schema->hasTable('signme_audit')) {
            $t = $schema->createTable('signme_audit');
            $t->addColumn('id', Types::BIGINT, ['autoincrement' => true, 'notnull' => true, 'unsigned' => true]);
            $t->addColumn('envelope_id', Types::BIGINT, ['notnull' => true, 'unsigned' => true]);
            $t->addColumn('recipient_id', Types::BIGINT, ['notnull' => false, 'unsigned' => true]);
            $t->addColumn('event', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('detail', Types::TEXT, ['notnull' => true]);
            $t->addColumn('ip', Types::STRING, ['notnull' => false, 'length' => 64]);
            $t->addColumn('user_agent', Types::STRING, ['notnull' => false, 'length' => 512]);
            $t->addColumn('created_at', Types::STRING, ['notnull' => true, 'length' => 32]);
            $t->addColumn('prev_hash', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->addColumn('hash', Types::STRING, ['notnull' => true, 'length' => 64]);
            $t->setPrimaryKey(['id']);
            $t->addIndex(['envelope_id'], 'signme_aud_env');
        }

        return $schema;
    }
}
