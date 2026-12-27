<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/DateTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DateTools
 *
 * @brief Work done outside OJS (email, messaging, paper) and entered later: the dates it really
 *  happened, and notes for what OJS has no place for. The activity log only grows: a correction
 *  adds an entry with both dates and the reason, and no entry is ever changed or deleted.
 *
 * OJS takes the latest decision by its date, so a correction never changes the order of events.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\decision\Decision;
use APP\facades\Repo;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolDefinition;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submissionFile\SubmissionFile;

class DateTools
{
    /** Events whose date can be corrected, with the ID each one needs. */
    public const EVENTS = [
        'submitted' => null,
        'decision' => 'decisionId',
        'review_assigned' => 'reviewAssignmentId',
        'review_answered' => 'reviewAssignmentId',
        'review_completed' => 'reviewAssignmentId',
    ];

    /** Decisions that open a review round. */
    public const OPENS_ROUND = [Decision::EXTERNAL_REVIEW, Decision::NEW_EXTERNAL_ROUND];

    public const MIN_REASON = 15;
    public const MAX_TEXT = 1000;

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        return [
            new ToolDefinition(
                'correct_date',
                'Correct date of an event',
                'Give an event the date it really happened, when the work was done outside OJS (email, messaging, paper) and entered later: the receipt of the submission, a decision, and the assignment, the answer and the completion of a review. The activity log gets an entry with the old date, the new one, who changed it and the reason; its other entries stay as they are. Events keep their order: when several move back, start with the earliest (submitted, the decision that sent it to review, then each review, then the next decision). The editorial statistics count from the new dates.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'event' => ['type' => 'string', 'enum' => array_keys(self::EVENTS), 'description' => 'review_answered is when the reviewer accepted or declined.'],
                    'decisionId' => ['type' => 'integer', 'description' => 'For decision: from get_submission_workflow.'],
                    'reviewAssignmentId' => ['type' => 'integer', 'description' => 'For the events of a review: from list_reviews.'],
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD: the day it really happened.'],
                    'reason' => ['type' => 'string', 'minLength' => self::MIN_REASON, 'description' => 'How it happened and what shows it, e.g. "Review received by WhatsApp; entered in OJS on 25 December". In the words of the person who knows: ask when they did not say, never make one up. Kept in the activity log.'],
                ], 'required' => ['submissionId', 'event', 'date', 'reason']],
                ToolRegistry::MANAGERS,
                self::correct(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'add_history_note',
                'Add note to activity log',
                'Add a note to the activity log of a submission, for something that happened outside OJS and has no place in it (a phone call, a reminder by messaging, an extension agreed by email). The entry is dated now and says when it happened. Notes cannot be changed or deleted. Editors and assistants of the journal read the log: leave out what a reviewer wrote for the editor only.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'note' => ['type' => 'string', 'description' => 'What happened, and how.'],
                    'date' => ['type' => 'string', 'description' => 'YYYY-MM-DD: when it happened, if not today.'],
                ], 'required' => ['submissionId', 'note']],
                ToolRegistry::DECIDERS,
                self::addNote(...),
                write: true,
            ),
        ];
    }

    public static function correct(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        if (!$submission->getData('dateSubmitted') || $submission->getData('submissionProgress')) {
            throw ToolError::invalid('not_submitted', 'The submission has not been submitted yet.');
        }
        $event = (string) $ctx->arg('event');
        if (!array_key_exists($event, self::EVENTS)) {
            throw ToolError::invalid('invalid_argument', '"event" must be one of: ' . implode(', ', array_keys(self::EVENTS)) . '.');
        }
        $id = self::EVENTS[$event] === null ? null : $ctx->requireInt(self::EVENTS[$event]);
        $date = self::date($ctx->requireString('date'));
        $reason = self::text($ctx->requireString('reason'));
        if (mb_strlen($reason) < self::MIN_REASON) {
            throw ToolError::invalid('reason_required', 'Say how it happened and what shows it: the reason stays in the activity log.');
        }

        $target = self::target($submission, $event, $id);
        if ($target['date'] === null) {
            throw ToolError::invalid('no_date', 'This has not happened in OJS yet: record it first, then correct its date.');
        }
        $before = $target['date'];
        if ($date === substr($before, 0, 10)) {
            throw ToolError::invalid('nothing_to_change', 'It already has this date.');
        }
        $after = self::fit($date, substr($before, 11) ?: '00:00:00', $target['after'], $target['before']);

        $plan = [
            'submissionId' => $submission->getId(),
            'event' => $event,
            'what' => $target['label'],
            'before' => $before,
            'after' => $after,
            'reason' => $reason,
            'log' => 'The activity log gets an entry with both dates, your name and the reason. Its other entries, files and emails keep their own dates.',
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Correct the date of the {$target['label']} of submission {$submission->getId()} from " . substr($before, 0, 10) . " to {$date}.", $plan);
        }
        match ($event) {
            'submitted' => Repo::submission()->edit($submission, ['dateSubmitted' => $after]),
            // The repository of decisions has no edit(): OJS never changes one.
            'decision' => DB::table('edit_decisions')->where('edit_decision_id', $id)->where('submission_id', $submission->getId())->update(['date_decided' => $after]),
            'review_assigned' => Repo::reviewAssignment()->edit($target['assignment'], ['dateAssigned' => $after]),
            'review_answered' => Repo::reviewAssignment()->edit($target['assignment'], ['dateConfirmed' => $after]),
            'review_completed' => Repo::reviewAssignment()->edit($target['assignment'], ['dateCompleted' => $after]),
        };
        self::log($ctx, $submission, self::correctionMessage((string) $submission->getData('locale'), $target['label'], substr($before, 0, 10), $date, $reason));
        return ['applied' => true] + $plan;
    }

    /**
     * The entry of the activity log. In Indonesian for a manuscript in Indonesian: assessors read it.
     * It says what was corrected and when it was entered, and never hides that it is a correction.
     */
    public static function correctionMessage(string $locale, string $label, string $from, string $to, string $reason): string
    {
        if (str_starts_with($locale, 'id')) {
            return "Koreksi tanggal ({$label}) dari {$from} menjadi {$to}, dicatat di OJS pada " . date('Y-m-d') . ". Alasan: {$reason}";
        }
        return "Date of the {$label} corrected from {$from} to {$to}. Reason: {$reason}";
    }

    public static function addNote(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $note = self::text($ctx->requireString('note'));
        if ($note === '') {
            throw ToolError::invalid('invalid_argument', '"note" is empty.');
        }
        $date = $ctx->arg('date') === null ? date('Y-m-d') : self::date($ctx->requireString('date'));
        $message = "Note, {$date}: {$note}";
        if (!$ctx->confirmed()) {
            return $ctx->preview("Add a note to the activity log of submission {$submission->getId()}. It cannot be changed or deleted later.", ['submissionId' => $submission->getId(), 'entry' => $message]);
        }
        self::log($ctx, $submission, $message);
        return ['applied' => true, 'submissionId' => $submission->getId(), 'entry' => $message];
    }

    /**
     * The event, and those it must stay between.
     *
     * @return array{date: ?string, label: string, assignment: ?ReviewAssignment, after: array<string, string>, before: array<string, string>}
     */
    protected static function target(Submission $submission, string $event, ?int $id): array
    {
        $submitted = (string) $submission->getData('dateSubmitted');
        // In the order OJS reads them.
        $decisions = array_values(Repo::decision()->getCollector()->filterBySubmissionIds([$submission->getId()])->getMany()->all());
        $assignments = array_values(Repo::reviewAssignment()->getCollector()->filterBySubmissionIds([$submission->getId()])->getMany()->all());
        $name = fn (Decision $d): string => 'decision ' . WorkflowTools::decisionName((int) $d->getData('decision')) . " ({$d->getId()})";
        $target = ['date' => null, 'label' => '', 'assignment' => null, 'after' => [], 'before' => []];

        if ($event === 'submitted') {
            $target['date'] = $submitted;
            $target['label'] = 'submission';
            foreach ($decisions as $decision) {
                $target['before'][$name($decision)] = (string) $decision->getData('dateDecided');
            }
            foreach ($assignments as $assignment) {
                $target['before']["assignment of review {$assignment->getId()}"] = (string) $assignment->getDateAssigned();
            }
            return $target;
        }

        if ($event === 'decision') {
            $index = array_search($id, array_map(fn (Decision $d) => (int) $d->getId(), $decisions), true);
            if ($index === false) {
                throw ToolError::notFound('Decision');
            }
            $decision = $decisions[$index];
            $target['date'] = (string) $decision->getData('dateDecided');
            $target['label'] = $name($decision);
            $target['after']['submission'] = $submitted;
            if ($index > 0) {
                $target['after'][$name($decisions[$index - 1])] = (string) $decisions[$index - 1]->getData('dateDecided');
            }
            if (isset($decisions[$index + 1])) {
                $target['before'][$name($decisions[$index + 1])] = (string) $decisions[$index + 1]->getData('dateDecided');
            }
            foreach ($assignments as $assignment) {
                if (self::openedBy($decisions, (int) $assignment->getRound())?->getId() === $decision->getId()) {
                    $target['before']["assignment of review {$assignment->getId()}"] = (string) $assignment->getDateAssigned();
                }
            }
            if (in_array((int) $decision->getData('decision'), [Decision::PENDING_REVISIONS, Decision::RESUBMIT], true)) {
                self::keepRevisionsAside($submission, $decision, $target);
            }
            return $target;
        }

        $assignment = array_values(array_filter($assignments, fn (ReviewAssignment $a) => (int) $a->getId() === $id))[0] ?? null;
        if (!$assignment) {
            throw ToolError::notFound('Review assignment');
        }
        $label = "review {$id} (round {$assignment->getRound()})";
        $assigned = $assignment->getDateAssigned();
        $answered = $assignment->getDateConfirmed();
        $completed = $assignment->getDateCompleted();
        $target['assignment'] = $assignment;
        switch ($event) {
            case 'review_assigned':
                $target['date'] = $assigned;
                $target['label'] = "assignment of {$label}";
                $target['after']['submission'] = $submitted;
                if ($opening = self::openedBy($decisions, (int) $assignment->getRound())) {
                    $target['after'][$name($opening)] = (string) $opening->getData('dateDecided');
                }
                $target['before'] = ['answer of the reviewer' => (string) $answered, 'completion of the review' => (string) $completed];
                break;
            case 'review_answered':
                $target['date'] = $answered;
                $target['label'] = "answer to {$label}";
                $target['after'] = ['assignment of the review' => (string) $assigned];
                $target['before'] = ['completion of the review' => (string) $completed];
                break;
            default:
                $target['date'] = $completed;
                $target['label'] = "completion of {$label}";
                $target['after'] = ['assignment of the review' => (string) $assigned, 'answer of the reviewer' => (string) $answered];
        }
        return $target;
    }

    /** The decision that opened a round, unless a round was cancelled and the count is not sure. */
    protected static function openedBy(array $decisions, int $round): ?Decision
    {
        foreach ($decisions as $decision) {
            if ((int) $decision->getData('decision') === Decision::CANCEL_REVIEW_ROUND) {
                return null;
            }
        }
        $opening = array_values(array_filter($decisions, fn (Decision $d) => in_array((int) $d->getData('decision'), self::OPENS_ROUND, true)));
        return $opening[$round - 1] ?? null;
    }

    /**
     * OJS takes a revision as an answer to the decision when its file is newer than the decision. A
     * file must stay on the side it is on, or the status of the round would change.
     */
    protected static function keepRevisionsAside(Submission $submission, Decision $decision, array &$target): void
    {
        if (!$decision->getData('reviewRoundId')) {
            return;
        }
        $files = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByReviewRoundIds([(int) $decision->getData('reviewRoundId')])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_REVIEW_REVISION])
            ->getMany();
        foreach ($files as $file) {
            $uploaded = (string) $file->getData('updatedAt');
            $target[$uploaded >= $target['date'] ? 'before' : 'after']["revision file {$file->getId()}"] = $uploaded;
        }
    }

    /**
     * The date with the time of day it had, moved within the day where needed to stay between its neighbours.
     *
     * @param array<string, string> $after what comes earlier
     * @param array<string, string> $before what comes later
     */
    protected static function fit(string $date, string $time, array $after, array $before): string
    {
        foreach (array_filter($after) as $label => $limit) {
            if ($date < substr($limit, 0, 10)) {
                throw ToolError::invalid('out_of_order', "This cannot be before the {$label}, on " . substr($limit, 0, 10) . (str_starts_with($label, 'revision file') ? ': files keep the date of their upload.' : '. If that one also happened earlier, correct it first.'));
            }
        }
        foreach (array_filter($before) as $label => $limit) {
            if ($date > substr($limit, 0, 10)) {
                throw ToolError::invalid('out_of_order', "This cannot be after the {$label}, on " . substr($limit, 0, 10) . '.');
            }
        }
        $value = strtotime("{$date} {$time}");
        $low = max([strtotime("{$date} 00:00:00"), ...array_map(fn ($l) => strtotime($l) + 1, array_values(array_filter($after)))]);
        $high = min([strtotime("{$date} 23:59:59"), strtotime(Core::getCurrentDate()), ...array_map(fn ($l) => strtotime($l) - 1, array_values(array_filter($before)))]);
        if ($low > $high) {
            throw ToolError::invalid('out_of_order', 'There is no time left on this day between the events before and after it.');
        }
        return date('Y-m-d H:i:s', max($low, min($high, $value)));
    }

    protected static function date(string $date): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw ToolError::invalid('invalid_date', '"date" must be a date YYYY-MM-DD.');
        }
        if ($date > date('Y-m-d')) {
            throw ToolError::invalid('invalid_date', 'The date is in the future.');
        }
        return $date;
    }

    /** One line without markup, for the activity log. */
    protected static function text(string $text): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', str_replace(['<', '>'], '', strip_tags($text)))), 0, self::MAX_TEXT);
    }

    protected static function log(ToolContext $ctx, Submission $submission, string $message): void
    {
        Repo::eventLog()->add(Repo::eventLog()->newDataObject([
            'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
            'assocId' => $submission->getId(),
            'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_METADATA_UPDATE,
            'userId' => $ctx->session->user->getId(),
            'message' => $message,
            'isTranslated' => true,
            'dateLogged' => Core::getCurrentDate(),
        ]));
    }
}
