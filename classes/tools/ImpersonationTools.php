<?php

/**
 * @file plugins/generic/lorenzoOjsMcp/classes/tools/ImpersonationTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ImpersonationTools
 *
 * @brief Login As (impersonation) for a Site Administrator or Journal Manager credential:
 *  whoami, login_as, and logout_as (plus resolveTargetUser() used by per-call actAs).
 *  Targets are validated with OJS Validation::canAdminister() on every call.
 */

namespace APP\plugins\generic\lorenzoOjsMcp\classes\tools;

use APP\facades\Repo;
use APP\plugins\generic\lorenzoOjsMcp\classes\mcp\ToolContext;
use APP\plugins\generic\lorenzoOjsMcp\classes\mcp\ToolDefinition;
use APP\plugins\generic\lorenzoOjsMcp\classes\mcp\ToolError;
use APP\plugins\generic\lorenzoOjsMcp\classes\security\AuditLog;
use APP\plugins\generic\lorenzoOjsMcp\classes\security\CredentialRepository;
use PKP\user\User;

class ImpersonationTools
{
    public const DEFAULT_DURATION_MINUTES = 60;
    public const MIN_DURATION_MINUTES = 5;
    public const MAX_DURATION_MINUTES = 480;

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        return [
            new ToolDefinition(
                'whoami',
                'Current identity',
                'Show the credential owner, the active account (when using Login As), expiry of the active Login As session, and effective journals with roles.',
                'impersonation',
                ['properties' => []],
                ToolRegistry::EDITORS,
                self::whoami(...),
                needsJournal: false,
                asOwner: true,
            ),
            new ToolDefinition(
                'login_as',
                'Login as user',
                'Switch the active session of this credential to another administrable OJS user (reviewer, author, editor...). The switch belongs to the credential: every client using the same token changes account too, so for a few calls prefer the "actAs" argument of each tool. When the session ends, other tools answer impersonation_expired until logout_as or login_as is called. Requires allowImpersonation on the credential and OJS Validation::canAdminister().',
                'impersonation',
                ['properties' => [
                    'userId' => ['type' => 'integer', 'description' => 'Target OJS user ID. Pass this or username.'],
                    'username' => ['type' => 'string', 'description' => 'Target OJS username, always read as a username even when it is all digits.'],
                    'durationMinutes' => ['type' => 'integer', 'minimum' => self::MIN_DURATION_MINUTES, 'maximum' => self::MAX_DURATION_MINUTES, 'description' => 'Session duration in minutes (default 60, max 480).'],
                ]],
                ToolRegistry::MANAGERS,
                self::loginAs(...),
                write: true,
                needsJournal: false,
                asOwner: true,
            ),
            new ToolDefinition(
                'logout_as',
                'Logout as user',
                'End an active Login As session and return this credential to its owner account.',
                'impersonation',
                ['properties' => []],
                ToolRegistry::MANAGERS,
                self::logoutAs(...),
                write: true,
                needsJournal: false,
                asOwner: true,
            ),
        ];
    }

    /**
     * The user of an "actAs" argument, which holds a user ID or a username. Usernames may be all
     * digits (student or staff numbers): when the value is the ID of one account and the username
     * of another, it is refused instead of guessed.
     */
    public static function resolveTargetUser(mixed $identifier): User
    {
        $value = is_int($identifier) || is_string($identifier) ? trim((string) $identifier) : '';
        $byUsername = $value !== '' ? Repo::user()->getByUsername($value, true) : null;
        // "0012" is not an ID: only the exact decimal form is.
        $byId = (int) $value > 0 && (string) (int) $value === $value ? Repo::user()->get((int) $value, true) : null;
        if ($byId && $byUsername && $byId->getId() !== $byUsername->getId()) {
            throw ToolError::invalid('ambiguous_user', 'This value is the user ID of one account and the username of another: use login_as with "userId" or "username" instead of "actAs".');
        }
        return $byId ?? $byUsername ?? throw ToolError::notFound('User');
    }

    /** The user of login_as: by "userId", by "username", or by both when they are the same account. */
    protected static function loginTarget(ToolContext $ctx): User
    {
        $userId = $ctx->intArg('userId');
        $username = trim((string) $ctx->arg('username', ''));
        if ($userId === null && $username === '') {
            throw ToolError::invalid('missing_argument', 'Pass either "userId" or "username".');
        }
        $byId = $userId !== null ? Repo::user()->get($userId, true) : null;
        $byUsername = $username !== '' ? Repo::user()->getByUsername($username, true) : null;
        if (($userId !== null && !$byId) || ($username !== '' && !$byUsername)) {
            throw ToolError::notFound('User');
        }
        if ($byId && $byUsername && $byId->getId() !== $byUsername->getId()) {
            throw ToolError::invalid('conflicting_arguments', '"userId" and "username" are different accounts: pass only one.');
        }
        return $byId ?? $byUsername;
    }

    public static function whoami(ToolContext $ctx, array $args): array
    {
        $session = $ctx->session;
        $journals = [];
        foreach ($session->contexts() as $context) {
            $journals[] = [
                'journalId' => $context->getId(),
                'path' => $context->getPath(),
                'name' => $context->getLocalizedName(),
                'roles' => Roles::names($session->rolesIn($context->getId())),
            ];
        }
        return [
            'credential' => [
                'id' => $session->credential->id,
                'name' => $session->credential->name,
                'allowImpersonation' => $session->credential->allowImpersonation,
                'confirmWrites' => $session->credential->confirmWrites,
            ],
            'owner' => Formatter::user($session->ownerUser),
            'actingAs' => Formatter::user($session->user),
            'impersonating' => $session->isImpersonating(),
            'expiresAt' => $session->isImpersonating() ? $session->credential->actAsExpiresAt : null,
            // True: other tools are refused until logout_as or login_as.
            'loginAsExpired' => $session->credential->lapsedActAsUserId() !== null,
            'journals' => $journals,
        ];
    }

    public static function loginAs(ToolContext $ctx, array $args): array
    {
        $ownerSession = $ctx->session->asOwner();
        $ownerSession->requireImpersonation();
        $target = self::loginTarget($ctx);
        $ownerSession->validateImpersonationTarget($target);

        $minutes = $ctx->intArg('durationMinutes', self::DEFAULT_DURATION_MINUTES);
        $minutes = min(self::MAX_DURATION_MINUTES, max(self::MIN_DURATION_MINUTES, $minutes));
        $expiresAt = date('Y-m-d H:i:s', time() + ($minutes * 60));

        $targetSession = $ownerSession->withActingUser($target);
        if ($targetSession->isImpersonating() && !$targetSession->contexts()) {
            throw ToolError::denied('no_journal_for_target', 'The target user has no active role in any journal this credential can use here, so no tool would work as this account.');
        }
        $journals = [];
        foreach ($targetSession->contexts() as $context) {
            $journals[] = [
                'journalId' => $context->getId(),
                'path' => $context->getPath(),
                'name' => $context->getLocalizedName(),
                'roles' => Roles::names($targetSession->rolesIn($context->getId())),
            ];
        }

        $plan = [
            'actingAs' => Formatter::user($target),
            'durationMinutes' => $minutes,
            'expiresAt' => $expiresAt,
            'journals' => $journals,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Switch this credential to act as {$target->getFullName()} ({$target->getUsername()}) for {$minutes} minutes.", $plan);
        }

        $repo = new CredentialRepository();
        if ($target->getId() === $ownerSession->ownerUser->getId()) {
            $repo->clearActAs($ownerSession->credential->id);
            return [
                'applied' => true,
                'impersonating' => false,
                'actingAs' => Formatter::user($ownerSession->ownerUser),
                'journals' => $journals,
                '_auditEvent' => AuditLog::EVENT_IMPERSONATION_STOP,
                '_auditActingUserId' => $ownerSession->credential->actAsUserId,
            ];
        }

        $repo->setActAs($ownerSession->credential->id, $target->getId(), $expiresAt);
        return [
            'applied' => true,
            'impersonating' => true,
            '_auditEvent' => AuditLog::EVENT_IMPERSONATION_START,
            '_auditActingUserId' => $target->getId(),
        ] + $plan;
    }

    public static function logoutAs(ToolContext $ctx, array $args): array
    {
        $ownerSession = $ctx->session->asOwner();
        // Also set when the session is already over and waits for this call.
        $wasActing = $ownerSession->credential->actAsUserId;
        if (!$ctx->confirmed()) {
            return $ctx->preview("End the Login As session and return to {$ownerSession->ownerUser->getFullName()} ({$ownerSession->ownerUser->getUsername()}).", [
                'previousActingUserId' => $wasActing,
                'owner' => Formatter::user($ownerSession->ownerUser),
            ]);
        }
        (new CredentialRepository())->clearActAs($ownerSession->credential->id);
        return [
            'applied' => true,
            'impersonating' => false,
            'account' => Formatter::user($ownerSession->ownerUser),
        ] + ($wasActing !== null ? [
            '_auditEvent' => AuditLog::EVENT_IMPERSONATION_STOP,
            '_auditActingUserId' => $wasActing,
        ] : []);
    }
}
