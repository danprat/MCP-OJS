<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/SubmissionTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SubmissionTools
 *
 * @brief Reading submissions: the lists of the editorial dashboard (the core's own views and
 *  filters), the metadata, the state of the workflow and the activity log.
 *
 *  Lists are filtered by the account's access before the count and the page are taken: section
 *  editors and assistants only ever see the submissions they are assigned to, as on the
 *  dashboard and in the REST API.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolDefinition;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use APP\submission\Collector;
use APP\submission\Submission;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\log\EmailLogEntry;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\log\SubmissionEmailLogEventType;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\DashboardView;
use PKP\submission\reviewRound\ReviewRoundDAO;

class SubmissionTools
{
    public const MAX_COUNT = 100;

    /** Size of a TEXT column in MySQL and MariaDB (message, body and addresses of the OJS logs), in bytes. */
    private const MAX_LOG_TEXT_BYTES = 65535;

    /** Dashboard views an editor has (reviewer views left out). */
    public const VIEWS = [
        DashboardView::TYPE_ASSIGNED, DashboardView::TYPE_ACTIVE, DashboardView::TYPE_NEEDS_EDITOR,
        DashboardView::TYPE_SUBMISSION, DashboardView::TYPE_NEEDS_REVIEWS, DashboardView::TYPE_AWAITING_REVIEWS,
        DashboardView::TYPE_REVIEWS_SUBMITTED, DashboardView::TYPE_REVIEWS_OVERDUE, DashboardView::TYPE_REVISIONS_REQUESTED,
        DashboardView::TYPE_REVISIONS_SUBMITTED, DashboardView::TYPE_INCOMPLETE_SUBMISSIONS, DashboardView::TYPE_REVIEW_EXTERNAL,
        DashboardView::TYPE_COPYEDITING, DashboardView::TYPE_PRODUCTION, DashboardView::TYPE_SCHEDULED,
        DashboardView::TYPE_PUBLISHED, DashboardView::TYPE_DECLINED,
    ];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        return [
            new ToolDefinition(
                'list_submissions',
                'List submissions',
                'Submissions of a journal visible to the account, paginated. "view" gives exactly the lists of the editorial dashboard (e.g. needs-editor, reviews-overdue, revisions-submitted); the other filters narrow it. Returns itemsMax (total after filters) and items.',
                'submissions',
                ['properties' => [
                    'view' => ['type' => 'string', 'enum' => self::VIEWS, 'description' => 'A list of the editorial dashboard.'],
                    'status' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(Formatter::STATUSES)], 'description' => 'Submission status.'],
                    'stage' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(Formatter::STAGES)], 'description' => 'Workflow stage.'],
                    'sectionIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'issueIds' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    'assignedToMe' => ['type' => 'boolean', 'description' => 'Only submissions the account is assigned to.'],
                    'search' => ['type' => 'string', 'description' => 'Words in title, authors, keywords or the submission ID.'],
                    'daysInactive' => ['type' => 'integer', 'description' => 'No activity for at least this many days.'],
                    'overdue' => ['type' => 'boolean', 'description' => 'With overdue reviews.'],
                    'orderBy' => ['type' => 'string', 'enum' => ['dateSubmitted', 'lastActivity', 'lastModified', 'title', 'datePublished', 'id'], 'description' => 'Default dateSubmitted.'],
                    'orderDirection' => ['type' => 'string', 'enum' => ['ASC', 'DESC'], 'description' => 'Default DESC.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_COUNT, 'description' => 'Default 20, at most 100.'],
                ]],
                ToolRegistry::EDITORS,
                self::listSubmissions(...),
            ),
            new ToolDefinition(
                'get_submission',
                'Submission metadata',
                'Editorial metadata of a submission: current version (title, abstract, keywords, authors, section, issue, license, DOI, galleys) and the list of its versions.',
                'submissions',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => ['type' => 'integer', 'description' => 'A specific version; default the current one.']], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::getSubmission(...),
            ),
            new ToolDefinition(
                'get_submission_workflow',
                'Workflow state',
                'Where a submission is in the workflow: stage, status, review rounds, decisions taken, participants of each stage, the stages the account works on, and the decisions the account may record now.',
                'submissions',
                ['properties' => ['submissionId' => $submissionId], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::getWorkflow(...),
            ),
            new ToolDefinition(
                'check_submission_requirements',
                'Check submission requirements',
                'Run the checks OJS makes when a submission is submitted (required metadata, languages, files, contributors), including those added by plugins such as requiredAuthorMetadata and requiredMultilingualMetadata, and list what is missing. Editors may be exempt from some plugin rules.',
                'submissions',
                ['properties' => ['submissionId' => $submissionId], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::checkRequirements(...),
            ),
            new ToolDefinition(
                'delete_draft_submission',
                'Delete draft submission',
                'Delete for good a submission the author never submitted, with its files. Refused once it was submitted: those are declined (record_decision).',
                'submissions',
                ['properties' => ['submissionId' => $submissionId], 'required' => ['submissionId']],
                ToolRegistry::MANAGERS,
                self::deleteDraft(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'update_submission_dates',
                'Change submission dates',
                'Correct the submission date (dateSubmitted) and/or last activity date (dateLastActivity) of a submission (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; time is kept when only a date is given; future dates are refused). Automatically aligns matching Activity Log and Email Log entries unless syncLogs=false. Keeps OJS event_log clean by default (pass logEvent=true to also record a "dates changed" entry; MCP Audit Log always records every call). Manager-only.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'dateSubmitted' => ['type' => 'string', 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; time is kept when only a date is given. Refused for unsubmitted drafts and future dates.'],
                    'dateLastActivity' => ['type' => 'string', 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; time is kept when only a date is given. Refused for future dates.'],
                    'syncLogs' => ['type' => 'boolean', 'description' => 'Automatically align matching Activity Log (event_log), Email Log (email_log), and review comment timestamps. Default true.'],
                    'logEvent' => ['type' => 'boolean', 'description' => 'Record a "dates changed" entry in the submission Activity Log (event_log). Default false for clean historical/back-issue migration; MCP Audit Log always records every call.'],
                ], 'required' => ['submissionId']],
                ToolRegistry::MANAGERS,
                self::updateDates(...),
                write: true,
            ),
            new ToolDefinition(
                'get_submission_history',
                'Activity log',
                'The activity log of a submission (assignments, decisions, files, emails sent), newest first, with logId on each entry. Pass includeEmails=true to also list sent email log entries (email_log).',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'includeEmails' => ['type' => 'boolean', 'description' => 'Also include sent email log entries (email_log) with logId and dateSent. Default false.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_COUNT],
                ], 'required' => ['submissionId']],
                ToolRegistry::DECIDERS,
                self::getHistory(...),
            ),
            new ToolDefinition(
                'update_event_log_date',
                'Change activity log date',
                'Correct the date (dateLogged) of an activity log entry (event_log) of a submission (logId from get_submission_history; YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; time is kept when only a date is given; future dates are refused). Recorded in MCP audit log only (does not append another activity log entry). Manager-only.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'logId' => ['type' => 'integer', 'description' => 'Activity log entry ID (from get_submission_history).'],
                    'dateLogged' => ['type' => 'string', 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; time is kept when only a date is given; future dates are refused.'],
                ], 'required' => ['submissionId', 'logId', 'dateLogged']],
                ToolRegistry::MANAGERS,
                self::updateEventLogDate(...),
                write: true,
            ),
            new ToolDefinition(
                'update_email_log_date',
                'Change email log date',
                'Correct the date (dateSent) of a sent email log entry (email_log) of a submission (logId from get_submission_history with includeEmails=true; YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; time is kept when only a date is given; future dates are refused). Recorded in MCP audit log only. Manager-only.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'logId' => ['type' => 'integer', 'description' => 'Email log entry ID (from get_submission_history with includeEmails=true).'],
                    'dateSent' => ['type' => 'string', 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; time is kept when only a date is given; future dates are refused.'],
                ], 'required' => ['submissionId', 'logId', 'dateSent']],
                ToolRegistry::MANAGERS,
                self::updateEmailLogDate(...),
                write: true,
            ),
            new ToolDefinition(
                'delete_event_log',
                'Delete activity log entry',
                'Delete for good one activity log entry (event_log) of a submission (logId from get_submission_history). Only the log entry goes: the decision, file or assignment it tells about stays. The log is the evidence of the editorial process, so delete only the entries the person named (tests, duplicates, mistakes). Recorded in MCP audit log only, without the text of the entry. Manager-only.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'logId' => ['type' => 'integer', 'description' => 'Activity log entry ID (from get_submission_history).'],
                ], 'required' => ['submissionId', 'logId']],
                ToolRegistry::MANAGERS,
                self::deleteEventLog(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'delete_email_log',
                'Delete email log entry',
                'Delete for good one sent email log entry (email_log) of a submission (logId from get_submission_history with includeEmails=true). It does not unsend the email. OJS shows authors their decision letters, and editors the decline message of a reviewer, from this log: deleting such an entry removes the letter from those pages (see warning in the result). Delete only the entries the person named. Recorded in MCP audit log only, without the text of the email. Manager-only.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'logId' => ['type' => 'integer', 'description' => 'Email log entry ID (from get_submission_history with includeEmails=true).'],
                ], 'required' => ['submissionId', 'logId']],
                ToolRegistry::MANAGERS,
                self::deleteEmailLog(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'create_event_log',
                'Create activity log entry',
                'Create an activity log entry (event_log) on a submission (for example, to record an offline editorial action or restore missing history during migration). Does not change the submission dateLastActivity. dateLogged defaults to now (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; future dates are refused). Recorded in MCP audit log only, without the text of the entry. Manager-only.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'message' => ['type' => 'string', 'description' => 'Literal activity log message (stored as already translated).'],
                    'dateLogged' => ['type' => 'string', 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; defaults to now. Future dates are refused.'],
                    'userId' => ['type' => 'integer', 'description' => 'User ID who initiated the event; defaults to the acting account.'],
                    'eventType' => ['type' => 'integer', 'minimum' => 0, 'description' => 'OJS event type code (e.g. PKPSubmissionEventLogEntry constant). Defaults to SUBMISSION_LOG_NOTE_POSTED (16777216 / 0x01000000).'],
                ], 'required' => ['submissionId', 'message']],
                ToolRegistry::MANAGERS,
                self::createEventLog(...),
                write: true,
            ),
            new ToolDefinition(
                'create_email_log',
                'Create email log entry',
                'Record a sent email log entry (email_log, plus email_log_users when recipientUserIds are given) on a submission. Does NOT send an actual email — only records a historical or offline message in the submission email log. OJS shows authors their decision letters, and editors the decline message of a reviewer, from this log when a matching eventType is used (see warning in the result). dateSent defaults to now (YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; future dates are refused). Recorded in MCP audit log only, without the email text or addresses. Manager-only.',
                'submissions',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'subject' => ['type' => 'string', 'description' => 'Email subject line (stored up to 255 characters).'],
                    'body' => ['type' => 'string', 'description' => 'Email body (plain text or HTML).'],
                    'recipients' => ['type' => 'string', 'description' => 'Formatted recipient list (e.g. "Author Name <author@example.org>" or email address).'],
                    'from' => ['type' => 'string', 'description' => 'Sender address (from_address); defaults to the sender user\'s formatted email, falling back to the journal contactEmail.'],
                    'cc' => ['type' => 'string', 'description' => 'Optional CC recipients (cc_recipients).'],
                    'bcc' => ['type' => 'string', 'description' => 'Optional BCC recipients (bcc_recipients).'],
                    'senderId' => ['type' => 'integer', 'description' => 'Sender user ID (sender_id); defaults to the acting account.'],
                    'recipientUserIds' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Optional recipient user IDs to link in email_log_users.'],
                    'dateSent' => ['type' => 'string', 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS; defaults to now. Future dates are refused.'],
                    'eventType' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Optional OJS SubmissionEmailLogEventType code (e.g. 0x30000001 for EDITOR_NOTIFY_AUTHOR).'],
                ], 'required' => ['submissionId', 'subject', 'body', 'recipients']],
                ToolRegistry::MANAGERS,
                self::createEmailLog(...),
                write: true,
            ),
        ];
    }

    public static function listSubmissions(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $session = $ctx->session;
        $userId = $session->user->getId();

        $view = $ctx->arg('view');
        if ($view !== null) {
            if (!in_array($view, self::VIEWS, true)) {
                throw ToolError::invalid('invalid_argument', '"view" must be one of: ' . implode(', ', self::VIEWS) . '.');
            }
            $views = Repo::submission()->getDashboardViews($context, $session->user, $session->rolesIn($context->getId()));
            $dashboardView = $views->get($view);
            if (!$dashboardView) {
                throw ToolError::denied('view_not_available', "The dashboard list \"{$view}\" is not available to the account in this journal.");
            }
            /** @var Collector $collector */
            $collector = $dashboardView->getCollector();
        } else {
            $collector = Repo::submission()->getCollector()->filterByContextIds([$context->getId()]);
        }

        // Access first, so that the count and the page only ever hold visible submissions.
        if (!$session->canAccessUnassigned($context->getId()) || $ctx->boolArg('assignedToMe')) {
            $collector->assignedTo([$userId]);
        }

        $statuses = [];
        foreach ((array) $ctx->arg('status', []) as $status) {
            $id = array_search($status, Formatter::STATUSES, true);
            if ($id === false) {
                throw ToolError::invalid('invalid_argument', 'Unknown status: ' . mb_substr((string) $status, 0, 32));
            }
            $statuses[] = $id;
        }
        if ($statuses) {
            $collector->filterByStatus($statuses);
        }
        $stages = [];
        foreach ((array) $ctx->arg('stage', []) as $stage) {
            $id = Formatter::stageId($stage);
            if ($id === null) {
                throw ToolError::invalid('invalid_argument', 'Unknown stage: ' . mb_substr((string) $stage, 0, 32));
            }
            $stages[] = $id;
        }
        if ($stages) {
            $collector->filterByStageIds($stages);
        }
        if ($sectionIds = $ctx->intList('sectionIds')) {
            $collector->filterBySectionIds($sectionIds);
        }
        if ($issueIds = $ctx->intList('issueIds')) {
            $collector->filterByIssueIds($issueIds);
        }
        if (($search = trim((string) $ctx->arg('search', ''))) !== '') {
            $collector->searchPhrase(mb_substr($search, 0, 200));
        }
        if ($days = $ctx->intArg('daysInactive')) {
            $collector->filterByDaysInactive(max(1, $days));
        }
        if ($ctx->boolArg('overdue')) {
            $collector->filterByOverdue(true);
        }

        $orderBy = match ((string) $ctx->arg('orderBy', 'dateSubmitted')) {
            'lastActivity' => Collector::ORDERBY_LAST_ACTIVITY,
            'lastModified' => Collector::ORDERBY_LAST_MODIFIED,
            'title' => Collector::ORDERBY_TITLE,
            'datePublished' => Collector::ORDERBY_DATE_PUBLISHED,
            'id' => Collector::ORDERBY_ID,
            default => Collector::ORDERBY_DATE_SUBMITTED,
        };
        $collector->orderBy($orderBy, strtoupper((string) $ctx->arg('orderDirection', 'DESC')) === 'ASC' ? Collector::ORDER_DIR_ASC : Collector::ORDER_DIR_DESC);

        $count = min(self::MAX_COUNT, max(1, $ctx->intArg('count', 20)));
        $offset = max(0, $ctx->intArg('offset', 0));
        $total = $collector->limit(null)->offset(null)->getCount();
        $submissions = $collector->limit($count)->offset($offset)->getMany();

        $sectionTitles = Formatter::sectionTitles($context);
        $items = [];
        foreach ($submissions as $submission) {
            $items[] = Formatter::submissionSummary($submission, $context, $sectionTitles);
        }
        return [
            'journal' => $context->getPath(),
            'itemsMax' => $total,
            'offset' => $offset,
            'count' => count($items),
            'items' => $items,
        ];
    }

    public static function getSubmission(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publicationId = $ctx->intArg('publicationId');
        $publication = $submission->getCurrentPublication();
        $versions = [];
        foreach ($submission->getData('publications') ?? [] as $version) {
            if ($publicationId && $version->getId() === $publicationId) {
                $publication = $version;
            }
            $versions[] = [
                'publicationId' => $version->getId(),
                'version' => $version->getData('version'),
                'status' => Formatter::statusName((int) $version->getData('status')),
                'datePublished' => $version->getData('datePublished'),
                'current' => $version->getId() === (int) $submission->getData('currentPublicationId'),
            ];
        }
        if ($publicationId && $publication->getId() !== $publicationId) {
            throw ToolError::notFound('Publication');
        }

        return [
            'submissionId' => $submission->getId(),
            'journal' => $context->getPath(),
            'stage' => Formatter::stageName((int) $submission->getData('stageId')),
            'status' => Formatter::statusName((int) $submission->getData('status')),
            'locale' => $submission->getData('locale'),
            'dateSubmitted' => $submission->getData('dateSubmitted'),
            'dateLastActivity' => $submission->getData('dateLastActivity'),
            'commentsForTheEditor' => $submission->getData('commentsForTheEditors') ?: null,
            'workflowUrl' => Formatter::workflowUrl($context, $submission),
            'publication' => Formatter::publication($publication, Formatter::sectionTitles($context)),
            'versions' => $versions,
        ];
    }

    public static function getWorkflow(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();

        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        $rounds = [];
        foreach ($reviewRoundDao->getBySubmissionId($submission->getId())->toArray() as $round) {
            $rounds[] = [
                'reviewRoundId' => $round->getId(),
                'stage' => Formatter::stageName((int) $round->getStageId()),
                'round' => (int) $round->getRound(),
                'statusId' => (int) $round->getStatus(),
                'status' => __($round->getStatusKey()),
            ];
        }

        $decisions = [];
        foreach (Repo::decision()->getCollector()->filterBySubmissionIds([$submission->getId()])->getMany() as $decision) {
            $type = $decision->getDecisionType();
            $editor = Repo::user()->get((int) $decision->getData('editorId'), true);
            $decisions[] = [
                'decisionId' => $decision->getId(),
                'decision' => WorkflowTools::decisionName((int) $decision->getData('decision')),
                'label' => $type?->getLabel(),
                'stage' => Formatter::stageName((int) $decision->getData('stageId')),
                'round' => $decision->getData('round'),
                'reviewRoundId' => $decision->getData('reviewRoundId'),
                'editor' => $editor?->getFullName(),
                'dateDecided' => $decision->getData('dateDecided'),
            ];
        }

        $participants = [];
        foreach (StageAssignment::with(['userGroup.userGroupStages'])->withSubmissionIds([$submission->getId()])->get() as $assignment) {
            $user = Repo::user()->get((int) $assignment->userId, true);
            $group = $assignment->userGroup;
            $participants[] = [
                'stageAssignmentId' => $assignment->id,
                'userId' => (int) $assignment->userId,
                'fullName' => $user?->getFullName(),
                'email' => $user?->getEmail(),
                'userGroupId' => (int) $assignment->userGroupId,
                'userGroup' => $group?->getLocalizedData('name'),
                'role' => $group ? Roles::name((int) $group->roleId) : null,
                'stages' => $group ? array_values(array_map(fn ($s) => Formatter::stageName((int) $s->stageId), $group->userGroupStages->all())) : [],
                'recommendOnly' => (bool) $assignment->recommendOnly,
                'canChangeMetadata' => (bool) $assignment->canChangeMetadata,
            ];
        }

        $accessible = [];
        foreach ($ctx->session->accessibleStages($context, $submission) as $stageId => $roleIds) {
            $accessible[Formatter::stageName((int) $stageId)] = Roles::names($roleIds);
        }

        $currentRound = in_array((int) $submission->getData('stageId'), [WORKFLOW_STAGE_ID_INTERNAL_REVIEW, WORKFLOW_STAGE_ID_EXTERNAL_REVIEW], true)
            ? $reviewRoundDao->getLastReviewRoundBySubmissionId($submission->getId(), (int) $submission->getData('stageId'))
            : null;

        return [
            'submissionId' => $submission->getId(),
            'stageId' => (int) $submission->getData('stageId'),
            'stage' => Formatter::stageName((int) $submission->getData('stageId')),
            'status' => Formatter::statusName((int) $submission->getData('status')),
            'currentReviewRoundId' => $currentRound?->getId(),
            'dateSubmitted' => $submission->getData('dateSubmitted'),
            'dateLastActivity' => $submission->getData('dateLastActivity'),
            'accountStages' => $accessible,
            'availableDecisions' => WorkflowTools::availableDecisions($ctx, $submission),
            'reviewRounds' => $rounds,
            'decisions' => $decisions,
            'participants' => $participants,
            'workflowUrl' => Formatter::workflowUrl($context, $submission),
        ];
    }

    public static function checkRequirements(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        // validateSubmit() refuses a submission that was already submitted before checking it:
        // check a copy that looks unsubmitted (nothing is saved).
        $copy = clone $submission;
        $copy->setData('submissionProgress', 'review');
        $errors = Repo::submission()->validateSubmit($copy, $ctx->context());
        $messages = [];
        array_walk_recursive($errors, function ($message, $key) use (&$messages) {
            $messages[] = is_string($message) ? strip_tags($message) : json_encode($message);
        });
        return ['submissionId' => $submission->getId(), 'complete' => !$errors, 'problems' => $errors, 'messages' => array_values(array_unique($messages))];
    }

    public static function deleteDraft(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        if (!$submission->getData('submissionProgress')) {
            throw ToolError::denied('already_submitted', 'This submission was submitted: it is not deleted through MCP. Use record_decision to decline it.');
        }
        $publication = $submission->getCurrentPublication();
        $plan = [
            'submissionId' => $submission->getId(),
            'title' => Formatter::multilingual($publication?->getData('title')),
            'authors' => $publication?->getShortAuthorString(),
            'files' => Repo::submissionFile()->getCollector()->filterBySubmissionIds([$submission->getId()])->getCount(),
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Delete draft {$submission->getId()} and its files for good.", $plan);
        }
        Repo::submission()->delete($submission);
        return ['applied' => true, 'deleted' => $plan];
    }

    public static function updateDates(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $hasSubmitted = array_key_exists('dateSubmitted', $args) && $args['dateSubmitted'] !== null;
        $hasActivity = array_key_exists('dateLastActivity', $args) && $args['dateLastActivity'] !== null;
        if (!$hasSubmitted && !$hasActivity) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one date to change (dateSubmitted or dateLastActivity).');
        }

        $changes = [];
        $dbUpdate = [];
        if ($hasSubmitted) {
            if ($submission->getData('submissionProgress') || !$submission->getData('dateSubmitted')) {
                throw ToolError::invalid('not_submitted', 'The submission has not been submitted yet.');
            }
            $before = $submission->getData('dateSubmitted');
            $after = DateHelper::normalize($args['dateSubmitted'], 'dateSubmitted', $before, allowFuture: false);
            $changes['dateSubmitted'] = ['before' => $before, 'after' => $after];
            $dbUpdate['date_submitted'] = $after;
        }
        if ($hasActivity) {
            $before = $submission->getData('dateLastActivity');
            $after = DateHelper::normalize($args['dateLastActivity'], 'dateLastActivity', $before, allowFuture: false);
            $changes['dateLastActivity'] = ['before' => $before, 'after' => $after];
            $dbUpdate['date_last_activity'] = $after;
        }

        $syncLogs = $ctx->boolArg('syncLogs', true);
        $logEvent = $ctx->boolArg('logEvent', false);
        $syncPlan = ($syncLogs && $hasSubmitted)
            ? DateHelper::planSubmissionSync($submission->getId(), $dbUpdate['date_submitted'])
            : DateHelper::emptySyncPlan();
        $syncedSummary = DateHelper::syncSummary($syncPlan);

        $plan = [
            'submissionId' => $submission->getId(),
            'changes' => $changes,
            'syncLogs' => $syncLogs,
            'logEvent' => $logEvent,
            'synced' => $syncedSummary,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change ' . implode(', ', array_keys($changes)) . " of submission {$submission->getId()}.", $plan);
        }

        // Update directly: Repo::submission()->edit() unconditionally stamps date_last_activity with now().
        DB::table('submissions')
            ->where('submission_id', $submission->getId())
            ->update($dbUpdate + ['last_modified' => Core::getCurrentDate()]);

        $synced = $syncLogs ? DateHelper::applySync($submission->getId(), $syncPlan) : $syncedSummary;
        if ($logEvent) {
            DateHelper::logChange(
                $ctx,
                $submission->getId(),
                PKPSubmissionEventLogEntry::SUBMISSION_LOG_METADATA_UPDATE,
                'Submission dates changed: ' . DateHelper::formatChanges($changes) . '.',
            );
        }

        $updated = Repo::submission()->get($submission->getId());
        return [
            'applied' => true,
            'submissionId' => $submission->getId(),
            'dateSubmitted' => $updated->getData('dateSubmitted'),
            'dateLastActivity' => $updated->getData('dateLastActivity'),
            'changes' => $changes,
            'synced' => $synced,
        ];
    }

    public static function getHistory(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $count = min(self::MAX_COUNT, max(1, $ctx->intArg('count', 50)));
        $offset = max(0, $ctx->intArg('offset', 0));
        $collector = Repo::eventLog()->getCollector()->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION, [$submission->getId()]);
        $total = $collector->getCount();
        $users = [];
        $items = [];
        foreach ($collector->limit($count)->offset($offset)->getMany() as $entry) {
            $userId = $entry->getUserId();
            if ($userId && !array_key_exists($userId, $users)) {
                $users[$userId] = Repo::user()->get($userId, true)?->getFullName();
            }
            $items[] = [
                'logId' => (int) $entry->getId(),
                'date' => $entry->getDateLogged(),
                'user' => $userId ? $users[$userId] : null,
                'eventType' => $entry->getEventType(),
                'message' => strip_tags((string) $entry->getTranslatedMessage()),
            ];
        }
        $result = ['submissionId' => $submission->getId(), 'itemsMax' => $total, 'items' => $items];
        if ($ctx->boolArg('includeEmails')) {
            $emailQuery = DB::table('email_log')
                ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
                ->where('assoc_id', $submission->getId());
            $emailTotal = (clone $emailQuery)->count();
            $emailRows = $emailQuery
                ->orderByDesc('date_sent')
                ->orderByDesc('log_id')
                ->offset($offset)
                ->limit($count)
                ->get();
            $emailLogs = [];
            foreach ($emailRows as $row) {
                $senderId = $row->sender_id !== null ? (int) $row->sender_id : null;
                if ($senderId && !array_key_exists($senderId, $users)) {
                    $users[$senderId] = Repo::user()->get($senderId, true)?->getFullName();
                }
                $emailLogs[] = [
                    'logId' => (int) $row->log_id,
                    'dateSent' => $row->date_sent,
                    'sender' => $senderId ? $users[$senderId] : null,
                    'from' => $row->from_address ?: null,
                    'recipients' => $row->recipients ?: null,
                    'subject' => $row->subject ?: null,
                    'eventType' => $row->event_type !== null ? (int) $row->event_type : null,
                ];
            }
            $result['emailLogsMax'] = $emailTotal;
            $result['emailLogs'] = $emailLogs;
        }
        return $result;
    }

    public static function updateEventLogDate(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $logId = $ctx->requireInt('logId');
        $row = DB::table('event_log')
            ->where('log_id', $logId)
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submission->getId())
            ->first();
        if (!$row) {
            throw ToolError::notFound('Activity log entry');
        }

        $before = $row->date_logged;
        $after = DateHelper::normalize($ctx->requireString('dateLogged'), 'dateLogged', $before, allowFuture: false);
        $entry = Repo::eventLog()->get($logId);
        $message = strip_tags((string) ($entry?->getTranslatedMessage() ?? $row->message ?? ''));
        $changes = ['dateLogged' => ['before' => $before, 'after' => $after]];
        $plan = [
            'submissionId' => $submission->getId(),
            'logId' => $logId,
            'eventType' => $row->event_type !== null ? (int) $row->event_type : null,
            'message' => $message,
            'changes' => $changes,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change the date of activity log entry #{$logId} on submission {$submission->getId()}.", $plan);
        }

        DB::table('event_log')
            ->where('log_id', $logId)
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submission->getId())
            ->update(['date_logged' => $after]);

        return ['applied' => true] + $plan + ['dateLogged' => $after];
    }

    public static function updateEmailLogDate(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $logId = $ctx->requireInt('logId');
        $row = DB::table('email_log')
            ->where('log_id', $logId)
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submission->getId())
            ->first();
        if (!$row) {
            throw ToolError::notFound('Email log entry');
        }

        $before = $row->date_sent;
        $after = DateHelper::normalize($ctx->requireString('dateSent'), 'dateSent', $before, allowFuture: false);
        $changes = ['dateSent' => ['before' => $before, 'after' => $after]];
        $plan = [
            'submissionId' => $submission->getId(),
            'logId' => $logId,
            'subject' => $row->subject ?: null,
            'recipients' => $row->recipients ?: null,
            'changes' => $changes,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change the date of email log entry #{$logId} on submission {$submission->getId()}.", $plan);
        }

        DB::table('email_log')
            ->where('log_id', $logId)
            ->where('assoc_type', Application::ASSOC_TYPE_SUBMISSION)
            ->where('assoc_id', $submission->getId())
            ->update(['date_sent' => $after]);

        return ['applied' => true] + $plan + ['dateSent' => $after];
    }

    public static function deleteEventLog(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $logId = $ctx->requireInt('logId');
        $entry = Repo::eventLog()->get($logId);
        if (!$entry || (int) $entry->getAssocType() !== Application::ASSOC_TYPE_SUBMISSION || (int) $entry->getAssocId() !== $submission->getId()) {
            throw ToolError::notFound('Activity log entry');
        }

        $userId = $entry->getUserId();
        $plan = [
            'submissionId' => $submission->getId(),
            'logId' => $logId,
            'dateLogged' => $entry->getDateLogged(),
            'user' => $userId ? Repo::user()->get($userId, true)?->getFullName() : null,
            'eventType' => $entry->getEventType(),
            'message' => strip_tags((string) $entry->getTranslatedMessage()),
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Delete for good activity log entry #{$logId} of submission {$submission->getId()}. This cannot be undone.", $plan);
        }

        Repo::eventLog()->delete($entry);

        return ['applied' => true, 'deleted' => true] + $plan;
    }

    public static function deleteEmailLog(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $logId = $ctx->requireInt('logId');
        $entry = EmailLogEntry::withAssocType(Application::ASSOC_TYPE_SUBMISSION)
            ->withAssocId($submission->getId())
            ->find($logId);
        if (!$entry) {
            throw ToolError::notFound('Email log entry');
        }

        $eventType = $entry->eventType !== null ? (int) $entry->eventType : null;
        $plan = [
            'submissionId' => $submission->getId(),
            'logId' => $logId,
            'dateSent' => $entry->dateSent,
            'subject' => $entry->subject ?: null,
            'recipients' => $entry->recipients ?: null,
            'eventType' => $eventType,
        ];
        // The pages of OJS that read a letter from this log.
        if (in_array($eventType, [
            SubmissionEmailLogEventType::EDITOR_NOTIFY_AUTHOR->value,
            SubmissionEmailLogEventType::COPYEDIT_NOTIFY_AUTHOR->value,
            SubmissionEmailLogEventType::PROOFREAD_NOTIFY_AUTHOR->value,
        ], true)) {
            $plan['warning'] = 'This is a letter the author reads on their submission page; it disappears from there.';
        } elseif ($eventType === SubmissionEmailLogEventType::REVIEW_DECLINE->value) {
            $plan['warning'] = 'This is the message a reviewer declined with; it disappears from the review page.';
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Delete for good email log entry #{$logId} of submission {$submission->getId()}. This cannot be undone.", $plan);
        }

        // email_log_users goes with it (foreign key).
        $entry->delete();

        return ['applied' => true, 'deleted' => true] + $plan;
    }

    /** Refuse, already in the preview, a text the TEXT columns of the OJS log tables cannot hold. */
    private static function requireFitsTextColumn(string $name, string $value): void
    {
        $bytes = strlen($value);
        if ($bytes > self::MAX_LOG_TEXT_BYTES) {
            throw ToolError::invalid('invalid_argument', "\"{$name}\" is too long: {$bytes} bytes, at most " . self::MAX_LOG_TEXT_BYTES . '.');
        }
    }

    public static function createEventLog(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $message = trim($ctx->requireString('message'));
        self::requireFitsTextColumn('message', $message);
        $dateLogged = (array_key_exists('dateLogged', $args) && $args['dateLogged'] !== null)
            ? DateHelper::normalize($args['dateLogged'], 'dateLogged', allowFuture: false)
            : Core::getCurrentDate();

        $userId = $ctx->intArg('userId');
        if ($userId !== null) {
            $user = $userId > 0 ? Repo::user()->get($userId, true) : null;
            if (!$user) {
                throw ToolError::notFound('User');
            }
        } else {
            $user = $ctx->session->user;
            $userId = (int) $user->getId();
        }

        $eventType = $ctx->intArg('eventType', PKPSubmissionEventLogEntry::SUBMISSION_LOG_NOTE_POSTED);
        if ($eventType < 0) {
            throw ToolError::invalid('invalid_argument', '"eventType" must be a non-negative integer.');
        }

        $plan = [
            'submissionId' => $submission->getId(),
            'dateLogged' => $dateLogged,
            'userId' => $userId,
            'user' => $user->getFullName(),
            'eventType' => $eventType,
            'message' => $message,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Create activity log entry on submission {$submission->getId()}.", $plan);
        }

        $previousLastActivity = DB::table('submissions')
            ->where('submission_id', $submission->getId())
            ->value('date_last_activity');

        $logId = Repo::eventLog()->add(Repo::eventLog()->newDataObject([
            'assocType' => Application::ASSOC_TYPE_SUBMISSION,
            'assocId' => $submission->getId(),
            'eventType' => $eventType,
            'userId' => $userId,
            'message' => $message,
            'isTranslated' => true,
            'dateLogged' => $dateLogged,
        ]));

        // Repo::eventLog()->add() unconditionally stamps date_last_activity with now();
        // preserve the submission's prior timestamp so manual/historical log insertion never alters it.
        if ($previousLastActivity !== null) {
            DB::table('submissions')
                ->where('submission_id', $submission->getId())
                ->update(['date_last_activity' => $previousLastActivity]);
        }

        return [
            'applied' => true,
            'created' => true,
            'submissionId' => $submission->getId(),
            'logId' => $logId,
            'dateLogged' => $dateLogged,
            'userId' => $userId,
            'user' => $user->getFullName(),
            'eventType' => $eventType,
            'message' => $message,
        ];
    }

    public static function createEmailLog(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $subject = trim($ctx->requireString('subject'));
        $body = trim($ctx->requireString('body'));
        $recipients = trim($ctx->requireString('recipients'));
        self::requireFitsTextColumn('body', $body);
        self::requireFitsTextColumn('recipients', $recipients);

        $senderId = $ctx->intArg('senderId');
        if ($senderId !== null) {
            $sender = $senderId > 0 ? Repo::user()->get($senderId, true) : null;
            if (!$sender) {
                throw ToolError::notFound('User');
            }
        } else {
            $sender = $ctx->session->user;
            $senderId = (int) $sender->getId();
        }

        $from = null;
        if (array_key_exists('from', $args) && $args['from'] !== null) {
            if (!is_string($args['from'])) {
                throw ToolError::invalid('invalid_argument', '"from" must be a string.');
            }
            $trimmedFrom = trim($args['from']);
            if ($trimmedFrom !== '') {
                $from = $trimmedFrom;
            }
        }
        if ($from === null) {
            $senderEmail = trim((string) $sender->getEmail());
            $senderName = trim((string) $sender->getFullName());
            if ($senderEmail !== '') {
                $from = $senderName !== '' ? "{$senderName} <{$senderEmail}>" : $senderEmail;
                if (mb_strlen($from) > 255) {
                    $from = $senderEmail;
                }
            } else {
                $contactEmail = trim((string) $ctx->context()->getData('contactEmail'));
                $contactName = trim((string) $ctx->context()->getData('contactName'));
                if ($contactEmail !== '') {
                    $from = $contactName !== '' ? "{$contactName} <{$contactEmail}>" : $contactEmail;
                    if (mb_strlen($from) > 255) {
                        $from = $contactEmail;
                    }
                }
            }
        }
        if ($from !== null && mb_strlen($from) > 255) {
            throw ToolError::invalid('invalid_argument', '"from" must be at most 255 characters.');
        }

        $cc = null;
        if (array_key_exists('cc', $args) && $args['cc'] !== null) {
            if (!is_string($args['cc'])) {
                throw ToolError::invalid('invalid_argument', '"cc" must be a string.');
            }
            $trimmedCc = trim($args['cc']);
            $cc = $trimmedCc !== '' ? $trimmedCc : null;
            self::requireFitsTextColumn('cc', $trimmedCc);
        }

        $bcc = null;
        if (array_key_exists('bcc', $args) && $args['bcc'] !== null) {
            if (!is_string($args['bcc'])) {
                throw ToolError::invalid('invalid_argument', '"bcc" must be a string.');
            }
            $trimmedBcc = trim($args['bcc']);
            $bcc = $trimmedBcc !== '' ? $trimmedBcc : null;
            self::requireFitsTextColumn('bcc', $trimmedBcc);
        }

        $recipientUserIds = [];
        if (array_key_exists('recipientUserIds', $args) && $args['recipientUserIds'] !== null) {
            if (!is_array($args['recipientUserIds'])) {
                throw ToolError::invalid('invalid_argument', '"recipientUserIds" must be an array of user IDs.');
            }
            foreach ($args['recipientUserIds'] as $rawRecipientId) {
                if (!is_int($rawRecipientId) && !(is_string($rawRecipientId) && ctype_digit($rawRecipientId))) {
                    throw ToolError::invalid('invalid_argument', '"recipientUserIds" must contain integer user IDs.');
                }
                $rid = (int) $rawRecipientId;
                if ($rid <= 0 || !Repo::user()->get($rid, true)) {
                    throw ToolError::notFound('User');
                }
                $recipientUserIds[$rid] = $rid;
            }
            $recipientUserIds = array_values($recipientUserIds);
        }

        $dateSent = (array_key_exists('dateSent', $args) && $args['dateSent'] !== null)
            ? DateHelper::normalize($args['dateSent'], 'dateSent', allowFuture: false)
            : Core::getCurrentDate();

        $eventType = $ctx->intArg('eventType');
        if ($eventType !== null && $eventType < 0) {
            throw ToolError::invalid('invalid_argument', '"eventType" must be a non-negative integer.');
        }

        $plan = [
            'submissionId' => $submission->getId(),
            'dateSent' => $dateSent,
            'senderId' => $senderId,
            'sender' => $sender->getFullName(),
            'from' => $from,
            'recipients' => $recipients,
            'subject' => $subject,
            'body' => $body,
            'eventType' => $eventType,
            'recipientUserIds' => $recipientUserIds,
            'sendsEmail' => false,
        ];
        if ($cc !== null) {
            $plan['cc'] = $cc;
        }
        if ($bcc !== null) {
            $plan['bcc'] = $bcc;
        }
        // The pages of OJS that display a letter from this log.
        if (in_array($eventType, [
            SubmissionEmailLogEventType::EDITOR_NOTIFY_AUTHOR->value,
            SubmissionEmailLogEventType::COPYEDIT_NOTIFY_AUTHOR->value,
            SubmissionEmailLogEventType::PROOFREAD_NOTIFY_AUTHOR->value,
        ], true)) {
            $plan['warning'] = 'With this eventType, OJS shows this entry to the author as a letter on their submission page.';
        } elseif ($eventType === SubmissionEmailLogEventType::REVIEW_DECLINE->value) {
            $plan['warning'] = 'With this eventType, OJS shows this entry as a reviewer decline message on the review page.';
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Record an email log entry on submission {$submission->getId()} without sending an email.", $plan);
        }

        $entry = DB::transaction(function () use ($submission, $senderId, $dateSent, $eventType, $from, $recipients, $cc, $bcc, $subject, $body, $recipientUserIds) {
            $entry = new EmailLogEntry();
            $entry->assocType = Application::ASSOC_TYPE_SUBMISSION;
            $entry->assocId = $submission->getId();
            $entry->senderId = $senderId;
            $entry->dateSent = $dateSent;
            $entry->eventType = $eventType;
            $entry->fromAddress = $from ?? '';
            $entry->recipients = $recipients;
            $entry->ccRecipients = $cc;
            $entry->bccRecipients = $bcc;
            $entry->subject = $subject;
            $entry->body = $body;
            $entry->save();

            foreach ($recipientUserIds as $recipientUserId) {
                DB::table('email_log_users')->updateOrInsert([
                    'email_log_id' => (int) $entry->id,
                    'user_id' => $recipientUserId,
                ]);
            }
            return $entry;
        });

        $result = [
            'applied' => true,
            'created' => true,
            'submissionId' => $submission->getId(),
            'logId' => (int) $entry->id,
            'dateSent' => $dateSent,
            'senderId' => $senderId,
            'sender' => $sender->getFullName(),
            'from' => $from,
            'recipients' => $recipients,
            'subject' => $entry->subject,
            'eventType' => $eventType,
            'recipientUserIds' => $recipientUserIds,
        ];
        if ($cc !== null) {
            $result['cc'] = $cc;
        }
        if ($bcc !== null) {
            $result['bcc'] = $bcc;
        }
        if (isset($plan['warning'])) {
            $result['warning'] = $plan['warning'];
        }
        return $result;
    }
}
