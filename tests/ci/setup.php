<?php

/**
 * @file plugins/generic/lorenzoOjsMcp/tests/ci/setup.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * Helpers for the integration test of the CI (.github/actions/tests.sh), run from the OJS folder
 * against the PKP test dataset. Every command prints one line of JSON.
 *
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php install
 *       registers the plugin version, creates the tables, makes sure there are two journals,
 *       enables the plugin in all of them; prints the journals and a manager of the first one
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php credential <username> <name> <journalPaths,> <tools,|all|read> [noconfirm]
 *       [impersonate]
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php login-as-users <journalPath>
 *       creates authors with plain and all-digit usernames, and an account without roles
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php expire-login-as <credentialId>
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php disable|enable <username>
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php review-response-due <reviewAssignmentId> <YYYY-MM-DD>
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php author-assignment add|remove <username> <submissionId>
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php doi-error <submissionId>
 *       publishes the submission with a DOI whose deposit failed
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php revoke <credentialId>
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php audit <credentialId>
 *   php plugins/generic/lorenzoOjsMcp/tests/ci/setup.php remove-role|add-role <username> <journalPath> <roleId>
 */

require dirname(__DIR__, 5) . '/tools/bootstrap.php';

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\lorenzoOjsMcp\classes\migration\SchemaMigration;
use APP\plugins\generic\lorenzoOjsMcp\classes\security\CredentialRepository;
use APP\plugins\generic\lorenzoOjsMcp\classes\tools\bridges\BridgeRegistry;
use APP\plugins\generic\lorenzoOjsMcp\classes\tools\ToolRegistry;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;
use PKP\core\Registry;
use PKP\db\DAORegistry;
use PKP\doi\Doi;
use PKP\plugins\PluginRegistry;
use PKP\security\Role;
use PKP\security\Validation;
use PKP\site\VersionCheck;
use PKP\stageAssignment\StageAssignment;
use PKP\userGroup\relationships\UserUserGroup;
use PKP\userGroup\UserGroup;

class LorenzoOjsMcpCiSetup extends \PKP\cliTool\CommandLineTool
{
    public const SECOND_JOURNAL = 'lorenzoojsmcpci';

    public function execute()
    {
        $args = $this->argv;
        $command = array_shift($args);
        $result = match ($command) {
            'install' => $this->install(),
            'credential' => $this->credential(...$args),
            'revoke' => ['revoked' => (new CredentialRepository())->revoke((int) $args[0], 1)],
            'audit' => $this->audit((int) $args[0]),
            'login-as-users' => $this->loginAsUsers(...$args),
            'expire-login-as' => ['expired' => DB::table(SchemaMigration::TABLE_CREDENTIALS)
                ->where('credential_id', (int) $args[0])
                ->update(['act_as_expires_at' => date('Y-m-d H:i:s', time() - 60)])],
            'disable', 'enable' => $this->setDisabled($args[0], $command === 'disable'),
            'review-response-due' => ['changed' => DB::table('review_assignments')->where('review_id', (int) $args[0])->update(['date_response_due' => $args[1]])],
            'author-assignment' => $this->authorAssignment(...$args),
            'doi-error' => $this->doiError((int) $args[0]),
            'remove-role', 'add-role' => $this->role($command, ...$args),
            default => throw new \InvalidArgumentException("Unknown command {$command}"),
        };
        echo json_encode($result, JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function install(): array
    {
        $pluginDir = dirname(__DIR__, 2);
        $version = VersionCheck::getValidPluginVersionInfo($pluginDir . '/version.xml');
        $versionDao = DAORegistry::getDAO('VersionDAO'); /** @var \PKP\site\VersionDAO $versionDao */
        $versionDao->insertVersion($version, true);
        if (!SchemaMigration::installed()) {
            (new SchemaMigration())->up();
        }

        $contextDao = Application::getContextDAO();
        $admin = Repo::user()->getByUsername('admin', true);
        Registry::set('user', $admin);
        if (!$contextDao->getByPath(self::SECOND_JOURNAL)) {
            $first = $contextDao->getAll()->toIterator()->current();
            $locale = $first->getPrimaryLocale();
            $context = $contextDao->newDataObject();
            $context->setData('urlPath', self::SECOND_JOURNAL);
            $context->setData('name', [$locale => 'lorenzoOjsMcp CI']);
            $context->setData('acronym', [$locale => 'MCPCI']);
            $context->setData('contactName', 'CI');
            $context->setData('contactEmail', 'ci@example.org');
            $context->setData('enabled', true);
            $context->setData('primaryLocale', $locale);
            foreach (['supportedLocales', 'supportedFormLocales', 'supportedSubmissionLocales', 'supportedSubmissionMetadataLocales'] as $key) {
                $context->setData($key, [$locale]);
            }
            $context = app()->get('context')->add($context, Application::get()->getRequest());
            // Nobody has a role in the second journal (OJS makes its creator a manager).
            $groups = UserGroup::withContextIds([$context->getId()])->pluck('user_group_id')->all();
            UserUserGroup::withUserGroupIds($groups)->delete();
        }

        $plugin = PluginRegistry::loadPlugin('generic', 'lorenzoOjsMcp');
        $journals = [];
        foreach ($contextDao->getAll()->toIterator() as $context) {
            $plugin->updateSetting($context->getId(), 'enabled', true, 'bool');
            $journals[] = ['id' => $context->getId(), 'path' => $context->getPath()];
        }
        $plugin->syncSiteEnabled();
        usort($journals, fn ($a, $b) => $a['id'] <=> $b['id']);

        // A manager of the first journal who is not a site administrator (they reach every journal).
        $first = $journals[0]['id'];
        $managerGroups = UserGroup::withContextIds([$first])->withRoleIds([Role::ROLE_ID_MANAGER])->pluck('user_group_id')->all();
        $adminGroups = UserGroup::withRoleIds([Role::ROLE_ID_SITE_ADMIN])->pluck('user_group_id')->all();
        $manager = DB::table('user_user_groups as uug')
            ->join('users as u', 'u.user_id', '=', 'uug.user_id')
            ->whereIn('uug.user_group_id', $managerGroups)
            ->whereNotIn('u.user_id', DB::table('user_user_groups')->whereIn('user_group_id', $adminGroups)->select('user_id'))
            ->where('u.disabled', 0)
            ->orderBy('u.user_id')
            ->value('u.username');

        // Tools of OJSBR plugins: the ones whose plugin is not on in the first journal must be hidden.
        $hidden = array_values(array_map(
            fn ($t) => $t->name,
            array_filter(ToolRegistry::all(), fn ($t) => $t->plugin !== null && !BridgeRegistry::pluginEnabled($t->plugin, $first))
        ));

        return [
            'version' => $version->getVersionString(),
            'tables' => SchemaMigration::installed(),
            'siteEnabled' => (bool) $plugin->getSetting(Application::SITE_CONTEXT_ID, 'enabled'),
            'journals' => $journals,
            'manager' => $manager,
            'tools' => count(ToolRegistry::all()),
            'hiddenBridgeTools' => $hidden,
        ];
    }

    private function credential(string $username, string $name, string $paths, string $tools, string ...$flags): array
    {
        $user = Repo::user()->getByUsername($username, true);
        $contextIds = array_map(fn ($p) => Application::getContextDAO()->getByPath($p)->getId(), explode(',', $paths));
        $names = match ($tools) {
            'all' => array_keys(ToolRegistry::all()),
            'read' => ToolRegistry::readOnlyNames(),
            default => explode(',', $tools),
        };
        [$credential, $token] = (new CredentialRepository())->create($user->getId(), $name, $contextIds, $names, !in_array('noconfirm', $flags, true), null, $user->getId(), in_array('impersonate', $flags, true));
        return ['id' => $credential->id, 'token' => $token];
    }

    /**
     * Accounts for the Login As tests: an author; an author whose username is a number that is
     * nobody's ID; an author whose username is the ID of the first one; an account without roles.
     */
    private function loginAsUsers(string $path): array
    {
        $context = Application::getContextDAO()->getByPath($path);
        $group = UserGroup::withContextIds([$context->getId()])->withRoleIds([Role::ROLE_ID_AUTHOR])->orderBy('user_group_id')->first();
        $create = function (string $username, bool $author) use ($group, $context): array {
            $user = Repo::user()->getByUsername($username, true);
            if (!$user) {
                $user = Repo::user()->newDataObject();
                $user->setUsername($username);
                $user->setEmail("loginas{$username}@example.org");
                $user->setPassword(Validation::encryptCredentials($username, bin2hex(random_bytes(12))));
                $user->setGivenName("User {$username}", $context->getPrimaryLocale());
                $user->setCountry('US');
                $user->setDateRegistered(Core::getCurrentDate());
                $user->setDisabled(false);
                Repo::user()->add($user);
                $user = Repo::user()->getByUsername($username, true);
                if ($author) {
                    Repo::userGroup()->assignUserToGroup($user->getId(), $group->id);
                }
            }
            return ['id' => $user->getId(), 'username' => $username];
        };
        $author = $create('mcpciauthor', true);
        return [
            'author' => $author,
            'digits' => $create('2026001234', true),
            'collision' => $create((string) $author['id'], true),
            'noRoles' => $create('mcpcinoroles', false),
        ];
    }

    /** The account also takes part in the submission as an author (role included). */
    private function authorAssignment(string $action, string $username, string $submissionId): array
    {
        $user = Repo::user()->getByUsername($username, true);
        $submission = Repo::submission()->get((int) $submissionId);
        $group = UserGroup::withContextIds([$submission->getData('contextId')])->withRoleIds([Role::ROLE_ID_AUTHOR])->orderBy('user_group_id')->first();
        if ($action === 'add') {
            Repo::userGroup()->assignUserToGroup($user->getId(), $group->id);
            Repo::stageAssignment()->build($submission->getId(), $group->id, $user->getId(), false, true);
        } else {
            StageAssignment::withSubmissionIds([$submission->getId()])->withUserId($user->getId())->withUserGroupId($group->id)->delete();
            UserUserGroup::withUserId($user->getId())->withUserGroupIds([$group->id])->delete();
        }
        return ['done' => true];
    }

    private function doiError(int $submissionId): array
    {
        $submission = Repo::submission()->get($submissionId);
        $contextDao = Application::getContextDAO();
        $context = $contextDao->getById($submission->getData('contextId'));
        $context->setData('enableDois', true);
        $contextDao->updateObject($context);
        $doiId = Repo::doi()->dao->insert(Repo::doi()->newDataObject(['doi' => "10.1234/ci.{$submissionId}", 'contextId' => $context->getId(), 'status' => Doi::STATUS_ERROR]));
        DB::table('publications')->where('publication_id', $submission->getData('currentPublicationId'))->update(['doi_id' => $doiId, 'status' => Submission::STATUS_PUBLISHED]);
        DB::table('submissions')->where('submission_id', $submissionId)->update(['status' => Submission::STATUS_PUBLISHED]);
        return ['doiId' => $doiId];
    }

    private function setDisabled(string $username, bool $disabled): array
    {
        Repo::user()->edit(Repo::user()->getByUsername($username, true), ['disabled' => $disabled]);
        return ['disabled' => $disabled];
    }

    /** The audit rows of a credential, and whether any audit row anywhere holds a token. */
    private function audit(int $credentialId): array
    {
        $rows = DB::table('lorenzo_ojs_mcp_audit')->where('credential_id', $credentialId)->orderBy('audit_id')->get();
        $all = json_encode(DB::table('lorenzo_ojs_mcp_audit')->get()->all());
        return [
            'rows' => $rows->map(fn ($r) => (array) $r)->all(),
            'tokenLeaked' => (bool) preg_match('/ojsmcp_[A-Za-z0-9_-]{20,}/', $all),
        ];
    }

    private function role(string $command, string $username, string $path, string $roleId): array
    {
        $user = Repo::user()->getByUsername($username, true);
        $context = Application::getContextDAO()->getByPath($path);
        $group = UserGroup::withContextIds([$context->getId()])->withRoleIds([(int) $roleId])->orderBy('user_group_id')->first();
        if ($command === 'remove-role') {
            UserUserGroup::withUserId($user->getId())->withUserGroupIds([$group->id])->delete();
        } else {
            Repo::userGroup()->assignUserToGroup($user->getId(), $group->id);
        }
        return ['done' => true];
    }
}

(new LorenzoOjsMcpCiSetup($argv ?? []))->execute();
