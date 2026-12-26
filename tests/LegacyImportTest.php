<?php

/**
 * @file plugins/generic/mcpOjs/tests/LegacyImportTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class LegacyImportTest
 *
 * @brief Upgrading from the plugin's earlier names (lorenzoOjsMcp, ojsbrMcp): their tables, with
 *  their rows, and their settings pass to MCP OJS, and the old plugin is turned off. Needs the
 *  plugin's tables (tests/ci/setup.php install) and a journal; leaves the database as it found it.
 *  plugin_settings has a foreign key to the journals, so the settings written here belong to a real
 *  journal, under names no code reads.
 */

namespace APP\plugins\generic\mcpOjs\tests;

use APP\plugins\generic\mcpOjs\classes\migration\SchemaMigration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PKP\db\DAORegistry;
use PKP\plugins\PluginSettingsDAO;
use PKP\tests\PKPTestCase;

#[CoversClass(SchemaMigration::class)]
class LegacyImportTest extends PKPTestCase
{
    /** Setting names only this test writes. */
    protected const COPIED = 'legacyImportTestCopied';
    protected const KEPT = 'legacyImportTestKept';

    protected int $contextId;

    /** The "enabled" flag of the journal under each earlier name before the test (null: none). */
    protected array $legacyEnabled = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!SchemaMigration::installed()) {
            $this->markTestSkipped('The tables of the plugin are not installed.');
        }
        $contextId = DB::table('journals')->min('journal_id');
        if ($contextId === null) {
            $this->markTestSkipped('No journal.');
        }
        foreach (SchemaMigration::LEGACY_PLUGINS as $tables) {
            foreach ($tables as $legacy) {
                if (Schema::hasTable($legacy)) {
                    $this->markTestSkipped("{$legacy} exists: the test would touch a real earlier installation.");
                }
            }
        }
        $this->contextId = (int) $contextId;
        foreach (array_keys(SchemaMigration::LEGACY_PLUGINS) as $plugin) {
            $this->legacyEnabled[$plugin] = $this->legacy($plugin)->where('setting_name', 'enabled')->value('setting_value');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->contextId)) {
            foreach (SchemaMigration::LEGACY_PLUGINS as $plugin => $tables) {
                foreach ($tables as $table => $legacy) {
                    if (Schema::hasTable($legacy) && !Schema::hasTable($table)) {
                        Schema::rename($legacy, $table);
                    }
                }
                if ($this->legacyEnabled[$plugin] === null) {
                    $this->legacy($plugin)->where('setting_name', 'enabled')->delete();
                } else {
                    $this->legacy($plugin)->where('setting_name', 'enabled')->update(['setting_value' => $this->legacyEnabled[$plugin]]);
                }
            }
            // Through OJS, which also drops them from its cache.
            foreach ([SchemaMigration::PLUGIN_NAME, ...array_keys(SchemaMigration::LEGACY_PLUGINS)] as $plugin) {
                foreach ([self::COPIED, self::KEPT] as $name) {
                    $this->settings()->deleteSetting($this->contextId, $plugin, $name);
                }
            }
        }
        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function earlierNames(): array
    {
        $names = array_keys(SchemaMigration::LEGACY_PLUGINS);
        return array_combine($names, array_map(fn (string $name) => [$name], $names));
    }

    #[DataProvider('earlierNames')]
    public function testTablesRowsAndSettingsPassToTheNewName(string $plugin): void
    {
        $tables = SchemaMigration::LEGACY_PLUGINS[$plugin];
        $credentials = DB::table(SchemaMigration::TABLE_CREDENTIALS)->count();
        $audit = DB::table(SchemaMigration::TABLE_AUDIT)->count();

        // An OJS with the plugin under its earlier name: tables and settings.
        foreach ($tables as $table => $legacy) {
            Schema::rename($table, $legacy);
        }
        $this->legacy($plugin)->where('setting_name', 'enabled')->delete();
        foreach (['enabled' => '1', self::COPIED => 'from the earlier name', self::KEPT => 'from the earlier name'] as $name => $value) {
            $this->insertSetting($plugin, $name, $value);
        }
        // A setting already saved under the new name wins.
        $this->insertSetting(SchemaMigration::PLUGIN_NAME, self::KEPT, 'already new');
        $this->assertFalse(SchemaMigration::installed());
        // The plugins page has read the settings of both, so OJS has them in its cache.
        $this->assertNull($this->settings()->getSetting($this->contextId, SchemaMigration::PLUGIN_NAME, self::COPIED));
        $this->assertSame('1', $this->settings()->getSetting($this->contextId, $plugin, 'enabled'));

        (new SchemaMigration())->up();

        $this->assertTrue(SchemaMigration::installed());
        foreach ($tables as $legacy) {
            $this->assertFalse(Schema::hasTable($legacy), $legacy);
        }
        $this->assertSame($credentials, DB::table(SchemaMigration::TABLE_CREDENTIALS)->count());
        $this->assertSame($audit, DB::table(SchemaMigration::TABLE_AUDIT)->count());

        $settings = DB::table('plugin_settings')
            ->where('plugin_name', SchemaMigration::PLUGIN_NAME)
            ->where('context_id', $this->contextId)
            ->pluck('setting_value', 'setting_name')
            ->all();
        $this->assertSame('from the earlier name', $settings[self::COPIED] ?? null);
        $this->assertSame('already new', $settings[self::KEPT] ?? null);
        $this->assertSame('0', $this->legacy($plugin)->where('setting_name', 'enabled')->value('setting_value'));
        // OJS sees them at once, not when its cache expires.
        $this->assertSame('from the earlier name', $this->settings()->getSetting($this->contextId, SchemaMigration::PLUGIN_NAME, self::COPIED));
        $this->assertFalse($this->settings()->getSetting($this->contextId, $plugin, 'enabled'));
    }

    public function testNothingHappensWithoutAnEarlierInstallation(): void
    {
        $before = DB::table('plugin_settings')->where('plugin_name', SchemaMigration::PLUGIN_NAME)->count();
        (new SchemaMigration())->importLegacy();
        $this->assertTrue(SchemaMigration::installed());
        $this->assertSame($before, DB::table('plugin_settings')->where('plugin_name', SchemaMigration::PLUGIN_NAME)->count());
    }

    protected function settings(): PluginSettingsDAO
    {
        return DAORegistry::getDAO('PluginSettingsDAO');
    }

    protected function legacy(string $plugin): \Illuminate\Database\Query\Builder
    {
        return DB::table('plugin_settings')
            ->where('plugin_name', $plugin)
            ->where('context_id', $this->contextId);
    }

    protected function insertSetting(string $plugin, string $name, string $value): void
    {
        DB::table('plugin_settings')->insert([
            'plugin_name' => $plugin,
            'context_id' => $this->contextId,
            'setting_name' => $name,
            'setting_value' => $value,
            'setting_type' => 'string',
        ]);
    }
}
