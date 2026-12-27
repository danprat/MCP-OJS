<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/DateHelper.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DateHelper
 *
 * @brief Date validation, normalisation and activity-log helpers shared by the
 *  manager-only workflow date-editing tools.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\facades\Repo;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;
use PKP\core\PKPApplication;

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
}
