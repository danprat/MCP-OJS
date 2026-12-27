<?php

/**
 * @file plugins/generic/mcpOjs/classes/security/AuditLog.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AuditLog
 *
 * @brief Writes and reads the audit log. Every entry keeps identifiers and options only: never a
 *  token, never editorial content (titles, abstracts, messages, files) that a tool read or wrote.
 */

namespace APP\plugins\generic\mcpOjs\classes\security;

use APP\plugins\generic\mcpOjs\classes\migration\SchemaMigration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;

class AuditLog
{
    public const RESULT_SUCCESS = 'success';
    public const RESULT_PREVIEW = 'preview';
    public const RESULT_DENIED = 'denied';
    public const RESULT_ERROR = 'error';
    public const RESULT_INVALID = 'invalid';
    public const RESULT_UNAUTHENTICATED = 'unauthenticated';
    public const RESULT_LIMITED = 'limited';

    public const EVENT_TOOL = 'tool';
    public const EVENT_AUTH = 'auth';
    public const EVENT_CREATE = 'credential.create';
    public const EVENT_REVOKE = 'credential.revoke';
    public const EVENT_JOURNAL_REMOVED = 'credential.journal_removed';
    public const EVENT_IMPERSONATION_START = 'impersonation.start';
    public const EVENT_IMPERSONATION_STOP = 'impersonation.stop';
    public const EVENT_PURGE = 'audit.purge';

    /**
     * Entries younger than this cannot be deleted. The rate limit counts the calls of the last
     * minute in this table, so deleting them would reset it.
     */
    public const PURGE_MIN_AGE_SECONDS = 86400;

    /** Option names whose values may go into the details of an entry (identifiers and options). */
    public const DETAIL_KEYS = [
        'journal', 'submissionId', 'publicationId', 'reviewRoundId', 'reviewAssignmentId', 'reviewerId',
        'userId', 'userGroupId', 'stageId', 'stageAssignmentId', 'decision', 'decisionId', 'issueId', 'fileId', 'genreId',
        'fileStage', 'galleyId', 'discussionId', 'contributorId', 'logId', 'status', 'reviewMethod', 'recommendOnly',
        'canChangeMetadata', 'sendEmail', 'emailTemplate', 'confirm', 'offset', 'count', 'locale',
        'responseDueDate', 'reviewDueDate', 'fields', 'reviewRoundStatus', 'dateFrom', 'dateTo', 'orderBy',
        'actAs', 'targetUserId', 'durationMinutes', 'recommendation', 'saveDraft', 'sourceSubmissionFileId',
        'viewable', 'submit', 'sectionId',
        'dateSubmitted', 'dateLastActivity', 'dateDecided', 'date', 'createdAt', 'updatedAt',
        'dateLogged', 'dateSent', 'dateAssigned', 'dateNotified', 'dateConfirmed', 'dateCompleted',
        'dateConsidered', 'dateAcknowledged', 'dateReminded', 'dateRated', 'dateCancelled',
        'dateResponseDue', 'dateDue', 'syncLogs', 'logEvent', 'includeEmails',
        'eventType', 'senderId', 'recipientUserIds',
        'auditCredential', 'auditResult', 'auditTool', 'auditFrom', 'auditTo', 'deleted',
    ];

    /**
     * Write an entry. A failure to write goes to the server error log for the administrator; it
     * does not change the answer the agent gets.
     */
    public function log(array $entry): void
    {
        try {
            $this->write($entry);
        } catch (\Throwable $e) {
            error_log('mcpOjs: could not write the audit log: ' . $e->getMessage());
        }
    }

    /** Insert an entry; throws when the database refuses it. */
    protected function write(array $entry): void
    {
        DB::table(SchemaMigration::TABLE_AUDIT)->insert([
            'created_at' => Core::getCurrentDate(),
            'credential_id' => $entry['credentialId'] ?? null,
            'user_id' => $entry['userId'] ?? null,
            'acting_user_id' => $entry['actingUserId'] ?? null,
            'actor_id' => $entry['actorId'] ?? null,
            'context_id' => $entry['contextId'] ?? null,
            'event' => $entry['event'] ?? self::EVENT_TOOL,
            'tool' => isset($entry['tool']) ? mb_substr((string) $entry['tool'], 0, 64) : null,
            'submission_id' => $entry['submissionId'] ?? null,
            'result' => $entry['result'],
            'error_code' => isset($entry['errorCode']) ? mb_substr((string) $entry['errorCode'], 0, 64) : null,
            'message' => isset($entry['message']) ? mb_substr(self::redact((string) $entry['message']), 0, 255) : null,
            'details' => !empty($entry['details']) ? json_encode(self::safeDetails($entry['details']), JSON_UNESCAPED_UNICODE) : null,
            'ip' => isset($entry['ip']) ? mb_substr((string) $entry['ip'], 0, 64) : null,
            'user_agent' => isset($entry['userAgent']) ? mb_substr(self::redact((string) $entry['userAgent']), 0, 255) : null,
            'duration_ms' => $entry['durationMs'] ?? null,
        ]);
    }

    /** Keep only identifiers and options; scalar values, short strings, lists of integers. */
    public static function safeDetails(array $details): array
    {
        $safe = [];
        foreach ($details as $key => $value) {
            if (!in_array($key, self::DETAIL_KEYS, true)) {
                continue;
            }
            if (is_bool($value) || is_int($value) || is_float($value)) {
                $safe[$key] = $value;
            } elseif (is_string($value)) {
                $safe[$key] = mb_substr(self::redact($value), 0, 64);
            } elseif (is_array($value)) {
                $safe[$key] = array_slice(array_values(array_filter($value, fn ($v) => is_int($v) || (is_string($v) && strlen($v) <= 64))), 0, 50);
            }
        }
        return $safe;
    }

    /** Remove anything shaped like a token from a text. */
    public static function redact(string $text): string
    {
        return preg_replace('/' . preg_quote(CredentialRepository::TOKEN_PREFIX, '/') . '[A-Za-z0-9_-]{8,}/', CredentialRepository::TOKEN_PREFIX . '[redacted]', $text);
    }

    /** Tool calls of a credential in the last seconds (rate limit), login_as and logout_as included. */
    public function countRecentCalls(int $credentialId, int $seconds): int
    {
        return DB::table(SchemaMigration::TABLE_AUDIT)
            ->where('credential_id', $credentialId)
            ->whereNotNull('tool')
            ->where('created_at', '>=', date('Y-m-d H:i:s', time() - $seconds))
            ->count();
    }

    /**
     * A page of the log.
     *
     * @param int[]|null $contextIds null: every entry (site administrators). Otherwise the entries
     *  of those journals, and the entries without a journal of the credentials in $credentialIds.
     * @param int[] $credentialIds
     *
     * @return array{items: object[], total: int}
     */
    public function getMany(?array $contextIds, array $credentialIds, array $filters, int $offset, int $count): array
    {
        $query = DB::table(SchemaMigration::TABLE_AUDIT);
        if ($contextIds !== null) {
            $query->where(function ($q) use ($contextIds, $credentialIds) {
                $q->whereIn('context_id', $contextIds ?: [0]);
                if ($credentialIds) {
                    $q->orWhere(fn ($q) => $q->whereNull('context_id')->whereIn('credential_id', $credentialIds));
                }
            });
        }
        $this->applyFilters($query, $filters);
        $total = (clone $query)->count();
        $items = $query->orderByDesc('audit_id')->offset($offset)->limit($count)->get()->all();
        return ['items' => $items, 'total' => $total];
    }

    protected function applyFilters(Builder $query, array $filters): void
    {
        foreach (['credential_id' => 'credentialId', 'result' => 'result', 'tool' => 'tool', 'event' => 'event', 'submission_id' => 'submissionId', 'context_id' => 'contextId'] as $column => $key) {
            if (isset($filters[$key]) && $filters[$key] !== '') {
                $query->where($column, $filters[$key]);
            }
        }
        if (isset($filters['credentialIds']) && is_array($filters['credentialIds'])) {
            $query->whereIn('credential_id', $filters['credentialIds'] ?: [0]);
        }
        if (!empty($filters['dateFrom'])) {
            $query->where('created_at', '>=', $filters['dateFrom'] . ' 00:00:00');
        }
        if (!empty($filters['dateTo'])) {
            $query->where('created_at', '<=', $filters['dateTo'] . ' 23:59:59');
        }
    }

    /** The entries of a filter that may be deleted: old enough, and never the record of a deletion. */
    protected function purgeable(array $filters): Builder
    {
        $query = DB::table(SchemaMigration::TABLE_AUDIT)
            ->where('created_at', '<', date('Y-m-d H:i:s', time() - self::PURGE_MIN_AGE_SECONDS))
            ->where('event', '<>', self::EVENT_PURGE);
        $this->applyFilters($query, $filters);
        return $query;
    }

    /**
     * What purge() would delete now, to show before asking for confirmation.
     *
     * @return array{total: int, upToId: int}
     */
    public function previewPurge(array $filters): array
    {
        $query = $this->purgeable($filters);
        return ['total' => (clone $query)->count(), 'upToId' => (int) $query->max('audit_id')];
    }

    /**
     * Delete the entries of a filter and record who did it, both or neither.
     *
     * @param int $upToId From previewPurge(): entries that became old enough after the person saw
     *  the count are left alone.
     * @param array $entry Who and from where (actorId, ip, userAgent), for the record of the deletion.
     *
     * @return int Entries deleted
     */
    public function purge(array $filters, int $upToId, array $entry): int
    {
        return DB::transaction(function () use ($filters, $upToId, $entry) {
            $deleted = $this->purgeable($filters)->where('audit_id', '<=', $upToId)->delete();
            if ($deleted) {
                $this->write($entry + [
                    'event' => self::EVENT_PURGE,
                    'result' => self::RESULT_SUCCESS,
                    'details' => ['deleted' => $deleted] + array_filter([
                        'auditCredential' => $filters['credentialId'] ?? '',
                        'auditResult' => $filters['result'] ?? '',
                        'auditTool' => $filters['tool'] ?? '',
                        'auditFrom' => $filters['dateFrom'] ?? '',
                        'auditTo' => $filters['dateTo'] ?? '',
                    ], fn ($value) => $value !== ''),
                ]);
            }
            return $deleted;
        });
    }
}
