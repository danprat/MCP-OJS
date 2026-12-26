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
use APP\plugins\generic\lorenzoOjsMcp\classes\security\AgentSession;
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
                'Switch the active session of this credential to another administrable OJS user (reviewer, author, editor...). Requires allowImpersonation on the credential and OJS Validation::canAdminister().',
                'impersonation',
                ['properties' => [
                    'userId' => ['type' => 'integer', 'description' => 'Target OJS user ID.'],
                    'username' => ['type' => 'string', 'description' => 'Target OJS username (used if userId is omitted).'],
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

    /** Resolve a user by numeric userId or username string. */
    public static function resolveTargetUser(AgentSession $ownerSession, mixed $identifier): User
    {
        $user = null;
        if (is_int($identifier) || (is_string($identifier) && ctype_digit(trim($identifier)))) {
            $id = (int) $identifier;
            if ($id > 0) {
                $user = Repo::user()->get($id, true);
            }
        } elseif (is_string($identifier) && trim($identifier) !== '') {
            $user = Repo::user()->getByUsername(trim($identifier), true);
        }
        if (!$user) {
            throw ToolError::notFound('User');
        }
        return $user;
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
            'journals' => $journals,
        ];
    }

    public static function loginAs(ToolContext $ctx, array $args): array
    {
        $ownerSession = $ctx->session->asOwner();
        $identifier = $ctx->arg('userId') ?? $ctx->arg('username');
        if ($identifier === null || $identifier === '') {
            throw ToolError::invalid('missing_argument', 'Pass either "userId" or "username".');
        }
        $target = self::resolveTargetUser($ownerSession, $identifier);
        $ownerSession->validateImpersonationTarget($target);

        $minutes = $ctx->intArg('durationMinutes', self::DEFAULT_DURATION_MINUTES);
        $minutes = min(self::MAX_DURATION_MINUTES, max(self::MIN_DURATION_MINUTES, $minutes));
        $expiresAt = date('Y-m-d H:i:s', time() + ($minutes * 60));

        $targetSession = $ownerSession->withActingUser($target);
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
                '_auditActingUserId' => null,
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
        $wasActing = $ctx->session->isImpersonating() ? $ctx->session->user->getId() : null;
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
            '_auditEvent' => AuditLog::EVENT_IMPERSONATION_STOP,
            '_auditActingUserId' => $wasActing,
        ];
    }
}
