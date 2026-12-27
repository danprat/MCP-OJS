<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/TaskTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class TaskTools
 *
 * @brief get_my_tasks: what waits for the account in a journal, in one call. Each group has the
 *  number of tasks, the oldest ones and the tools that take the next step.
 *
 *  Editorial tasks follow the access rule of the other tools (AgentSession::accessibleStages()):
 *  a manager who is the author of a submission does not see its reviewers here either.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\facades\Repo;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolDefinition;
use APP\submission\Collector;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\context\Context;
use PKP\doi\Doi;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewRound\ReviewRound;

class TaskTools
{
    public const DEFAULT_LIMIT = 5;
    public const MAX_LIMIT = 50;

    public const URGENT = 'urgent';
    public const PROBLEM = 'problem';
    public const WAITING = 'waiting';

    /** Every task: what it means and the tools of the next step, in that order. */
    public const TASKS = [
        'submissions_without_editor' => ['Submissions no editor is assigned to.', ['search_users', 'assign_participant']],
        'overdue_reviews' => ['Reviewers late to answer the request or to send the review.', ['remind_reviewer', 'update_review_assignment', 'unassign_reviewer']],
        'review_requests_to_answer' => ['Review requests to accept or decline.', ['reviewer_get_assignment', 'reviewer_respond_request']],
        'reviews_to_write' => ['Accepted reviews not submitted yet.', ['reviewer_get_assignment', 'reviewer_get_file', 'reviewer_submit_review']],
        'revisions_to_upload' => ['The editor asked for a revised manuscript.', ['author_get_submission', 'author_upload_revision']],
        'doi_problems' => ['DOIs whose deposit failed, or whose metadata changed after it.', ['list_dois', 'deposit_dois']],
        'reviews_to_confirm' => ['Reviews received that no editor has confirmed.', ['get_review', 'confirm_review']],
        'revisions_to_check' => ['Revised manuscripts sent by authors.', ['list_submission_files', 'get_submission_file', 'record_decision']],
        'decisions_to_take' => ['Every review or recommendation is in: a decision is due.', ['list_reviews', 'record_decision']],
        'reviewers_to_invite' => ['Review rounds without reviewers.', ['search_reviewers', 'assign_reviewer']],
        'submissions_to_screen' => ['New submissions assigned to the account, before review.', ['get_submission', 'record_decision']],
        'discussions_to_answer' => ['Discussions of the account whose last message is from someone else.', ['get_discussion', 'reply_discussion']],
        'copyediting_assigned' => ['Submissions in copyediting assigned to the account.', ['list_submission_files', 'upload_submission_file']],
        'production_assigned' => ['Submissions in production assigned to the account.', ['list_submission_files', 'create_galley', 'publish_publication']],
        'drafts_to_finish' => ['Submissions the author started and has not submitted.', ['author_get_submission', 'author_update_metadata', 'author_upload_submission_file', 'author_submit_submission']],
    ];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        return [
            new ToolDefinition(
                'get_my_tasks',
                'My tasks',
                'What waits for the account in a journal now, most pressing first: late reviews, submissions without an editor, revisions and reviews received, decisions due, unanswered discussions, DOI problems; for reviewers and authors, their own reviews and revisions. Start here for "what needs attention?". Each group has the total count, its oldest items and nextTools. Changes nothing.',
                'submissions',
                ['properties' => [
                    'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Items listed in each group (default 5); "count" is always the total.'],
                ]],
                ToolRegistry::ALL_ACTIVE,
                self::getMyTasks(...),
            ),
        ];
    }

    public static function getMyTasks(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $session = $ctx->session;
        $limit = min(self::MAX_LIMIT, max(1, $ctx->intArg('limit', self::DEFAULT_LIMIT)));

        /** @var array<string, array{priority: string, count: int, items: array}> $found */
        $found = [];
        if ($session->hasAnyRole($context->getId(), ToolRegistry::EDITORS)) {
            $found += self::editorialTasks($ctx, $limit);
        }
        if ($session->hasAnyRole($context->getId(), ToolRegistry::REVIEWERS)) {
            $found += self::reviewerTasks($ctx, $limit);
        }
        if ($session->hasAnyRole($context->getId(), ToolRegistry::AUTHORS)) {
            $found += self::authorTasks($ctx, $limit);
        }
        if ($session->hasAnyRole($context->getId(), ToolRegistry::PARTICIPANTS)) {
            $found['discussions_to_answer'] = self::discussions($ctx, $limit);
        }

        $tasks = [];
        foreach ([self::URGENT, self::PROBLEM, self::WAITING] as $priority) {
            foreach (self::TASKS as $name => [$meaning, $nextTools]) {
                if (($found[$name]['priority'] ?? null) !== $priority || !$found[$name]['count']) {
                    continue;
                }
                $tasks[] = [
                    'task' => $name,
                    'priority' => $priority,
                    'meaning' => $meaning,
                    'count' => $found[$name]['count'],
                    // Only tools this call could really be followed by.
                    'nextTools' => array_values(array_filter($nextTools, fn ($tool) => $session->credential->allowsTool($tool)
                        && $session->hasAnyRole($context->getId(), ToolRegistry::get($tool)?->roles ?? []))),
                    'items' => $found[$name]['items'],
                ];
            }
        }
        return [
            'journal' => $context->getPath(),
            'account' => $session->user->getUsername(),
            'roles' => Roles::names($session->rolesIn($context->getId())),
            'total' => array_sum(array_column($tasks, 'count')),
            'tasks' => $tasks,
        ];
    }

    protected static function editorialTasks(ToolContext $ctx, int $limit): array
    {
        $context = $ctx->context();
        $userId = $ctx->session->user->getId();
        $seesAll = $ctx->session->canAccessUnassigned($context->getId());
        $queued = fn (int ...$stageIds): Collector => Repo::submission()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterByStatus([Submission::STATUS_QUEUED])
            ->filterByStageIds($stageIds)
            ->orderBy(Collector::ORDERBY_LAST_ACTIVITY, Collector::ORDER_DIR_ASC);
        $reviewStages = [WORKFLOW_STAGE_ID_INTERNAL_REVIEW, WORKFLOW_STAGE_ID_EXTERNAL_REVIEW];
        $tasks = [];

        if ($seesAll) {
            $ids = self::accessible($ctx, $queued(WORKFLOW_STAGE_ID_SUBMISSION, WORKFLOW_STAGE_ID_EDITING, WORKFLOW_STAGE_ID_PRODUCTION, ...$reviewStages)->filterByisUnassigned(true), ToolRegistry::MANAGERS);
            $tasks['submissions_without_editor'] = self::submissions($ids, self::URGENT, $limit);
        }

        foreach ([
            'submissions_to_screen' => [WORKFLOW_STAGE_ID_SUBMISSION, ToolRegistry::DECIDERS],
            'copyediting_assigned' => [WORKFLOW_STAGE_ID_EDITING, ToolRegistry::EDITORS],
            'production_assigned' => [WORKFLOW_STAGE_ID_PRODUCTION, ToolRegistry::EDITORS],
        ] as $name => [$stageId, $roles]) {
            $tasks[$name] = self::submissions(self::accessible($ctx, $queued($stageId)->assignedTo([$userId], $roles), $roles), self::WAITING, $limit);
        }

        if ($ctx->session->hasAnyRole($context->getId(), ToolRegistry::DECIDERS)) {
            $collector = $queued(...$reviewStages);
            if (!$seesAll) {
                $collector->assignedTo([$userId], ToolRegistry::DECIDERS);
            }
            $tasks += self::reviewStageTasks(self::accessible($ctx, $collector, ToolRegistry::DECIDERS), $limit);
        }

        if ($seesAll && $context->getData(Context::SETTING_ENABLE_DOIS)) {
            $dois = DoiTools::listDois(self::with($ctx, [
                'status' => [DoiTools::STATUSES[Doi::STATUS_ERROR], DoiTools::STATUSES[Doi::STATUS_STALE]],
                'count' => $limit,
            ]), []);
            $tasks['doi_problems'] = [
                'priority' => self::PROBLEM,
                'count' => $dois['itemsMax'],
                'items' => array_map(fn ($item) => array_intersect_key($item, array_flip(['submissionId', 'title', 'publication', 'galleys'])), $dois['items']),
            ];
        }
        return $tasks;
    }

    /**
     * Tasks of the current review round of each submission.
     *
     * @param int[] $submissionIds
     */
    protected static function reviewStageTasks(array $submissionIds, int $limit): array
    {
        if (!$submissionIds) {
            return [];
        }
        $rounds = [];
        $rows = DB::table('review_rounds AS rr')
            ->join('submissions AS s', fn ($join) => $join->on('s.submission_id', '=', 'rr.submission_id')->on('s.stage_id', '=', 'rr.stage_id'))
            ->whereIn('rr.submission_id', $submissionIds)
            ->orderBy('rr.round')
            ->get(['rr.review_round_id', 'rr.submission_id', 'rr.status']);
        foreach ($rows as $row) {
            $rounds[(int) $row->submission_id] = $row; // The last round wins.
        }

        $openRounds = [];
        foreach ($submissionIds as $id) {
            if (!isset($rounds[$id])) {
                continue;
            }
            $status = (int) $rounds[$id]->status;
            // As OJS: reviews of a round that was already decided are not late.
            if (!in_array($status, [ReviewRound::REVIEW_ROUND_STATUS_RESUBMIT_FOR_REVIEW, ReviewRound::REVIEW_ROUND_STATUS_SENT_TO_EXTERNAL, ReviewRound::REVIEW_ROUND_STATUS_ACCEPTED, ReviewRound::REVIEW_ROUND_STATUS_DECLINED], true)) {
                $openRounds[] = (int) $rounds[$id]->review_round_id;
            }
        }

        $overdue = [];
        $toConfirm = [];
        $assignments = $openRounds ? Repo::reviewAssignment()->getCollector()->filterByReviewRoundIds($openRounds)->getMany() : [];
        foreach ($assignments as $assignment) {
            if (in_array((int) $assignment->getStatus(), [ReviewAssignment::REVIEW_ASSIGNMENT_STATUS_RECEIVED, ReviewAssignment::REVIEW_ASSIGNMENT_STATUS_VIEWED], true)) {
                $toConfirm[] = [$assignment->getDateCompleted(), $assignment];
            } elseif (self::isOverdue($assignment)) {
                $overdue[] = [self::dueDate($assignment), $assignment];
            }
        }
        $reviewer = fn (ReviewAssignment $a): ?string => Repo::user()->get((int) $a->getReviewerId(), true)?->getFullName();

        $withStatus = fn (int ...$statuses): array => array_values(array_filter($submissionIds, fn ($id) => isset($rounds[$id]) && in_array((int) $rounds[$id]->status, $statuses, true)));
        return [
            'overdue_reviews' => self::reviews($overdue, self::URGENT, $limit, fn ($a) => [
                'reviewer' => $reviewer($a),
                'late' => $a->getDateConfirmed() ? 'review' : 'response',
                'dateDue' => self::dueDate($a),
                'dateReminded' => $a->getDateReminded(),
            ]),
            'reviews_to_confirm' => self::reviews($toConfirm, self::WAITING, $limit, fn ($a) => [
                'reviewer' => $reviewer($a),
                'dateCompleted' => $a->getDateCompleted(),
            ]),
            'revisions_to_check' => self::submissions($withStatus(ReviewRound::REVIEW_ROUND_STATUS_REVISIONS_SUBMITTED, ReviewRound::REVIEW_ROUND_STATUS_RESUBMIT_FOR_REVIEW_SUBMITTED), self::WAITING, $limit),
            'decisions_to_take' => self::submissions($withStatus(ReviewRound::REVIEW_ROUND_STATUS_REVIEWS_COMPLETED, ReviewRound::REVIEW_ROUND_STATUS_RECOMMENDATIONS_COMPLETED), self::WAITING, $limit),
            'reviewers_to_invite' => self::submissions($withStatus(ReviewRound::REVIEW_ROUND_STATUS_PENDING_REVIEWERS), self::WAITING, $limit),
        ];
    }

    protected static function reviewerTasks(ToolContext $ctx, int $limit): array
    {
        $pending = [];
        $accepted = [];
        $assignments = Repo::reviewAssignment()->getCollector()
            ->filterByContextIds([$ctx->context()->getId()])
            ->filterByReviewerIds([$ctx->session->user->getId()])
            ->filterByActionRequiredByReviewer(true)
            ->getMany();
        foreach ($assignments as $assignment) {
            if ($assignment->getDateConfirmed()) {
                $accepted[] = [self::dueDate($assignment), $assignment];
            } else {
                $pending[] = [self::dueDate($assignment), $assignment];
            }
        }
        // Never the authors: the review may be anonymous.
        $describe = fn (ReviewAssignment $a) => ['dateDue' => self::dueDate($a), 'overdue' => self::isOverdue($a)];
        $priority = fn (array $rows) => array_filter($rows, fn ($row) => self::isOverdue($row[1])) ? self::URGENT : self::WAITING;
        return [
            'review_requests_to_answer' => self::reviews($pending, $priority($pending), $limit, $describe),
            'reviews_to_write' => self::reviews($accepted, $priority($accepted), $limit, $describe),
        ];
    }

    protected static function authorTasks(ToolContext $ctx, int $limit): array
    {
        $revisions = AuthorTools::listSubmissions(self::with($ctx, ['revisionsRequestedOnly' => true, 'status' => ['queued'], 'count' => $limit]), []);
        $drafts = Repo::submission()->getCollector()
            ->filterByContextIds([$ctx->context()->getId()])
            ->filterByStatus([Submission::STATUS_QUEUED])
            ->filterByIncomplete(true)
            ->assignedTo([$ctx->session->user->getId()], [Role::ROLE_ID_AUTHOR])
            ->orderBy(Collector::ORDERBY_LAST_ACTIVITY, Collector::ORDER_DIR_ASC)
            ->getIds()->map(intval(...))->values()->all();
        return [
            'revisions_to_upload' => [
                'priority' => self::URGENT,
                'count' => $revisions['itemsMax'],
                'items' => array_map(fn ($item) => array_intersect_key($item, array_flip(['submissionId', 'title', 'currentReviewRoundId', 'reviewRoundStatus', 'dateLastActivity'])), $revisions['items']),
            ],
            'drafts_to_finish' => self::submissions($drafts, self::WAITING, $limit),
        ];
    }

    protected static function discussions(ToolContext $ctx, int $limit): array
    {
        $list = DiscussionTools::listDiscussions(self::with($ctx, ['awaitingReply' => true, 'count' => $limit]), []);
        return [
            'priority' => self::WAITING,
            'count' => $list['itemsMax'],
            'items' => array_map(fn ($item) => array_intersect_key($item, array_flip(['submissionId', 'submissionTitle', 'discussionId', 'stage', 'subject', 'lastFrom', 'lastActivity'])), $list['items']),
        ];
    }

    /** The same call with the arguments of another tool. */
    protected static function with(ToolContext $ctx, array $args): ToolContext
    {
        return new ToolContext($ctx->session, $ctx->tool, ['journal' => $ctx->context()->getPath()] + $args, $ctx->plugin);
    }

    /**
     * IDs of the submissions whose current stage the account works on in one of the roles. Access
     * only has to be read for submissions the account is assigned to: managers reach the others.
     *
     * @return int[]
     */
    protected static function accessible(ToolContext $ctx, Collector $collector, array $roleIds): array
    {
        $ids = $collector->getIds()->map(intval(...))->values()->all();
        if (!$ids) {
            return [];
        }
        $context = $ctx->context();
        $seesAll = $ctx->session->canAccessUnassigned($context->getId());
        $assigned = array_flip(StageAssignment::withSubmissionIds($ids)->withUserId($ctx->session->user->getId())->pluck('submission_id')->map(intval(...))->all());
        return array_values(array_filter($ids, function (int $id) use ($ctx, $context, $seesAll, $assigned, $roleIds): bool {
            if (!isset($assigned[$id])) {
                return $seesAll;
            }
            $submission = Repo::submission()->get($id);
            return $submission && !empty($ctx->session->accessibleStages($context, $submission, $roleIds)[(int) $submission->getData('stageId')]);
        }));
    }

    /** @param int[] $ids */
    protected static function submissions(array $ids, string $priority, int $limit): array
    {
        $items = [];
        foreach (array_slice($ids, 0, $limit) as $id) {
            $submission = Repo::submission()->get($id);
            $items[] = self::item($submission) + [
                'stage' => Formatter::stageName((int) $submission->getData('stageId')),
                'dateSubmitted' => Formatter::date($submission->getData('dateSubmitted')),
                'dateLastActivity' => Formatter::date($submission->getData('dateLastActivity')),
            ];
        }
        return ['priority' => $priority, 'count' => count($ids), 'items' => $items];
    }

    /**
     * @param array<array{0: ?string, 1: ReviewAssignment}> $rows Date to sort by and assignment
     * @param callable(ReviewAssignment): array $describe
     */
    protected static function reviews(array $rows, string $priority, int $limit, callable $describe): array
    {
        usort($rows, fn ($a, $b) => strcmp((string) $a[0], (string) $b[0]));
        $items = [];
        foreach (array_slice($rows, 0, $limit) as [, $assignment]) {
            $items[] = self::item(Repo::submission()->get((int) $assignment->getSubmissionId()))
                + ['reviewAssignmentId' => $assignment->getId()]
                + array_filter($describe($assignment), fn ($v) => $v !== null);
        }
        return ['priority' => $priority, 'count' => count($rows), 'items' => $items];
    }

    protected static function item(Submission $submission): array
    {
        return [
            'submissionId' => $submission->getId(),
            'title' => Formatter::localized($submission->getCurrentPublication()?->getData('title'), $submission->getData('locale')),
        ];
    }

    /** When the reviewer has to act next: answer the request, or send the review. */
    protected static function dueDate(ReviewAssignment $assignment): ?string
    {
        return ($assignment->getDateConfirmed() ? $assignment->getDateDue() : $assignment->getDateResponseDue()) ?: null;
    }

    public static function isOverdue(ReviewAssignment $assignment): bool
    {
        $due = self::dueDate($assignment);
        return $due !== null && !$assignment->getDateCompleted() && !$assignment->getDeclined() && !$assignment->getCancelled()
            // The due day itself is still on time.
            && date('Y-m-d', strtotime($due)) < date('Y-m-d');
    }
}
