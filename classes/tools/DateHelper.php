<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/DateHelper.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DateHelper
 *
 * @brief Date validation, normalisation, activity-log helpers, and automatic
 *  timestamp synchronisation for event_log, email_log, and peer review comments.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\decision\DecisionType;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\log\event\SubmissionFileEventLogEntry;
use PKP\log\SubmissionEmailLogEventType;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\SubmissionComment;
use PKP\submissionFile\SubmissionFile;

class DateHelper
{
    /**
     * Validate and normalise a date string to "YYYY-MM-DD HH:MM:SS".
     *
     * When a date-only value (YYYY-MM-DD) is supplied, the time-of-day from $existing
     * is preserved (defaulting to 00:00:00). If $allowFuture is false and the date-only
     * value is today, a preserved time later than $now is capped to $now's time-of-day
     * so the result never lands in the future.
     */
    public static function normalize(
        mixed $raw,
        string $fieldName,
        ?string $existing = null,
        bool $allowFuture = false,
        ?string $now = null,
    ): string {
        if (!is_string($raw)) {
            throw ToolError::invalid('invalid_date', "\"{$fieldName}\" must be a valid date (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS).");
        }
        $value = trim($raw);
        if ($value === '') {
            throw ToolError::invalid('invalid_date', "\"{$fieldName}\" must be a valid date (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS).");
        }
        $nowStr = $now ?? Core::getCurrentDate();

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];
            if ($year < 1900 || $year > 2100 || !checkdate($month, $day, $year)) {
                throw ToolError::invalid('invalid_date', "\"{$fieldName}\" must be a valid date (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS).");
            }
            $datePart = "{$m[1]}-{$m[2]}-{$m[3]}";
            if (!$allowFuture && $datePart > substr($nowStr, 0, 10)) {
                throw ToolError::invalid('future_date', "\"{$fieldName}\" cannot be in the future ({$datePart}).");
            }
            $timePart = '00:00:00';
            if ($existing !== null && preg_match('/^\d{4}-\d{2}-\d{2}[ T](\d{2}:\d{2}:\d{2})/', $existing, $tm)) {
                $timePart = $tm[1];
            }
            if (!$allowFuture && $datePart === substr($nowStr, 0, 10) && $timePart > substr($nowStr, 11, 8)) {
                $timePart = substr($nowStr, 11, 8);
            }
            return "{$datePart} {$timePart}";
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2}):(\d{2})$/', $value, $m)) {
            $year = (int) $m[1];
            $month = (int) $m[2];
            $day = (int) $m[3];
            $hour = (int) $m[4];
            $minute = (int) $m[5];
            $second = (int) $m[6];
            if ($year < 1900 || $year > 2100 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
                throw ToolError::invalid('invalid_date', "\"{$fieldName}\" must be a valid date (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS).");
            }
            $normalized = "{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}";
            if (!$allowFuture && $normalized > $nowStr) {
                throw ToolError::invalid('future_date', "\"{$fieldName}\" cannot be in the future ({$normalized}).");
            }
            return $normalized;
        }

        throw ToolError::invalid('invalid_date', "\"{$fieldName}\" must be a valid date (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS).");
    }

    /**
     * Format field => ['before' => ..., 'after' => ...] changes for the activity log.
     *
     * @param array<string, array{before: ?string, after: string}> $changes
     */
    public static function formatChanges(array $changes): string
    {
        $parts = [];
        foreach ($changes as $field => $change) {
            $before = !empty($change['before']) ? $change['before'] : '(none)';
            $parts[] = "{$field}: {$before} -> {$change['after']}";
        }
        return implode('; ', $parts);
    }

    /** Record a date change in OJS's submission activity log without clobbering date_last_activity. */
    public static function logChange(ToolContext $ctx, int $submissionId, int $eventType, string $message): void
    {
        $previousLastActivity = DB::table('submissions')
            ->where('submission_id', $submissionId)
            ->value('date_last_activity');

        Repo::eventLog()->add(Repo::eventLog()->newDataObject([
            'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
            'assocId' => $submissionId,
            'eventType' => $eventType,
            'userId' => $ctx->session->user->getId(),
            'message' => $message,
            'isTranslated' => true,
            'dateLogged' => Core::getCurrentDate(),
        ]));

        // Repo::eventLog()->add() unconditionally stamps date_last_activity with now().
        if ($previousLastActivity !== null) {
            DB::table('submissions')
                ->where('submission_id', $submissionId)
                ->update(['date_last_activity' => $previousLastActivity]);
        }
    }

    /** @return array{eventLog: array<int, string>, emailLog: array<int, string>, reviewComments: array<int, string>} */
    public static function emptySyncPlan(): array
    {
        return ['eventLog' => [], 'emailLog' => [], 'reviewComments' => []];
    }

    /**
     * @param array{eventLog: array<int, string>, emailLog: array<int, string>, reviewComments: array<int, string>} $plan
     * @return array{eventLog: int, emailLog: int, reviewComments: int}
     */
    public static function syncSummary(array $plan): array
    {
        return [
            'eventLog' => count($plan['eventLog']),
            'emailLog' => count($plan['emailLog']),
            'reviewComments' => count($plan['reviewComments']),
        ];
    }

    /**
     * Apply a planned timestamp sync across event_log, email_log, and submission_comments.
     *
     * @param array{eventLog: array<int, string>, emailLog: array<int, string>, reviewComments: array<int, string>} $plan
     * @return array{eventLog: int, emailLog: int, reviewComments: int}
     */
    public static function applySync(int $submissionId, array $plan): array
    {
        foreach ($plan['eventLog'] as $logId => $date) {
            DB::table('event_log')
                ->where('log_id', (int) $logId)
                ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
                ->where('assoc_id', $submissionId)
                ->update(['date_logged' => $date]);
        }
        foreach ($plan['emailLog'] as $logId => $date) {
            DB::table('email_log')
                ->where('log_id', (int) $logId)
                ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
                ->where('assoc_id', $submissionId)
                ->update(['date_sent' => $date]);
        }
        foreach ($plan['reviewComments'] as $commentId => $date) {
            DB::table('submission_comments')
                ->where('comment_id', (int) $commentId)
                ->where('submission_id', $submissionId)
                ->update(['date_posted' => $date]);
            DB::table('submission_comments')
                ->where('comment_id', (int) $commentId)
                ->where('submission_id', $submissionId)
                ->whereNotNull('date_modified')
                ->update(['date_modified' => $date]);
        }
        return self::syncSummary($plan);
    }

    /** @return array{eventLog: array<int, string>, emailLog: array<int, string>, reviewComments: array<int, string>} */
    public static function planSubmissionSync(int $submissionId, string $afterDateSubmitted): array
    {
        $plan = self::emptySyncPlan();
        $eventIds = DB::table('event_log')
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submissionId)
            ->where('event_type', PKPSubmissionEventLogEntry::SUBMISSION_LOG_SUBMISSION_SUBMIT)
            ->pluck('log_id');
        foreach ($eventIds as $logId) {
            $plan['eventLog'][(int) $logId] = $afterDateSubmitted;
        }
        $emailIds = DB::table('email_log')
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submissionId)
            ->whereIn('event_type', [
                SubmissionEmailLogEventType::AUTHOR_SUBMISSION_ACK->value,
                SubmissionEmailLogEventType::NEEDS_EDITOR->value,
            ])
            ->pluck('log_id');
        foreach ($emailIds as $logId) {
            $plan['emailLog'][(int) $logId] = $afterDateSubmitted;
        }
        return $plan;
    }

    /** @return array{eventLog: array<int, string>, emailLog: array<int, string>, reviewComments: array<int, string>} */
    public static function planDecisionSync(
        int $submissionId,
        int $decisionId,
        ?DecisionType $decisionType,
        ?string $beforeDateDecided,
        string $afterDateDecided,
    ): array {
        $plan = self::emptySyncPlan();
        $query = DB::table('event_log')
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submissionId)
            ->whereIn('event_type', [
                PKPSubmissionEventLogEntry::SUBMISSION_LOG_EDITOR_DECISION,
                PKPSubmissionEventLogEntry::SUBMISSION_LOG_EDITOR_RECOMMENDATION,
            ]);
        if ($decisionType !== null && $decisionType->getLog() !== '') {
            $query->where('message', $decisionType->getLog());
        }
        $eventRows = $query->get(['log_id', 'date_logged']);
        if ($eventRows->count() === 1) {
            $plan['eventLog'][(int) $eventRows->first()->log_id] = $afterDateDecided;
        } elseif ($eventRows->count() > 1 && $beforeDateDecided !== null) {
            $closest = self::closestRow($eventRows->all(), 'date_logged', $beforeDateDecided, 120);
            if ($closest !== null) {
                $plan['eventLog'][(int) $closest->log_id] = $afterDateDecided;
            }
        }

        if ($beforeDateDecided === null) {
            return $plan;
        }
        $beforeTs = strtotime($beforeDateDecided);
        if ($beforeTs === false) {
            return $plan;
        }
        $otherDecisions = DB::table('edit_decisions')
            ->where('submission_id', $submissionId)
            ->where('edit_decision_id', '!=', $decisionId)
            ->get(['edit_decision_id', 'date_decided'])
            ->all();

        $decisionEmailLogRows = DB::table('event_log')
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submissionId)
            ->where('event_type', PKPSubmissionEventLogEntry::SUBMISSION_LOG_DECISION_EMAIL_SENT)
            ->get(['log_id', 'date_logged']);
        foreach ($decisionEmailLogRows as $row) {
            if (self::belongsToDecision($row->date_logged, $decisionId, $beforeTs, $otherDecisions, 30)) {
                $plan['eventLog'][(int) $row->log_id] = $afterDateDecided;
            }
        }

        $emailRows = DB::table('email_log')
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submissionId)
            ->whereIn('event_type', [
                SubmissionEmailLogEventType::EDITOR_NOTIFY_AUTHOR->value,
                SubmissionEmailLogEventType::EDITOR_NOTIFY_AUTHOR_UNSUITABLE->value,
                SubmissionEmailLogEventType::EDITOR_RECOMMEND_NOTIFY->value,
                SubmissionEmailLogEventType::REVIEW_NOTIFY_REVIEWER->value,
            ])
            ->get(['log_id', 'date_sent']);
        foreach ($emailRows as $row) {
            if (self::belongsToDecision($row->date_sent, $decisionId, $beforeTs, $otherDecisions, 30)) {
                $plan['emailLog'][(int) $row->log_id] = $afterDateDecided;
            }
        }
        return $plan;
    }

    /** @return array{eventLog: array<int, string>, emailLog: array<int, string>, reviewComments: array<int, string>} */
    public static function planFileSync(
        int $submissionId,
        int $fileId,
        int $fileStage,
        ?string $beforeCreated,
        ?string $beforeUpdated,
        ?string $afterCreated,
        ?string $afterUpdated,
    ): array {
        $plan = self::emptySyncPlan();
        $rows = DB::table('event_log')
            ->join('event_log_settings', 'event_log.log_id', '=', 'event_log_settings.log_id')
            ->where('event_log.assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('event_log.assoc_id', $submissionId)
            ->where('event_log_settings.setting_name', 'submissionFileId')
            ->where('event_log_settings.setting_value', (string) $fileId)
            ->get(['event_log.log_id', 'event_log.event_type']);

        foreach ($rows as $row) {
            $type = (int) $row->event_type;
            if (in_array($type, [
                SubmissionFileEventLogEntry::SUBMISSION_LOG_FILE_UPLOAD,
                SubmissionFileEventLogEntry::SUBMISSION_LOG_FILE_REVISION_UPLOAD,
            ], true)) {
                $target = $afterCreated ?? $afterUpdated;
                if ($target !== null) {
                    $plan['eventLog'][(int) $row->log_id] = $target;
                }
            } elseif ($type === SubmissionFileEventLogEntry::SUBMISSION_LOG_FILE_EDIT) {
                $target = $afterUpdated ?? $afterCreated;
                if ($target !== null) {
                    $plan['eventLog'][(int) $row->log_id] = $target;
                }
            }
        }

        if (in_array($fileStage, [
            SubmissionFile::SUBMISSION_FILE_REVIEW_REVISION,
            SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_REVISION,
        ], true)) {
            $beforeRef = $beforeUpdated ?? $beforeCreated;
            $afterRef = $afterUpdated ?? $afterCreated;
            if ($beforeRef !== null && $afterRef !== null) {
                $emailRows = DB::table('email_log')
                    ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
                    ->where('assoc_id', $submissionId)
                    ->where('event_type', SubmissionEmailLogEventType::AUTHOR_NOTIFY_REVISED_VERSION->value)
                    ->get(['log_id', 'date_sent']);
                $beforeTs = strtotime($beforeRef);
                if ($beforeTs !== false) {
                    foreach ($emailRows as $row) {
                        $rowTs = strtotime((string) $row->date_sent);
                        if ($rowTs !== false && abs($rowTs - $beforeTs) <= 60) {
                            $plan['emailLog'][(int) $row->log_id] = $afterRef;
                        }
                    }
                }
            }
        }
        return $plan;
    }

    /**
     * @param array<string, array{before: ?string, after: string}> $changes
     * @return array{eventLog: array<int, string>, emailLog: array<int, string>, reviewComments: array<int, string>}
     */
    public static function planReviewSync(int $submissionId, ReviewAssignment $assignment, array $changes): array
    {
        $plan = self::emptySyncPlan();
        $reviewId = (int) $assignment->getId();
        $round = (int) $assignment->getRound();
        $reviewerId = (int) $assignment->getReviewerId();
        $reviewer = Repo::user()->get($reviewerId, true);
        $reviewerName = $reviewer?->getFullName() ?? '';
        $reviewerEmail = $reviewer?->getEmail() ?? '';

        if (isset($changes['dateCompleted'])) {
            $commentIds = DB::table('submission_comments')
                ->where('submission_id', $submissionId)
                ->where('assoc_id', $reviewId)
                ->where('comment_type', SubmissionComment::COMMENT_TYPE_PEER_REVIEW)
                ->pluck('comment_id');
            foreach ($commentIds as $commentId) {
                $plan['reviewComments'][(int) $commentId] = $changes['dateCompleted']['after'];
            }
        }

        $eventMap = [
            'dateAssigned' => [PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_ASSIGN],
            'dateConfirmed' => [
                PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_ACCEPT,
                PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_DECLINE,
            ],
            'dateCompleted' => [PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_READY],
            'dateConsidered' => [PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_CONFIRMED],
            'dateReminded' => [
                PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_REMIND,
                PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_REMIND_AUTO,
            ],
            'dateCancelled' => [PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_CLEAR],
        ];
        $reviewerAuthored = [
            PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_ACCEPT,
            PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_DECLINE,
            PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_READY,
        ];

        foreach ($eventMap as $field => $types) {
            if (!isset($changes[$field])) {
                continue;
            }
            $before = $changes[$field]['before'];
            $after = $changes[$field]['after'];
            $rows = DB::table('event_log')
                ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
                ->where('assoc_id', $submissionId)
                ->whereIn('event_type', $types)
                ->get(['log_id', 'user_id', 'event_type', 'date_logged']);
            if ($rows->isEmpty()) {
                continue;
            }
            $settingsByLog = [];
            $settingRows = DB::table('event_log_settings')
                ->whereIn('log_id', $rows->pluck('log_id')->all())
                ->whereIn('setting_name', ['round', 'reviewAssignmentId', 'reviewerName'])
                ->get(['log_id', 'setting_name', 'setting_value']);
            foreach ($settingRows as $sr) {
                $settingsByLog[(int) $sr->log_id][$sr->setting_name] = $sr->setting_value;
            }

            $candidates = [];
            foreach ($rows as $row) {
                $settings = $settingsByLog[(int) $row->log_id] ?? [];
                if (isset($settings['round']) && (int) $settings['round'] !== $round) {
                    continue;
                }
                if (isset($settings['reviewAssignmentId'])) {
                    if ((int) $settings['reviewAssignmentId'] !== $reviewId) {
                        continue;
                    }
                } elseif (in_array((int) $row->event_type, $reviewerAuthored, true)) {
                    if ((int) $row->user_id !== $reviewerId) {
                        continue;
                    }
                } elseif (isset($settings['reviewerName']) && $reviewerName !== '') {
                    if ($settings['reviewerName'] !== $reviewerName) {
                        continue;
                    }
                }
                $candidates[] = $row;
            }

            if (count($candidates) === 1) {
                $plan['eventLog'][(int) $candidates[0]->log_id] = $after;
            } elseif (count($candidates) > 1 && $before !== null) {
                $closest = self::closestRow($candidates, 'date_logged', $before, 120);
                if ($closest !== null) {
                    $plan['eventLog'][(int) $closest->log_id] = $after;
                }
            }
        }

        $emailMap = [
            'dateNotified' => [
                SubmissionEmailLogEventType::REVIEW_REQUEST->value,
                SubmissionEmailLogEventType::REVIEW_REQUEST_SUBSEQUENT->value,
                SubmissionEmailLogEventType::REVIEW_RESEND->value,
            ],
            'dateConfirmed' => [
                SubmissionEmailLogEventType::REVIEW_CONFIRM->value,
                SubmissionEmailLogEventType::REVIEW_DECLINE->value,
                SubmissionEmailLogEventType::REVIEW_CONFIRM_ACK->value,
            ],
            'dateCompleted' => [SubmissionEmailLogEventType::REVIEW_COMPLETE->value],
            'dateAcknowledged' => [SubmissionEmailLogEventType::REVIEW_THANK_REVIEWER->value],
            'dateReminded' => [
                SubmissionEmailLogEventType::REVIEW_REMIND->value,
                SubmissionEmailLogEventType::REVIEW_REMIND_AUTO->value,
            ],
            'dateCancelled' => [SubmissionEmailLogEventType::REVIEW_CANCEL->value],
        ];

        $reviewerEmailLogIds = DB::table('email_log_users')
            ->where('user_id', $reviewerId)
            ->pluck('email_log_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($emailMap as $field => $types) {
            if (!isset($changes[$field])) {
                continue;
            }
            $before = $changes[$field]['before'];
            $after = $changes[$field]['after'];
            $rows = DB::table('email_log')
                ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
                ->where('assoc_id', $submissionId)
                ->whereIn('event_type', $types)
                ->get(['log_id', 'sender_id', 'recipients', 'date_sent']);
            $candidates = [];
            foreach ($rows as $row) {
                $linked = ((int) $row->sender_id === $reviewerId)
                    || in_array((int) $row->log_id, $reviewerEmailLogIds, true)
                    || ($reviewerEmail !== '' && stripos((string) $row->recipients, $reviewerEmail) !== false);
                if ($linked) {
                    $candidates[] = $row;
                }
            }
            if (count($candidates) === 1) {
                $plan['emailLog'][(int) $candidates[0]->log_id] = $after;
            } elseif (count($candidates) > 1 && $before !== null) {
                $beforeTs = strtotime($before);
                if ($beforeTs !== false) {
                    $withinCluster = array_filter($candidates, function ($row) use ($beforeTs) {
                        $ts = strtotime((string) $row->date_sent);
                        return $ts !== false && abs($ts - $beforeTs) <= 15;
                    });
                    if ($withinCluster) {
                        foreach ($withinCluster as $row) {
                            $plan['emailLog'][(int) $row->log_id] = $after;
                        }
                    } else {
                        $closest = self::closestRow($candidates, 'date_sent', $before, 120);
                        if ($closest !== null) {
                            $plan['emailLog'][(int) $closest->log_id] = $after;
                        }
                    }
                }
            }
        }

        return $plan;
    }

    private static function closestRow(array $rows, string $column, string $target, int $maxDiffSeconds): ?object
    {
        $targetTs = strtotime($target);
        if ($targetTs === false) {
            return null;
        }
        $best = null;
        $bestDiff = null;
        foreach ($rows as $row) {
            $ts = strtotime((string) $row->{$column});
            if ($ts === false) {
                continue;
            }
            $diff = abs($ts - $targetTs);
            if ($diff <= $maxDiffSeconds && ($bestDiff === null || $diff < $bestDiff)) {
                $best = $row;
                $bestDiff = $diff;
            }
        }
        return $best;
    }

    /** Voronoi nearest-decision test so emails of back-to-back decisions stay separate. */
    private static function belongsToDecision(
        ?string $rowDate,
        int $decisionId,
        int $beforeTs,
        array $otherDecisions,
        int $maxDiffSeconds,
    ): bool {
        if ($rowDate === null) {
            return false;
        }
        $rowTs = strtotime($rowDate);
        if ($rowTs === false) {
            return false;
        }
        $myDiff = abs($rowTs - $beforeTs);
        if ($myDiff > $maxDiffSeconds) {
            return false;
        }
        foreach ($otherDecisions as $other) {
            $otherTs = strtotime((string) $other->date_decided);
            if ($otherTs === false) {
                continue;
            }
            $otherDiff = abs($rowTs - $otherTs);
            if ($otherDiff < $myDiff) {
                return false;
            }
            if ($otherDiff === $myDiff) {
                $otherId = (int) $other->edit_decision_id;
                $otherPrecedes = $otherTs <= $rowTs;
                $myPrecedes = $beforeTs <= $rowTs;
                if ($otherPrecedes && !$myPrecedes) {
                    return false;
                }
                if ($otherPrecedes === $myPrecedes && $otherId > $decisionId) {
                    return false;
                }
            }
        }
        return true;
    }
}
