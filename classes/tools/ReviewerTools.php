<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/ReviewerTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class ReviewerTools
 *
 * @brief Peer review from the reviewer's side (used via Login As or per-call actAs):
 *  list and inspect assignments, read assigned review files, accept or decline invitations,
 *  upload review attachments, and submit draft or final reviews (including review form answers).
 *  Strict blind-review rules are enforced: double-anonymous reviews never expose author identities.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\notification\NotificationManager;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolDefinition;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use APP\submission\Submission;
use Illuminate\Support\Facades\Mail;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\log\SubmissionEmailLogEventType;
use PKP\mail\mailables\ReviewCompleteNotifyEditors;
use PKP\mail\mailables\ReviewConfirm;
use PKP\mail\mailables\ReviewDecline;
use PKP\notification\Notification;
use PKP\notification\NotificationSubscriptionSettingsDAO;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\ReviewFilesDAO;
use PKP\submission\reviewRound\ReviewRound;
use PKP\submission\reviewRound\ReviewRoundDAO;
use PKP\submission\SubmissionComment;
use PKP\submission\SubmissionCommentDAO;
use PKP\submissionFile\SubmissionFile;
use PKP\user\User;

class ReviewerTools
{
    public const MAX_COUNT = 100;

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $assignmentId = ['type' => 'integer', 'description' => 'Review assignment ID (reviewer_list_assignments).'];
        return [
            new ToolDefinition(
                'reviewer_list_assignments',
                'List my review assignments',
                'List review assignments belonging to the active reviewer account in the journal, with status, deadlines, round, method, and anonymized submission details.',
                'reviewer',
                ['properties' => [
                    'status' => ['type' => 'string', 'enum' => ['pending', 'active', 'completed', 'declined', 'all'], 'description' => 'Default active.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_COUNT, 'description' => 'Default 20, at most 100.'],
                ]],
                ToolRegistry::REVIEWERS,
                self::listAssignments(...),
            ),
            new ToolDefinition(
                'reviewer_get_assignment',
                'Read review assignment',
                'Full details of one review assignment: title, abstract, keywords, review guidelines, review form questions/answers, comments saved so far, assigned review files, and uploaded attachments. Author identity is hidden unless review method is open.',
                'reviewer',
                ['properties' => ['reviewAssignmentId' => $assignmentId], 'required' => ['reviewAssignmentId']],
                ToolRegistry::REVIEWERS,
                self::getAssignment(...),
            ),
            new ToolDefinition(
                'reviewer_get_file',
                'Read assigned review file',
                'Extract text or download (base64) a review file assigned to this review assignment, or one of the reviewer\'s own attachments.',
                'reviewer',
                ['properties' => [
                    'reviewAssignmentId' => $assignmentId,
                    'fileId' => ['type' => 'integer'],
                    'format' => ['type' => 'string', 'enum' => ['text', 'file'], 'description' => 'Default text.'],
                ], 'required' => ['reviewAssignmentId', 'fileId']],
                ToolRegistry::REVIEWERS,
                self::getFile(...),
            ),
            new ToolDefinition(
                'reviewer_respond_request',
                'Accept or decline review',
                'Accept or decline a pending review invitation, optionally declaring competing interests or giving a decline reason. Updates the review round status and notifies assigned editors.',
                'reviewer',
                ['properties' => [
                    'reviewAssignmentId' => $assignmentId,
                    'decision' => ['type' => 'string', 'enum' => ['accept', 'decline']],
                    'competingInterests' => ['type' => 'string', 'description' => 'Optional competing interests declaration when accepting.'],
                    'declineReason' => ['type' => 'string', 'description' => 'Optional message when declining.'],
                    'sendEmail' => ['type' => 'boolean', 'description' => 'Default true.'],
                ], 'required' => ['reviewAssignmentId', 'decision']],
                ToolRegistry::REVIEWERS,
                self::respondRequest(...),
                write: true,
            ),
            new ToolDefinition(
                'reviewer_upload_attachment',
                'Upload review attachment',
                'Upload a file attached to this review assignment (base64), optionally marking whether the author may view it.',
                'reviewer',
                ['properties' => [
                    'reviewAssignmentId' => $assignmentId,
                    'fileName' => ['type' => 'string', 'description' => 'Name with extension, e.g. review-notes.pdf'],
                    'contentBase64' => ['type' => 'string'],
                    'viewable' => ['type' => 'boolean', 'description' => 'Allow the author to see this attachment. Default true.'],
                    'genreId' => ['type' => 'integer', 'description' => 'Optional file type (genreId).'],
                ], 'required' => ['reviewAssignmentId', 'fileName', 'contentBase64']],
                ToolRegistry::REVIEWERS,
                self::uploadAttachment(...),
                write: true,
            ),
            new ToolDefinition(
                'reviewer_submit_review',
                'Submit review',
                'Save a draft or submit a completed peer review: recommendation, comments for author and editor, confidential comments for editor only, review form responses, and competing interests.',
                'reviewer',
                ['properties' => [
                    'reviewAssignmentId' => $assignmentId,
                    'recommendation' => ['type' => 'string', 'enum' => array_values(ReviewTools::RECOMMENDATIONS), 'description' => 'Required unless saveDraft=true.'],
                    'commentsForAuthor' => ['type' => 'string', 'description' => 'Comments visible to both author and editor.'],
                    'commentsForEditor' => ['type' => 'string', 'description' => 'Confidential comments visible only to editors.'],
                    'reviewFormResponses' => ['type' => 'object', 'description' => 'Map of reviewFormElementId => answer (string, number, or array for checkboxes).', 'additionalProperties' => true],
                    'competingInterests' => ['type' => 'string'],
                    'saveDraft' => ['type' => 'boolean', 'description' => 'Save without completing the review. Default false.'],
                    'sendEmail' => ['type' => 'boolean', 'description' => 'Notify assigned editors on final submission. Default true.'],
                ], 'required' => ['reviewAssignmentId']],
                ToolRegistry::REVIEWERS,
                self::submitReview(...),
                write: true,
            ),
        ];
    }

    protected static function isDoubleAnonymous(ReviewAssignment $assignment): bool
    {
        return (int) $assignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_DOUBLEANONYMOUS;
    }

    /** @return array{0: ReviewAssignment, 1: Submission, 2: ReviewRound} */
    protected static function requireAssignment(ToolContext $ctx): array
    {
        $assignmentId = $ctx->requireInt('reviewAssignmentId');
        $assignment = Repo::reviewAssignment()->get($assignmentId);
        if (!$assignment || (int) $assignment->getReviewerId() !== $ctx->session->user->getId()) {
            throw ToolError::notFound('Review assignment');
        }
        $submission = Repo::submission()->get((int) $assignment->getSubmissionId());
        if (!$submission || (int) $submission->getData('contextId') !== $ctx->context()->getId()) {
            throw ToolError::notFound('Review assignment');
        }
        $ctx->submissionId = $submission->getId();
        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        $round = $reviewRoundDao->getById((int) $assignment->getReviewRoundId());
        if (!$round) {
            throw ToolError::notFound('Review round');
        }
        return [$assignment, $submission, $round];
    }

    /** @return SubmissionFile[] */
    protected static function assignedReviewFiles(ReviewAssignment $assignment, Submission $submission): array
    {
        /** @var ReviewFilesDAO $reviewFilesDao */
        $reviewFilesDao = DAORegistry::getDAO('ReviewFilesDAO');
        $fileStage = (int) $assignment->getStageId() === WORKFLOW_STAGE_ID_INTERNAL_REVIEW
            ? SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_FILE
            : SubmissionFile::SUBMISSION_FILE_REVIEW_FILE;
        $files = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByReviewRoundIds([(int) $assignment->getReviewRoundId()])
            ->filterByFileStages([$fileStage])
            ->getMany();
        $allowed = [];
        foreach ($files as $file) {
            if ($reviewFilesDao->check($assignment->getId(), $file->getId())) {
                $allowed[] = $file;
            }
        }
        return $allowed;
    }

    protected static function assignmentRow(ReviewAssignment $assignment, Submission $submission): array
    {
        $publication = $submission->getCurrentPublication();
        return array_filter([
            'reviewAssignmentId' => $assignment->getId(),
            'submissionId' => $submission->getId(),
            'title' => $publication ? Formatter::localized($publication->getData('title'), $submission->getData('locale')) : null,
            'round' => (int) $assignment->getRound(),
            'reviewRoundId' => (int) $assignment->getReviewRoundId(),
            'stage' => Formatter::stageName((int) $assignment->getStageId()),
            'method' => ReviewTools::methodName((int) $assignment->getReviewMethod()),
            'statusId' => (int) $assignment->getStatus(),
            'status' => __($assignment->getStatusKey()),
            'step' => (int) $assignment->getStep(),
            'dateAssigned' => $assignment->getDateAssigned(),
            'dateConfirmed' => $assignment->getDateConfirmed(),
            'dateResponseDue' => $assignment->getDateResponseDue(),
            'dateDue' => $assignment->getDateDue(),
            'dateCompleted' => $assignment->getDateCompleted(),
            'declined' => (bool) $assignment->getDeclined(),
            'cancelled' => (bool) $assignment->getCancelled(),
            'recommendation' => $assignment->getRecommendation() ? (ReviewTools::RECOMMENDATIONS[(int) $assignment->getRecommendation()] ?? (string) $assignment->getRecommendation()) : null,
        ], fn ($v) => $v !== null);
    }

    public static function listAssignments(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $status = (string) $ctx->arg('status', 'active');
        if (!in_array($status, ['pending', 'active', 'completed', 'declined', 'all'], true)) {
            throw ToolError::invalid('invalid_argument', '"status" must be pending, active, completed, declined, or all.');
        }

        $assignments = Repo::reviewAssignment()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterByReviewerIds([$ctx->session->user->getId()])
            ->getMany();

        $filtered = [];
        foreach ($assignments as $assignment) {
            $confirmed = (bool) $assignment->getDateConfirmed();
            $completed = (bool) $assignment->getDateCompleted();
            $closed = (bool) $assignment->getDeclined() || (bool) $assignment->getCancelled();
            $match = match ($status) {
                'pending' => !$confirmed && !$closed && !$completed,
                'active' => !$closed && !$completed,
                'completed' => $completed,
                'declined' => $closed,
                default => true,
            };
            if (!$match) {
                continue;
            }
            $submission = Repo::submission()->get((int) $assignment->getSubmissionId());
            if (!$submission || (int) $submission->getData('contextId') !== $context->getId()) {
                continue;
            }
            $filtered[] = self::assignmentRow($assignment, $submission);
        }

        $count = min(self::MAX_COUNT, max(1, $ctx->intArg('count', 20)));
        $offset = max(0, $ctx->intArg('offset', 0));
        $page = array_slice($filtered, $offset, $count);
        return [
            'journal' => $context->getPath(),
            'status' => $status,
            'itemsMax' => count($filtered),
            'offset' => $offset,
            'count' => count($page),
            'items' => $page,
        ];
    }

    public static function getAssignment(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        [$assignment, $submission] = self::requireAssignment($ctx);
        $publication = $submission->getCurrentPublication();
        $doubleAnon = self::isDoubleAnonymous($assignment);
        $isOpen = (int) $assignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN;

        $submissionInfo = array_filter([
            'submissionId' => $submission->getId(),
            'locale' => $submission->getData('locale'),
            'title' => $publication ? Formatter::multilingual($publication->getData('title')) : null,
            'subtitle' => $publication ? Formatter::multilingual($publication->getData('subtitle')) : null,
            'abstract' => $publication ? Formatter::multilingual($publication->getData('abstract')) : null,
            'keywords' => $publication ? Formatter::vocab($publication->getData('keywords')) : null,
            'section' => $publication ? (Formatter::sectionTitles($context)[$publication->getData('sectionId')] ?? null) : null,
            'authors' => $isOpen && $publication ? Formatter::authors($publication, false) : null,
        ], fn ($v) => $v !== null);

        $data = self::assignmentRow($assignment, $submission) + [
            'submission' => $submissionInfo,
            'competingInterests' => $assignment->getCompetingInterests() ?: null,
            'reviewGuidelines' => Formatter::localized($context->getData('reviewGuidelines'), $submission->getData('locale')),
            'competingInterestsGuidelines' => Formatter::localized($context->getData('competingInterests'), $submission->getData('locale')),
        ];

        /** @var SubmissionCommentDAO $commentDao */
        $commentDao = DAORegistry::getDAO('SubmissionCommentDAO');
        $comments = $commentDao->getReviewerCommentsByReviewerId($submission->getId(), $ctx->session->user->getId(), $assignment->getId());
        $data['comments'] = [];
        while ($comment = $comments->next()) {
            $data['comments'][] = [
                'commentId' => $comment->getId(),
                'forAuthorAndEditor' => (bool) $comment->getViewable(),
                'title' => $comment->getCommentTitle() ?: null,
                'comment' => $comment->getComments(),
                'date' => $comment->getDatePosted(),
            ];
        }

        if ($assignment->getReviewFormId()) {
            /** @var \PKP\reviewForm\ReviewFormDAO $reviewFormDao */
            $reviewFormDao = DAORegistry::getDAO('ReviewFormDAO');
            /** @var \PKP\reviewForm\ReviewFormElementDAO $elementDao */
            $elementDao = DAORegistry::getDAO('ReviewFormElementDAO');
            /** @var \PKP\reviewForm\ReviewFormResponseDAO $responseDao */
            $responseDao = DAORegistry::getDAO('ReviewFormResponseDAO');
            $form = $reviewFormDao->getById($assignment->getReviewFormId());
            $elements = [];
            foreach ($elementDao->getByReviewFormId($assignment->getReviewFormId())->toArray() as $element) {
                $response = $responseDao->getReviewFormResponse($assignment->getId(), $element->getId());
                $elements[] = [
                    'elementId' => $element->getId(),
                    'question' => strip_tags((string) $element->getLocalizedQuestion()),
                    'description' => strip_tags((string) $element->getLocalizedDescription()) ?: null,
                    'required' => (bool) $element->getRequired(),
                    'forAuthor' => (bool) $element->getIncluded(),
                    'elementType' => (int) $element->getElementType(),
                    'possibleResponses' => $element->getLocalizedPossibleResponses() ?: null,
                    'answer' => $response?->getValue(),
                ];
            }
            $data['reviewForm'] = [
                'reviewFormId' => (int) $assignment->getReviewFormId(),
                'title' => $form?->getLocalizedTitle(),
                'description' => strip_tags((string) ($form?->getLocalizedDescription() ?? '')) ?: null,
                'elements' => $elements,
            ];
        }

        $showFiles = $assignment->getDateConfirmed() && !$assignment->getDeclined() && !$assignment->getCancelled();
        $data['reviewFiles'] = $showFiles
            ? array_values(array_map(fn (SubmissionFile $f) => FileTools::fileSummary($f, $doubleAnon), self::assignedReviewFiles($assignment, $submission)))
            : [];

        $attachments = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByAssoc(Application::ASSOC_TYPE_REVIEW_ASSIGNMENT, [$assignment->getId()])
            ->getMany();
        $data['attachments'] = array_values(array_map(
            fn (SubmissionFile $f) => FileTools::fileSummary($f) + ['viewable' => (bool) $f->getData('viewable')],
            $attachments->all()
        ));
        return $data;
    }

    public static function getFile(ToolContext $ctx, array $args): array
    {
        [$assignment, $submission] = self::requireAssignment($ctx);
        $file = Repo::submissionFile()->get($ctx->requireInt('fileId'));
        if (!$file || (int) $file->getData('submissionId') !== $submission->getId()) {
            throw ToolError::notFound('File');
        }

        $isOwnAttachment = (int) $file->getData('fileStage') === SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT
            && (int) $file->getData('assocType') === Application::ASSOC_TYPE_REVIEW_ASSIGNMENT
            && (int) $file->getData('assocId') === $assignment->getId();

        /** @var ReviewFilesDAO $reviewFilesDao */
        $reviewFilesDao = DAORegistry::getDAO('ReviewFilesDAO');
        $isAssignedFile = $assignment->getDateConfirmed()
            && !$assignment->getDeclined()
            && !$assignment->getCancelled()
            && $reviewFilesDao->check($assignment->getId(), $file->getId());

        if (!$isOwnAttachment && !$isAssignedFile) {
            throw ToolError::notFound('File');
        }
        return FileTools::readContent($ctx, $submission, $file, (string) $ctx->arg('format', 'text'), self::isDoubleAnonymous($assignment) && !$isOwnAttachment);
    }

    public static function respondRequest(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        [$assignment, $submission, $round] = self::requireAssignment($ctx);
        $decision = (string) $ctx->arg('decision', '');
        if (!in_array($decision, ['accept', 'decline'], true)) {
            throw ToolError::invalid('invalid_argument', '"decision" must be "accept" or "decline".');
        }
        if ($assignment->getDeclined() || $assignment->getCancelled() || $assignment->getDateCompleted()) {
            throw ToolError::invalid('review_closed', 'This review assignment is already declined, cancelled, or completed.');
        }
        if ($decision === 'accept' && $assignment->getDateConfirmed()) {
            throw ToolError::invalid('already_confirmed', 'This review assignment has already been accepted.');
        }

        $competingInterests = $ctx->arg('competingInterests') !== null ? trim((string) $ctx->arg('competingInterests')) : null;
        $declineReason = $ctx->arg('declineReason') !== null ? trim((string) $ctx->arg('declineReason')) : null;
        $sendEmail = $ctx->boolArg('sendEmail', true);
        $plan = [
            'reviewAssignmentId' => $assignment->getId(),
            'submissionId' => $submission->getId(),
            'decision' => $decision,
            'competingInterests' => $competingInterests,
            'declineReason' => $declineReason,
            'sendEmail' => $sendEmail,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview(($decision === 'accept' ? 'Accept' : 'Decline') . " review assignment {$assignment->getId()} for submission {$submission->getId()}.", $plan);
        }

        $now = Core::getCurrentDate();
        $changes = ['dateConfirmed' => $now];
        if ($decision === 'accept') {
            $changes['declined'] = false;
            $changes['step'] = max((int) $assignment->getStep(), 3);
            if ($competingInterests !== null) {
                $changes['competingInterests'] = $competingInterests;
            }
        } else {
            $changes['declined'] = true;
            if ($declineReason !== null) {
                $changes['competingInterests'] = $assignment->getCompetingInterests();
            }
        }
        Repo::reviewAssignment()->edit($assignment, $changes);

        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        $reviewRoundDao->updateStatus($round);

        if ($decision === 'decline') {
            Notification::withAssoc(Application::ASSOC_TYPE_REVIEW_ASSIGNMENT, $assignment->getId())
                ->withUserId($ctx->session->user->getId())
                ->withType(Notification::NOTIFICATION_TYPE_REVIEW_ASSIGNMENT)
                ->delete();
        }

        Repo::eventLog()->add(Repo::eventLog()->newDataObject([
            'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
            'assocId' => $submission->getId(),
            'eventType' => $decision === 'accept'
                ? PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_ACCEPT
                : PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_DECLINE,
            'userId' => $ctx->session->user->getId(),
            'message' => $decision === 'accept' ? 'log.review.reviewerAccepted' : 'log.review.reviewerDeclined',
            'isTranslated' => false,
            'dateLogged' => $now,
            'reviewerName' => $ctx->session->user->getFullName(),
            'submissionId' => $submission->getId(),
            'round' => $assignment->getRound(),
        ]));

        $emailSent = false;
        if ($sendEmail) {
            $emailSent = self::notifyEditors(
                $decision === 'accept' ? ReviewConfirm::class : ReviewDecline::class,
                $decision === 'accept' ? SubmissionEmailLogEventType::REVIEW_CONFIRM : SubmissionEmailLogEventType::REVIEW_DECLINE,
                $submission,
                Repo::reviewAssignment()->get($assignment->getId()),
                $ctx,
                $declineReason
            );
        }

        $refreshed = Repo::reviewAssignment()->get($assignment->getId());
        return ['applied' => true, 'emailSent' => $emailSent] + self::assignmentRow($refreshed, $submission);
    }

    /** Whether a file name has a name of the person as a word, or the full name written together. */
    protected static function namesReviewer(string $fileName, User $user): bool
    {
        $words = fn (string $text): array => preg_split('/[^\p{L}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);
        $names = [];
        foreach ([$user->getGivenName(null), $user->getFamilyName(null)] as $values) {
            foreach ((array) $values as $value) {
                $names = array_merge($names, $words((string) $value));
            }
        }
        $names = array_filter(array_unique($names), fn ($name) => mb_strlen($name) >= 3);
        $file = $words(pathinfo($fileName, PATHINFO_FILENAME));
        $together = implode('', $words($user->getFullName(false)));
        return array_intersect($names, $file) || (mb_strlen($together) >= 6 && str_contains(implode('', $file), $together));
    }

    public static function uploadAttachment(ToolContext $ctx, array $args): array
    {
        [$assignment, $submission] = self::requireAssignment($ctx);
        if (!$assignment->getDateConfirmed() || $assignment->getDeclined() || $assignment->getCancelled() || $assignment->getDateCompleted()) {
            throw ToolError::invalid('review_not_active', 'Accept the review request before uploading attachments, and ensure it is not completed or closed.');
        }
        $fileName = FileTools::safeFileName($ctx->requireString('fileName'));
        $viewable = $ctx->boolArg('viewable', true);
        if ($viewable && (int) $assignment->getReviewMethod() !== ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN && self::namesReviewer($fileName, $ctx->session->user)) {
            throw ToolError::invalid('reviewer_name_in_file_name', 'The author would read the reviewer\'s name in the file name, and this review is anonymous. Give it another one, e.g. review-notes.' . pathinfo($fileName, PATHINFO_EXTENSION) . ', and check that the file itself (text, comments, properties) has no name either.');
        }
        $genreId = FileTools::genreId($ctx);
        $size = (int) floor(strlen((string) $ctx->arg('contentBase64')) * 3 / 4);
        $plan = [
            'reviewAssignmentId' => $assignment->getId(),
            'fileName' => $fileName,
            'approximateBytes' => $size,
            'viewable' => $viewable,
            'genreId' => $genreId,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Upload review attachment {$fileName} to review assignment {$assignment->getId()}.", $plan);
        }
        $params = array_filter([
            'fileStage' => SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT,
            'assocType' => Application::ASSOC_TYPE_REVIEW_ASSIGNMENT,
            'assocId' => $assignment->getId(),
            'genreId' => $genreId,
            'viewable' => $viewable ? 1 : 0,
        ], fn ($v) => $v !== null);
        $id = FileTools::store($ctx, $submission, (string) $ctx->arg('contentBase64'), $fileName, $params);
        $file = Repo::submissionFile()->get($id);
        return ['applied' => true, 'file' => FileTools::fileSummary($file) + ['viewable' => (bool) $file->getData('viewable')]];
    }

    public static function submitReview(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        [$assignment, $submission, $round] = self::requireAssignment($ctx);
        if (!$assignment->getDateConfirmed() || $assignment->getDeclined() || $assignment->getCancelled() || $assignment->getDateCompleted()) {
            throw ToolError::invalid('review_not_active', 'Accept the review request before submitting a review, and ensure it is not already completed or closed.');
        }

        $saveDraft = $ctx->boolArg('saveDraft', false);
        $sendEmail = $ctx->boolArg('sendEmail', true);
        $recName = $ctx->arg('recommendation');
        $recommendationId = null;
        if ($recName !== null && $recName !== '') {
            $found = array_search((string) $recName, ReviewTools::RECOMMENDATIONS, true);
            if ($found === false) {
                throw ToolError::invalid('invalid_argument', '"recommendation" must be one of: ' . implode(', ', ReviewTools::RECOMMENDATIONS) . '.');
            }
            $recommendationId = (int) $found;
        } elseif (!$saveDraft && !$assignment->getRecommendation()) {
            throw ToolError::invalid('missing_argument', '"recommendation" is required when submitting a final review.');
        }

        $commentsForAuthor = $ctx->arg('commentsForAuthor') !== null ? (string) $ctx->arg('commentsForAuthor') : null;
        $commentsForEditor = $ctx->arg('commentsForEditor') !== null ? (string) $ctx->arg('commentsForEditor') : null;
        $competingInterests = $ctx->arg('competingInterests') !== null ? trim((string) $ctx->arg('competingInterests')) : null;
        $formResponses = is_array($ctx->arg('reviewFormResponses')) ? $ctx->arg('reviewFormResponses') : [];

        if ($assignment->getReviewFormId() && !$saveDraft) {
            /** @var \PKP\reviewForm\ReviewFormElementDAO $elementDao */
            $elementDao = DAORegistry::getDAO('ReviewFormElementDAO');
            /** @var \PKP\reviewForm\ReviewFormResponseDAO $responseDao */
            $responseDao = DAORegistry::getDAO('ReviewFormResponseDAO');
            $missing = [];
            foreach ($elementDao->getByReviewFormId($assignment->getReviewFormId())->toArray() as $element) {
                if (!$element->getRequired()) {
                    continue;
                }
                $eid = (string) $element->getId();
                $incoming = array_key_exists($eid, $formResponses) ? $formResponses[$eid] : null;
                $existing = $responseDao->getReviewFormResponse($assignment->getId(), $element->getId())?->getValue();
                $val = array_key_exists($eid, $formResponses) ? $incoming : $existing;
                if ($val === null || $val === '' || $val === []) {
                    $missing[] = $element->getId();
                }
            }
            if ($missing) {
                throw ToolError::invalid('review_form_incomplete', 'Required review form elements missing answers: ' . implode(', ', $missing) . '.');
            }
        }

        $plan = [
            'reviewAssignmentId' => $assignment->getId(),
            'submissionId' => $submission->getId(),
            'recommendation' => $recommendationId ? ReviewTools::RECOMMENDATIONS[$recommendationId] : ($assignment->getRecommendation() ? (ReviewTools::RECOMMENDATIONS[(int) $assignment->getRecommendation()] ?? null) : null),
            'saveDraft' => $saveDraft,
            'hasCommentsForAuthor' => $commentsForAuthor !== null && trim($commentsForAuthor) !== '',
            'commentsForAuthorLength' => $commentsForAuthor !== null ? mb_strlen($commentsForAuthor) : 0,
            'hasCommentsForEditor' => $commentsForEditor !== null && trim($commentsForEditor) !== '',
            'commentsForEditorLength' => $commentsForEditor !== null ? mb_strlen($commentsForEditor) : 0,
            'reviewFormAnswersCount' => count($formResponses),
            'sendEmail' => !$saveDraft && $sendEmail,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview(($saveDraft ? 'Save draft review' : 'Submit final review') . " for submission {$submission->getId()} (assignment {$assignment->getId()}).", $plan);
        }

        $now = Core::getCurrentDate();
        if ($commentsForAuthor !== null) {
            self::saveComment($assignment, $submission, $ctx->session->user->getId(), $commentsForAuthor, true, $now);
        }
        if ($commentsForEditor !== null) {
            self::saveComment($assignment, $submission, $ctx->session->user->getId(), $commentsForEditor, false, $now);
        }

        if ($assignment->getReviewFormId() && $formResponses) {
            /** @var \PKP\reviewForm\ReviewFormElementDAO $elementDao */
            $elementDao = DAORegistry::getDAO('ReviewFormElementDAO');
            /** @var \PKP\reviewForm\ReviewFormResponseDAO $responseDao */
            $responseDao = DAORegistry::getDAO('ReviewFormResponseDAO');
            $validElements = [];
            foreach ($elementDao->getByReviewFormId($assignment->getReviewFormId())->toArray() as $el) {
                $validElements[$el->getId()] = $el;
            }
            foreach ($formResponses as $elementId => $value) {
                $eid = (int) $elementId;
                if (!isset($validElements[$eid])) {
                    continue;
                }
                $response = $responseDao->getReviewFormResponse($assignment->getId(), $eid);
                $isNew = !$response;
                if ($isNew) {
                    $response = $responseDao->newDataObject();
                    $response->setReviewId($assignment->getId());
                    $response->setReviewFormElementId($eid);
                }
                $response->setResponseType(is_array($value) ? 'object' : (is_int($value) ? 'int' : 'string'));
                $response->setValue($value);
                if ($isNew) {
                    $responseDao->insertObject($response);
                } else {
                    $responseDao->updateObject($response);
                }
            }
        }

        $changes = ['step' => $saveDraft ? 3 : 4];
        if ($recommendationId !== null) {
            $changes['recommendation'] = $recommendationId;
        }
        if ($competingInterests !== null) {
            $changes['competingInterests'] = $competingInterests;
        }
        if (!$saveDraft) {
            $changes['dateCompleted'] = $now;
            $changes['considered'] = ReviewAssignment::REVIEW_ASSIGNMENT_NEW;
        }
        Repo::reviewAssignment()->edit($assignment, $changes);

        $emailSent = false;
        if (!$saveDraft) {
            /** @var ReviewRoundDAO $reviewRoundDao */
            $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
            $reviewRoundDao->updateStatus($round);

            Notification::withAssoc(Application::ASSOC_TYPE_REVIEW_ASSIGNMENT, $assignment->getId())
                ->withUserId($ctx->session->user->getId())
                ->withType(Notification::NOTIFICATION_TYPE_REVIEW_ASSIGNMENT)
                ->delete();

            Repo::eventLog()->add(Repo::eventLog()->newDataObject([
                'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
                'assocId' => $submission->getId(),
                'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_REVIEW_READY,
                'userId' => $ctx->session->user->getId(),
                'message' => 'log.review.reviewReady',
                'isTranslated' => false,
                'dateLogged' => $now,
                'reviewerName' => $ctx->session->user->getFullName(),
                'submissionId' => $submission->getId(),
                'round' => $assignment->getRound(),
            ]));

            if ($sendEmail) {
                $emailSent = self::notifyReviewComplete($submission, Repo::reviewAssignment()->get($assignment->getId()), $ctx);
            }
        }

        $refreshed = Repo::reviewAssignment()->get($assignment->getId());
        return ['applied' => true, 'saveDraft' => $saveDraft, 'emailSent' => $emailSent] + self::assignmentRow($refreshed, $submission);
    }

    protected static function saveComment(ReviewAssignment $assignment, Submission $submission, int $userId, string $body, bool $viewable, string $now): void
    {
        /** @var SubmissionCommentDAO $commentDao */
        $commentDao = DAORegistry::getDAO('SubmissionCommentDAO');
        $existing = null;
        $comments = $commentDao->getReviewerCommentsByReviewerId($submission->getId(), $userId, $assignment->getId());
        while ($c = $comments->next()) {
            if ((bool) $c->getViewable() === $viewable) {
                $existing = $c;
                break;
            }
        }
        if ($existing) {
            $existing->setComments($body);
            $existing->setDateModified($now);
            $commentDao->updateObject($existing);
            return;
        }
        $comment = $commentDao->newDataObject();
        $comment->setCommentType(SubmissionComment::COMMENT_TYPE_PEER_REVIEW);
        $comment->setRoleId(Role::ROLE_ID_REVIEWER);
        $comment->setAssocId($assignment->getId());
        $comment->setSubmissionId($submission->getId());
        $comment->setAuthorId($userId);
        $comment->setComments($body);
        $comment->setCommentTitle('');
        $comment->setViewable($viewable);
        $comment->setDatePosted($now);
        $commentDao->insertObject($comment);
    }

    /** @return User[] The managers and section editors assigned to the submission. */
    protected static function assignedEditors(Submission $submission): array
    {
        $editorIds = StageAssignment::with(['userGroup'])
            ->withSubmissionIds([$submission->getId()])
            ->get()
            ->filter(fn ($a) => in_array((int) ($a->userGroup?->roleId ?? 0), [Role::ROLE_ID_MANAGER, Role::ROLE_ID_SUB_EDITOR], true))
            ->pluck('userId')
            ->unique()
            ->all();
        return array_values(array_filter(array_map(fn ($id) => Repo::user()->get((int) $id), $editorIds)));
    }

    /** Email the reviewer's answer to the assigned editors, as ReviewerAction::getResponseEmail(). */
    protected static function notifyEditors(string $mailableClass, SubmissionEmailLogEventType $eventType, Submission $submission, ReviewAssignment $assignment, ToolContext $ctx, ?string $customBody = null): bool
    {
        $recipients = self::assignedEditors($submission);
        if (!$recipients) {
            return false;
        }
        try {
            $context = $ctx->context();
            $reviewer = $ctx->session->user;
            $mailable = new $mailableClass($submission, $assignment, $context);
            $template = Repo::emailTemplate()->getByKey($context->getId(), $mailableClass::getEmailTemplateKey());
            $mailable->sender($reviewer)
                ->replyTo($reviewer->getEmail(), $reviewer->getFullName())
                ->recipients($recipients)
                ->subject($template->getLocalizedData('subject'))
                ->body($customBody ?: $template->getLocalizedData('body'));
            Mail::send($mailable);
            Repo::emailLogEntry()->logMailable($eventType, $mailable, $submission, $reviewer);
            return true;
        } catch (\Throwable $e) {
            error_log('mcpOjs: reviewer notification failed: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Tell the assigned editors that the review is in, as PKPReviewerReviewStep3Form: a
     * notification for each, and an email unless the editor turned those off.
     */
    protected static function notifyReviewComplete(Submission $submission, ReviewAssignment $assignment, ToolContext $ctx): bool
    {
        $context = $ctx->context();
        $sent = false;
        /** @var NotificationSubscriptionSettingsDAO $subscriptions */
        $subscriptions = DAORegistry::getDAO('NotificationSubscriptionSettingsDAO');
        foreach (self::assignedEditors($submission) as $editor) {
            try {
                $notification = (new NotificationManager())->createNotification(
                    $editor->getId(),
                    Notification::NOTIFICATION_TYPE_REVIEWER_COMMENT,
                    $context->getId(),
                    PKPApplication::ASSOC_TYPE_REVIEW_ASSIGNMENT,
                    $assignment->getId()
                );
                $blocked = $subscriptions->getNotificationSubscriptionSettings(NotificationSubscriptionSettingsDAO::BLOCKED_EMAIL_NOTIFICATION_KEY, $editor->getId(), $context->getId());
                if (!$notification || in_array(Notification::NOTIFICATION_TYPE_REVIEWER_COMMENT, $blocked)) {
                    continue;
                }
                $template = Repo::emailTemplate()->getByKey($context->getId(), ReviewCompleteNotifyEditors::getEmailTemplateKey());
                $mailable = (new ReviewCompleteNotifyEditors($context, $submission, $assignment))
                    ->from($context->getData('contactEmail'), $context->getData('contactName'))
                    ->recipients([$editor])
                    ->subject($template->getLocalizedData('subject'))
                    ->body($template->getLocalizedData('body'))
                    ->allowUnsubscribe($notification);
                Mail::send($mailable);
                Repo::emailLogEntry()->logMailable(SubmissionEmailLogEventType::REVIEW_COMPLETE, $mailable, $submission, $editor);
                $sent = true;
            } catch (\Throwable $e) {
                error_log('mcpOjs: reviewer notification failed: ' . $e->getMessage());
            }
        }
        return $sent;
    }
}
