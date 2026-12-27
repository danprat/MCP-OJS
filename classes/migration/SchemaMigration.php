<?php

/**
 * @file plugins/generic/mcpOjs/classes/migration/SchemaMigration.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SchemaMigration
 *
 * @brief The tables of the plugin: the credentials (only a SHA-256 hash of each token is kept),
 *  the journals each credential may use, and the audit log. The audit log has no foreign keys:
 *  it must outlive the credentials, users and journals it mentions.
 *
 *  The plugin had two earlier names: ojsbrMcp (before 5.3.0.0) and lorenzoOjsMcp (5.3.0.0). On a
 *  site that had either, the first install (or enabling) of MCP OJS takes over its tables, with
 *  every credential and the whole audit log, and its settings (journals where it was on, rate
 *  limit...), and turns the old plugin off, so that only one plugin answers at /api/v1/mcp.
 */

namespace APP\plugins\generic\mcpOjs\classes\migration;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PKP\db\DAORegistry;
use PKP\plugins\PluginSettingsDAO;

class SchemaMigration extends Migration
{
    public const TABLE_CREDENTIALS = 'mcp_ojs_credentials';
    public const TABLE_CREDENTIAL_CONTEXTS = 'mcp_ojs_credential_contexts';
    public const TABLE_AUDIT = 'mcp_ojs_audit';

    /** plugin_settings name of the plugin (lowercase class name, as OJS stores it). */
    public const PLUGIN_NAME = 'mcpojsplugin';

    /**
     * The earlier names of the plugin, newest first: their plugin_settings name and their tables.
     * Only used to bring an existing installation over (importLegacy()).
     */
    public const LEGACY_PLUGINS = [
        'lorenzoojsmcpplugin' => [
            self::TABLE_CREDENTIALS => 'lorenzo_ojs_mcp_credentials',
            self::TABLE_CREDENTIAL_CONTEXTS => 'lorenzo_ojs_mcp_credential_contexts',
            self::TABLE_AUDIT => 'lorenzo_ojs_mcp_audit',
        ],
        'ojsbrmcpplugin' => [
            self::TABLE_CREDENTIALS => 'ojsbr_mcp_credentials',
            self::TABLE_CREDENTIAL_CONTEXTS => 'ojsbr_mcp_credential_contexts',
            self::TABLE_AUDIT => 'ojsbr_mcp_audit',
        ],
    ];

    /** The tables exist (a plugin folder copied by hand never ran the migration). */
    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE_CREDENTIALS)
            && Schema::hasTable(self::TABLE_CREDENTIAL_CONTEXTS)
            && Schema::hasTable(self::TABLE_AUDIT);
    }

    public function up(): void
    {
        $this->importLegacy();

        if (!Schema::hasTable(self::TABLE_CREDENTIALS)) {
            Schema::create(self::TABLE_CREDENTIALS, function (Blueprint $table) {
                $table->comment('MCP OJS: named credentials of AI agents, each bound to one OJS account.');
                $table->bigIncrements('credential_id');
                $table->bigInteger('user_id')->comment('The OJS account the credential acts as.');
                $table->string('name', 255);
                $table->char('token_hash', 64)->unique()->comment('SHA-256 of the token; the token itself is never stored.');
                $table->string('token_hint', 32)->comment('First and last characters of the token, to recognise it.');
                $table->text('tools')->comment('JSON array of the tool names the credential may use.');
                $table->boolean('confirm_writes')->default(true)->comment('Write tools need a second call with confirm=true.');
                $table->boolean('allow_impersonation')->default(false)->comment('Credential may act as other administrable OJS users (Login As).');
                $table->bigInteger('act_as_user_id')->nullable()->comment('Currently impersonated user ID, if logged in as another account.');
                $table->dateTime('act_as_expires_at')->nullable()->comment('When the active Login As session expires.');
                $table->dateTime('expires_at')->nullable();
                $table->dateTime('created_at');
                $table->bigInteger('created_by');
                $table->dateTime('last_used_at')->nullable();
                $table->string('last_used_ip', 64)->nullable();
                $table->dateTime('revoked_at')->nullable();
                $table->bigInteger('revoked_by')->nullable();
                $table->index(['user_id'], 'mcp_ojs_credentials_user_id');
            });
        }

        if (!Schema::hasTable(self::TABLE_CREDENTIAL_CONTEXTS)) {
            Schema::create(self::TABLE_CREDENTIAL_CONTEXTS, function (Blueprint $table) {
                $table->comment('MCP OJS: the journals each credential may use.');
                $table->bigInteger('credential_id');
                $table->bigInteger('context_id');
                $table->primary(['credential_id', 'context_id']);
                $table->index(['context_id'], 'mcp_ojs_credential_contexts_context_id');
            });
        }

        if (!Schema::hasTable(self::TABLE_AUDIT)) {
            Schema::create(self::TABLE_AUDIT, function (Blueprint $table) {
                $table->comment('MCP OJS: every tool call, refused access and failure, and every change to a credential. Never holds tokens or editorial content.');
                $table->bigIncrements('audit_id');
                $table->dateTime('created_at');
                $table->bigInteger('credential_id')->nullable();
                $table->bigInteger('user_id')->nullable()->comment('Account bound to the credential.');
                $table->bigInteger('acting_user_id')->nullable()->comment('Effective user ID when acting via Login As.');
                $table->bigInteger('actor_id')->nullable()->comment('Manager who changed a credential (credential events).');
                $table->bigInteger('context_id')->nullable();
                $table->string('event', 32)->comment('tool, auth, impersonation.start, impersonation.stop, credential.create, credential.revoke, credential.journal_removed, audit.purge');
                $table->string('tool', 64)->nullable();
                $table->bigInteger('submission_id')->nullable();
                $table->string('result', 16)->comment('success, preview, denied, error, invalid, unauthenticated, limited');
                $table->string('error_code', 64)->nullable();
                $table->string('message', 255)->nullable();
                $table->text('details')->nullable()->comment('JSON of identifiers and options only.');
                $table->string('ip', 64)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->integer('duration_ms')->nullable();
                $table->index(['context_id', 'created_at'], 'mcp_ojs_audit_context');
                $table->index(['credential_id', 'created_at'], 'mcp_ojs_audit_credential');
                $table->index(['created_at'], 'mcp_ojs_audit_created');
            });
        }

        self::ensureUpToDate();
    }

    /**
     * Add newer columns to existing installations (idempotent, checked at most once per request).
     */
    public static function ensureUpToDate(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;
        if (!self::installed()) {
            return;
        }
        $missingCredCols = [
            !Schema::hasColumn(self::TABLE_CREDENTIALS, 'allow_impersonation'),
            !Schema::hasColumn(self::TABLE_CREDENTIALS, 'act_as_user_id'),
            !Schema::hasColumn(self::TABLE_CREDENTIALS, 'act_as_expires_at'),
        ];
        if (in_array(true, $missingCredCols, true)) {
            Schema::table(self::TABLE_CREDENTIALS, function (Blueprint $table) use ($missingCredCols) {
                if ($missingCredCols[0]) {
                    $table->boolean('allow_impersonation')->default(false)->after('confirm_writes')->comment('Credential may act as other administrable OJS users (Login As).');
                }
                if ($missingCredCols[1]) {
                    $table->bigInteger('act_as_user_id')->nullable()->after('allow_impersonation')->comment('Currently impersonated user ID, if logged in as another account.');
                }
                if ($missingCredCols[2]) {
                    $table->dateTime('act_as_expires_at')->nullable()->after('act_as_user_id')->comment('When the active Login As session expires.');
                }
            });
        }
        if (!Schema::hasColumn(self::TABLE_AUDIT, 'acting_user_id')) {
            Schema::table(self::TABLE_AUDIT, function (Blueprint $table) {
                $table->bigInteger('acting_user_id')->nullable()->after('user_id')->comment('Effective user ID when acting via Login As.');
            });
        }
    }

    /**
     * Take over the tables and settings of the plugin's earlier names, once and newest name first:
     * the tables only while the new ones do not exist yet or are empty; a setting already saved
     * under the new name wins.
     */
    public function importLegacy(): void
    {
        foreach (self::LEGACY_PLUGINS as $pluginName => $tables) {
            $this->importLegacyPlugin($pluginName, $tables);
        }
    }

    /** @param array<string, string> $tables New table name => the table under the earlier name */
    protected function importLegacyPlugin(string $pluginName, array $tables): void
    {
        $tookTables = $this->takeOverTables($tables);

        $legacySettings = DB::table('plugin_settings')->where('plugin_name', $pluginName)->get();
        if ($legacySettings->isEmpty()) {
            return;
        }
        // Written through OJS, not straight to the table: OJS caches the settings of a plugin for a
        // day, and the plugins page has just cached MCP OJS as off and the earlier plugin as on.
        /** @var PluginSettingsDAO $settingsDao */
        $settingsDao = DAORegistry::getDAO('PluginSettingsDAO');
        foreach ($legacySettings as $row) {
            $contextId = $row->context_id === null ? null : (int) $row->context_id;
            $exists = DB::table('plugin_settings')
                ->where('plugin_name', self::PLUGIN_NAME)
                ->where('context_id', $contextId)
                ->where('setting_name', $row->setting_name)
                ->exists();
            if ($tookTables && !$exists) {
                $value = $settingsDao->convertFromDB($row->setting_value, $row->setting_type);
                $settingsDao->updateSetting($contextId, self::PLUGIN_NAME, $row->setting_name, $value, $row->setting_type);
            }
            if ($row->setting_name === 'enabled') {
                $settingsDao->updateSetting($contextId, $pluginName, 'enabled', false, 'bool');
            }
        }
    }

    /**
     * Rename the tables of an earlier name to the new ones. Returns whether any was taken.
     *
     * @param array<string, string> $tables
     */
    protected function takeOverTables(array $tables): bool
    {
        // Credentials already here and another set under the earlier name: two separate
        // installations. Their ids overlap, so mixing them could give a credential the journals of
        // another one. The old tables are left untouched.
        if (Schema::hasTable($tables[self::TABLE_CREDENTIALS])
            && Schema::hasTable(self::TABLE_CREDENTIALS)
            && DB::table(self::TABLE_CREDENTIALS)->exists()) {
            return false;
        }
        $tookTables = false;
        foreach ($tables as $table => $legacy) {
            if (!Schema::hasTable($legacy)) {
                continue;
            }
            // New tables created empty before the old ones were taken over (the OJS installer
            // installs every plugin found in the folder) give way to the old ones.
            if (Schema::hasTable($table) && !DB::table($table)->exists() && DB::table($legacy)->exists()) {
                Schema::drop($table);
            }
            if (!Schema::hasTable($table)) {
                Schema::rename($legacy, $table);
                $tookTables = true;
            }
        }
        return $tookTables;
    }

    public function down(): void
    {
        Schema::dropIfExists(self::TABLE_AUDIT);
        Schema::dropIfExists(self::TABLE_CREDENTIAL_CONTEXTS);
        Schema::dropIfExists(self::TABLE_CREDENTIALS);
    }
}
