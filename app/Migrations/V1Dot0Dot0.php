<?php

declare(strict_types=1);

namespace Mcp\Migrations;

use Atro\Core\Migration\Base;
use Doctrine\DBAL\Schema\Schema as DoctrineSchema;
use Doctrine\DBAL\Schema\Table;

class V1Dot0Dot0 extends Base
{
    public function getMigrationDateTime(): ?\DateTime
    {
        return new \DateTime('2026-12-02 12:00:00');
    }

    public function up(): void
    {
        $this->configDefaults();

        $from = $this->getCurrentSchema();
        $to = clone $from;

        if (!$to->hasTable('mcp_client')) {
            $t = $this->base($to, 'mcp_client');
            $this->str($t, 'client_id', 255);
            $this->str($t, 'secret_hash', 64);
            $this->bool($t, 'has_secret');
            $t->addColumn('redirect_uris', 'text', ['notnull' => false, 'default' => null]);
            $t->addColumn('scopes', 'text', ['notnull' => false, 'default' => null]);
            $this->bool($t, 'is_active');
            $this->bool($t, 'is_dynamic');
            $t->addColumn('description', 'text', ['notnull' => false, 'default' => null]);
            $t->addIndex(['client_id'], 'IDX_MCP_CLIENT_CLIENT_ID');
        }

        if (!$to->hasTable('mcp_connection')) {
            $t = $this->base($to, 'mcp_connection');
            $this->str($t, 'type', 255);
            $this->str($t, 'user_id', 36);
            $this->str($t, 'mcp_client_id', 36);
            $t->addColumn('scopes', 'text', ['notnull' => false, 'default' => null]);
            $t->addColumn('expires_at', 'datetime', ['notnull' => false, 'default' => null]);
            $t->addColumn('last_used_at', 'datetime', ['notnull' => false, 'default' => null]);
            $this->str($t, 'token_hint', 16);
            $this->str($t, 'auth_token_id', 36);
            $this->str($t, 'access_hash', 64);
            $t->addColumn('access_expires_at', 'datetime', ['notnull' => false, 'default' => null]);
            $this->str($t, 'refresh_hash', 64);
            $this->str($t, 'code_hash', 64);
            $t->addColumn('code_data', 'text', ['notnull' => false, 'default' => null]);
            $t->addIndex(['user_id', 'deleted'], 'IDX_MCP_CONNECTION_USER_ID');
            $t->addIndex(['mcp_client_id', 'deleted'], 'IDX_MCP_CONNECTION_MCP_CLIENT_ID');
            $t->addIndex(['access_hash'], 'IDX_MCP_CONNECTION_ACCESS_HASH');
            $t->addIndex(['refresh_hash'], 'IDX_MCP_CONNECTION_REFRESH_HASH');
            $t->addIndex(['code_hash'], 'IDX_MCP_CONNECTION_CODE_HASH');
        }

        if ($to->hasTable('role') && !$to->getTable('role')->hasColumn('mcp_max_days')) {
            $to->getTable('role')->addColumn('mcp_max_days', 'integer', ['notnull' => false, 'default' => null]);
        }

        foreach ($this->schemasDiffToSql($from, $to) as $sql) {
            $this->getPDO()->exec($sql);
        }
    }

    private function base(DoctrineSchema $schema, string $name): Table
    {
        $t = $schema->createTable($name);
        $t->addColumn('id', 'string', ['length' => 36, 'notnull' => true]);
        $this->str($t, 'name', 255);
        $this->bool($t, 'deleted');
        $t->addColumn('created_at', 'datetime', ['notnull' => false, 'default' => null]);
        $t->addColumn('modified_at', 'datetime', ['notnull' => false, 'default' => null]);
        $this->str($t, 'created_by_id', 36);
        $this->str($t, 'modified_by_id', 36);
        $t->setPrimaryKey(['id']);

        return $t;
    }

    private function str(Table $t, string $name, int $length): void
    {
        $t->addColumn($name, 'string', ['length' => $length, 'notnull' => false, 'default' => null]);
    }

    private function bool(Table $t, string $name): void
    {
        $t->addColumn($name, 'boolean', ['notnull' => false, 'default' => false]);
    }

    /** Store the defaults so the settings page shows the values in effect. Existing values are kept. */
    private function configDefaults(): void
    {
        $config = $this->getConfig();
        $changed = false;
        foreach (['mcpDefaultMaxDays' => 90, 'mcpAdminNoExpiry' => true, 'mcpDynamicClients' => false] as $key => $value) {
            if ($config->get($key) === null) {
                $config->set($key, $value);
                $changed = true;
            }
        }
        if ($changed) {
            $config->save();
        }
    }
}
