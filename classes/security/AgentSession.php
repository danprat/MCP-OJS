<?php

/**
 * @file plugins/generic/lorenzoOjsMcp/classes/security/AgentSession.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AgentSession
 *
 * @brief What one request may do: the intersection of the credential (journals and tools) with
 *  what the bound account may do in OJS *now*. Roles, the account's state and submission access
 *  are read again at every request, so a disabled account, a lost role or a removed assignment
 *  apply on the very next call, while the token stays the same.
 *
 *  Submission access is OJS's own: Repo::user()->getAccessibleWorkflowStages(), the function the
 *  core policies (SubmissionAccessPolicy, WorkflowStageAccessPolicy) are built on.
 */

namespace APP\plugins\generic\lorenzoOjsMcp\classes\security;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\lorenzoOjsMcp\classes\mcp\ToolError;
use APP\plugins\generic\lorenzoOjsMcp\LorenzoOjsMcpPlugin;
use APP\submission\Submission;
use PKP\context\Context;
use PKP\db\DAORegistry;
use PKP\security\Role;
use PKP\security\RoleDAO;
use PKP\security\Validation;
use PKP\stageAssignment\StageAssignment;
use PKP\user\User;

class AgentSession
{
    /** Roles that work on submissions as editors. */
    public const EDITORIAL_ROLES = [
        Role::ROLE_ID_SITE_ADMIN,
        Role::ROLE_ID_MANAGER,
        Role::ROLE_ID_SUB_EDITOR,
        Role::ROLE_ID_ASSISTANT,
    ];

    /** Every role supported for active acting sessions (including Login As reviewer/author). */
    public const ACTIVE_ROLES = [
        Role::ROLE_ID_SITE_ADMIN,
        Role::ROLE_ID_MANAGER,
        Role::ROLE_ID_SUB_EDITOR,
        Role::ROLE_ID_ASSISTANT,
        Role::ROLE_ID_AUTHOR,
        Role::ROLE_ID_REVIEWER,
    ];

    /** @var array<int, int[]> */
    protected array $roles = [];

    /** @var array<int, int[]> */
    protected array $ownerRoles = [];

    /** @var array<int, Context>|null */
    protected ?array $contexts = null;

    protected ?bool $isSiteAdmin = null;
    protected ?bool $ownerIsSiteAdmin = null;

    public readonly User $ownerUser;

    public function __construct(
        public readonly Credential $credential,
        public readonly User $user,
        protected LorenzoOjsMcpPlugin $plugin,
        /** The journal of the endpoint address, when the agent connected to a journal's own endpoint. */
        public readonly ?Context $endpointContext = null,
        ?User $ownerUser = null,
    ) {
        $this->ownerUser = $ownerUser ?? $user;
    }

    public function isImpersonating(): bool
    {
        return $this->user->getId() !== $this->ownerUser->getId();
    }

    public function withActingUser(User $user): self
    {
        return new self($this->credential, $user, $this->plugin, $this->endpointContext, $this->ownerUser);
    }

    public function asOwner(): self
    {
        return $this->isImpersonating() ? $this->withActingUser($this->ownerUser) : $this;
    }

    public function isSiteAdmin(): bool
    {
        if ($this->isSiteAdmin === null) {
            /** @var RoleDAO $roleDao */
            $roleDao = DAORegistry::getDAO('RoleDAO');
            $this->isSiteAdmin = $roleDao->userHasRole(Application::SITE_CONTEXT_ID, $this->user->getId(), Role::ROLE_ID_SITE_ADMIN);
        }
        return $this->isSiteAdmin;
    }

    public function ownerIsSiteAdmin(): bool
    {
        if ($this->ownerIsSiteAdmin === null) {
            /** @var RoleDAO $roleDao */
            $roleDao = DAORegistry::getDAO('RoleDAO');
            $this->ownerIsSiteAdmin = $roleDao->userHasRole(Application::SITE_CONTEXT_ID, $this->ownerUser->getId(), Role::ROLE_ID_SITE_ADMIN);
        }
        return $this->ownerIsSiteAdmin;
    }

    /**
     * The acting account's roles in a journal now (site administrators also get ROLE_ID_SITE_ADMIN).
     *
     * @return int[]
     */
    public function rolesIn(int $contextId): array
    {
        if (!isset($this->roles[$contextId])) {
            $this->roles[$contextId] = self::userRolesIn($this->user->getId(), $contextId);
            if ($this->isSiteAdmin()) {
                $this->roles[$contextId][] = Role::ROLE_ID_SITE_ADMIN;
            }
            $this->roles[$contextId] = array_values(array_unique($this->roles[$contextId]));
        }
        return $this->roles[$contextId];
    }

    /**
     * The credential owner's roles in a journal now.
     *
     * @return int[]
     */
    public function ownerRolesIn(int $contextId): array
    {
        if (!isset($this->ownerRoles[$contextId])) {
            $this->ownerRoles[$contextId] = self::userRolesIn($this->ownerUser->getId(), $contextId);
            if ($this->ownerIsSiteAdmin()) {
                $this->ownerRoles[$contextId][] = Role::ROLE_ID_SITE_ADMIN;
            }
            $this->ownerRoles[$contextId] = array_values(array_unique($this->ownerRoles[$contextId]));
        }
        return $this->ownerRoles[$contextId];
    }

    /** Whether the credential and its owner allow Login As impersonation. */
    public function ownerCanImpersonate(): bool
    {
        if (!$this->credential->allowImpersonation) {
            return false;
        }
        if ($this->ownerIsSiteAdmin()) {
            return true;
        }
        foreach ($this->credential->contextIds as $contextId) {
            if ($this->plugin->getEnabled($contextId) && in_array(Role::ROLE_ID_MANAGER, $this->ownerRolesIn($contextId), true)) {
                return true;
            }
        }
        return false;
    }

    /** Checked before a target is looked up, so a refusal does not tell whether an account exists. */
    public function requireImpersonation(): void
    {
        if (!$this->ownerCanImpersonate()) {
            throw ToolError::denied('impersonation_not_allowed', 'This credential is not allowed to use Login As (impersonation).');
        }
    }

    /** Validate that the credential owner may act as the target user right now. */
    public function validateImpersonationTarget(User $target): void
    {
        $this->requireImpersonation();
        if ($target->getDisabled()) {
            throw ToolError::denied('account_disabled', 'The target account is disabled and cannot be impersonated.');
        }
        if ($target->getId() === $this->ownerUser->getId()) {
            return;
        }
        if (!Validation::canAdminister($target->getId(), $this->ownerUser->getId())) {
            throw ToolError::denied('cannot_impersonate', 'The credential owner may not act as this user (OJS Validation::canAdminister allows managers to administer only users whose roles are all inside journals they manage, and never site administrators).');
        }
        if (!$this->ownerIsSiteAdmin()) {
            $hasSharedJournal = false;
            foreach ($this->credential->contextIds as $contextId) {
                if (!$this->plugin->getEnabled($contextId)) {
                    continue;
                }
                if (array_intersect(self::userRolesIn($target->getId(), $contextId), self::ACTIVE_ROLES)) {
                    $hasSharedJournal = true;
                    break;
                }
            }
            if (!$hasSharedJournal) {
                throw ToolError::denied('target_outside_credential_journals', 'The target user has no active role in any enabled journal of this credential.');
            }
        }
    }

    /** @return int[] */
    public static function userRolesIn(int $userId, int $contextId): array
    {
        /** @var RoleDAO $roleDao */
        $roleDao = DAORegistry::getDAO('RoleDAO');
        return array_map(fn (Role $role) => (int) $role->getRoleId(), $roleDao->getByUserId($userId, $contextId));
    }

    public function hasAnyRole(int $contextId, array $roleIds): bool
    {
        return (bool) array_intersect($roleIds, $this->rolesIn($contextId));
    }

    /** Managers and administrators see every submission of the journal; others only assigned ones. */
    public function canAccessUnassigned(int $contextId): bool
    {
        return $this->hasAnyRole($contextId, [Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER]);
    }

    /**
     * The journals this request may use:
     * - normally: credential journals where plugin is enabled and the account has an editorial role;
     * - when impersonating: credential journals where plugin is enabled, the owner is a manager/admin,
     *   and the acting user has an active role (editorial, author or reviewer).
     *
     * @return array<int, Context> by id
     */
    public function contexts(): array
    {
        if ($this->contexts === null) {
            $this->contexts = [];
            $contextDao = Application::getContextDAO();
            $impersonating = $this->isImpersonating();
            foreach ($this->credential->contextIds as $contextId) {
                $context = $contextDao->getById($contextId);
                if (!$context || !$this->plugin->getEnabled($contextId)) {
                    continue;
                }
                if ($this->endpointContext && $this->endpointContext->getId() !== $contextId) {
                    continue;
                }
                if ($impersonating) {
                    $ownerAllowed = (bool) array_intersect([Role::ROLE_ID_SITE_ADMIN, Role::ROLE_ID_MANAGER], $this->ownerRolesIn($contextId));
                    if ($ownerAllowed && $this->hasAnyRole($contextId, self::ACTIVE_ROLES)) {
                        $this->contexts[$contextId] = $context;
                    }
                } elseif ($this->hasAnyRole($contextId, self::EDITORIAL_ROLES)) {
                    $this->contexts[$contextId] = $context;
                }
            }
        }
        return $this->contexts;
    }

    /**
     * The journal a tool call is about, by URL path or id. Without one: the endpoint's journal, or
     * the only journal of the credential.
     */
    public function resolveContext(mixed $journal): Context
    {
        $contexts = $this->contexts();
        if ($journal === null || $journal === '') {
            if ($this->endpointContext && isset($contexts[$this->endpointContext->getId()])) {
                return $contexts[$this->endpointContext->getId()];
            }
            if (count($contexts) === 1) {
                return reset($contexts);
            }
            throw ToolError::invalid('journal_required', $contexts
                ? 'This credential can use several journals: pass "journal" with one of: ' . implode(', ', array_map(fn (Context $c) => $c->getPath(), $contexts)) . '.'
                : 'This credential cannot use any journal now (journals removed, plugin disabled or required role missing).');
        }
        foreach ($contexts as $context) {
            if ($context->getPath() === (string) $journal || (is_numeric($journal) && $context->getId() === (int) $journal)) {
                return $context;
            }
        }
        throw ToolError::denied('journal_not_allowed', 'Journal "' . mb_substr((string) $journal, 0, 64) . '" is not available to this credential.');
    }

    /** Roles of the account that work on a journal; the tool's roles must meet one of them. */
    public function requireRoles(Context $context, array $roleIds, string $what = 'This operation'): void
    {
        if (!$this->hasAnyRole($context->getId(), $roleIds)) {
            throw ToolError::denied('role_required', "{$what} needs a role the account does not have in this journal.");
        }
    }

    /**
     * A submission of the journal the account can open: same journal (checked on the server, not
     * trusted from the agent), and at least one workflow stage accessible to the account.
     */
    public function requireSubmission(Context $context, mixed $submissionId, array $allowedRoles = self::EDITORIAL_ROLES): Submission
    {
        $submissionId = (int) $submissionId;
        $submission = $submissionId > 0 ? Repo::submission()->get($submissionId) : null;
        if (!$submission || (int) $submission->getData('contextId') !== $context->getId()) {
            throw ToolError::notFound('Submission');
        }
        if (!$this->accessibleStages($context, $submission, $allowedRoles)) {
            throw ToolError::notFound('Submission');
        }
        return $submission;
    }

    /**
     * A submission of the journal where the acting user has an Author stage assignment.
     */
    public function requireAuthorSubmission(Context $context, mixed $submissionId): Submission
    {
        $submissionId = (int) $submissionId;
        $submission = $submissionId > 0 ? Repo::submission()->get($submissionId) : null;
        if (!$submission || (int) $submission->getData('contextId') !== $context->getId()) {
            throw ToolError::notFound('Submission');
        }
        if (!$this->hasAnyRole($context->getId(), [Role::ROLE_ID_AUTHOR])) {
            throw ToolError::notFound('Submission');
        }
        $isAuthor = StageAssignment::with(['userGroup'])
            ->withSubmissionIds([$submissionId])
            ->withUserId($this->user->getId())
            ->get()
            ->contains(fn ($a) => (int) ($a->userGroup?->roleId ?? 0) === Role::ROLE_ID_AUTHOR);
        if (!$isAuthor) {
            throw ToolError::notFound('Submission');
        }
        return $submission;
    }

    /**
     * Stages of the submission the account can work on, with the roles it has in each.
     *
     * @return array<int, int[]>
     */
    public function accessibleStages(Context $context, Submission $submission, array $allowedRoles = self::EDITORIAL_ROLES): array
    {
        $roles = $this->rolesIn($context->getId());
        if (!array_intersect($roles, $allowedRoles)) {
            return [];
        }
        // OJS gets every role of the account and the result is narrowed afterwards: a manager who is
        // the author of the submission must not count as a manager without an assignment, who sees all.
        $stages = Repo::user()->getAccessibleWorkflowStages($this->user->getId(), $context->getId(), $submission, $roles);
        return array_filter(array_map(fn (array $stageRoles) => array_values(array_intersect($stageRoles, $allowedRoles)), $stages));
    }

    /** The account works on that stage of the submission in one of the roles. */
    public function requireStageRole(Context $context, Submission $submission, int $stageId, array $roleIds, string $what = 'This operation'): void
    {
        $stages = $this->accessibleStages($context, $submission, $roleIds);
        if (!array_intersect($stages[$stageId] ?? [], $roleIds)) {
            throw ToolError::denied('stage_access_required', "{$what} needs an assignment on this stage of the submission.");
        }
    }
}
