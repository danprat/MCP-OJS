<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/AuthorTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AuthorTools
 *
 * @brief Author workflow (used via Login As or per-call actAs): listing and reading own
 *  submissions, creating and submitting new manuscripts, uploading revisions (updating the review
 *  round status to Revisions Submitted and updating editor notifications), reading author-safe
 *  files, and editing unpublished metadata when OJS allows it.
 *
 *  Strict blind-review rules are enforced: authors never see confidential editor-only comments,
 *  excluded review form elements, non-viewable attachments, or non-open reviewer identities.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\author\Author;
use APP\core\Application;
use APP\facades\Repo;
use APP\notification\NotificationManager;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolDefinition;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use APP\submission\Collector;
use APP\submission\Submission;
use PKP\core\Core;
use PKP\core\PKPApplication;
use PKP\db\DAORegistry;
use PKP\facades\Locale;
use PKP\log\event\PKPSubmissionEventLogEntry;
use PKP\notification\Notification;
use PKP\observers\events\MetadataChanged;
use PKP\security\authorization\SubmissionFileAccessPolicy;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\submission\reviewAssignment\ReviewAssignment;
use PKP\submission\reviewRound\ReviewRound;
use PKP\submission\reviewRound\ReviewRoundDAO;
use PKP\submission\SubmissionCommentDAO;
use PKP\submissionFile\SubmissionFile;
use PKP\user\User;
use PKP\userGroup\UserGroup;

class AuthorTools
{
    public const MAX_COUNT = 100;

    public const AUTHOR_TEXT_FIELDS = ['title', 'subtitle', 'prefix', 'abstract', 'coverage', 'type', 'source', 'rights', 'dataAvailability'];

    public const REVISION_ALLOWED_STATUSES = [
        ReviewRound::REVIEW_ROUND_STATUS_REVISIONS_REQUESTED,
        ReviewRound::REVIEW_ROUND_STATUS_RESUBMIT_FOR_REVIEW,
        ReviewRound::REVIEW_ROUND_STATUS_REVISIONS_SUBMITTED,
    ];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        $multilingual = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'locale => text (HTML where OJS allows it), e.g. {"en": "..."}.'];
        $vocab = ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']], 'description' => 'locale => list of terms.'];
        $metadataProps = [];
        foreach (self::AUTHOR_TEXT_FIELDS as $field) {
            $metadataProps[$field] = $multilingual;
        }
        foreach (PublicationTools::VOCAB_FIELDS as $field) {
            $metadataProps[$field] = $vocab;
        }
        $metadataProps['citationsRaw'] = ['type' => 'string'];

        return [
            new ToolDefinition(
                'author_list_submissions',
                'List my submissions',
                'List submissions where the active user is assigned as Author, including review round status and whether revisions are requested.',
                'author',
                ['properties' => [
                    'status' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(Formatter::STATUSES)]],
                    'stage' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => array_values(Formatter::STAGES)]],
                    'revisionsRequestedOnly' => ['type' => 'boolean', 'description' => 'Only submissions currently awaiting author revisions.'],
                    'includeIncomplete' => ['type' => 'boolean', 'description' => 'Include unsubmitted drafts. Default true.'],
                    'offset' => ['type' => 'integer', 'minimum' => 0],
                    'count' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_COUNT],
                ]],
                ToolRegistry::AUTHORS,
                self::listSubmissions(...),
            ),
            new ToolDefinition(
                'author_get_submission',
                'Read my submission',
                'Details of one of the author\'s submissions: metadata, versions, review rounds with author-visible comments/form answers/attachments only (reviewer identities anonymized unless open review), and accessible files.',
                'author',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'publicationId' => ['type' => 'integer'],
                ], 'required' => ['submissionId']],
                ToolRegistry::AUTHORS,
                self::getSubmission(...),
            ),
            new ToolDefinition(
                'author_create_submission',
                'Create submission',
                'Create a new submission as the active author (optionally attaching manuscript files and contributors) and either submit it immediately or save it as an incomplete draft.',
                'author',
                ['properties' => [
                    'sectionId' => ['type' => 'integer', 'description' => 'Active section ID of the journal.'],
                    'title' => $multilingual,
                    'subtitle' => $multilingual,
                    'abstract' => $multilingual,
                    'keywords' => $vocab,
                    'locale' => ['type' => 'string', 'description' => 'Language the manuscript is written in, one of submissionLocales in get_journal; default defaultSubmissionLocale.'],
                    'commentsForTheEditors' => ['type' => 'string'],
                    'contributors' => [
                        'type' => 'array',
                        'description' => 'Optional list of contributors; defaults to the active author user as primary contact.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'givenName' => $multilingual,
                                'familyName' => $multilingual,
                                'email' => ['type' => 'string'],
                                'country' => ['type' => 'string', 'description' => 'Two-letter code (ISO 3166-1), e.g. ID. Leave out if not known.'],
                                'affiliations' => ['type' => 'array', 'items' => $multilingual, 'description' => 'Institutions, one item each, e.g. [{"en": "Universitas Gadjah Mada"}]. Left out, the active author gets the one of the account.'],
                                'orcid' => ['type' => 'string'],
                                'primaryContact' => ['type' => 'boolean'],
                            ],
                            'required' => ['givenName', 'email'],
                        ],
                    ],
                    'files' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'fileName' => ['type' => 'string'],
                                'contentBase64' => ['type' => 'string'],
                                'genreId' => ['type' => 'integer'],
                            ],
                            'required' => ['fileName', 'contentBase64'],
                        ],
                    ],
                    'submit' => ['type' => 'boolean', 'description' => 'Submit immediately (validated by OJS) or leave as draft. Default true.'],
                ], 'required' => ['sectionId', 'title']],
                ToolRegistry::AUTHORS,
                self::createSubmission(...),
                write: true,
            ),
            new ToolDefinition(
                'author_upload_submission_file',
                'Add file to draft',
                'Add a manuscript file to a submission the author has not submitted yet (a draft of author_create_submission with submit=false, or one started on the web). Submit it with author_submit_submission. For a revision asked by the editor use author_upload_revision.',
                'author',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'fileName' => ['type' => 'string', 'description' => 'Name with extension, e.g. manuscript.docx'],
                    'contentBase64' => ['type' => 'string'],
                    'genreId' => ['type' => 'integer', 'description' => 'Default the journal\'s Article Text genre.'],
                ], 'required' => ['submissionId', 'fileName', 'contentBase64']],
                ToolRegistry::AUTHORS,
                self::uploadDraftFile(...),
                write: true,
            ),
            new ToolDefinition(
                'author_submit_submission',
                'Submit draft',
                'Submit a draft of the author to the journal, as the last step of the submission wizard: OJS checks it first and says what is missing (files, abstract, required metadata), and the editors and authors are notified.',
                'author',
                ['properties' => ['submissionId' => $submissionId], 'required' => ['submissionId']],
                ToolRegistry::AUTHORS,
                self::submitDraft(...),
                write: true,
            ),
            new ToolDefinition(
                'author_upload_revision',
                'Upload revision',
                'Upload a revised manuscript file to the current review round requesting revisions, transition the round to Revisions Submitted, and update editor notifications.',
                'author',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'fileName' => ['type' => 'string', 'description' => 'Name with extension, e.g. manuscript-v2.docx'],
                    'contentBase64' => ['type' => 'string'],
                    'reviewRoundId' => ['type' => 'integer', 'description' => 'Default the current review round.'],
                    'genreId' => ['type' => 'integer', 'description' => 'Default the journal\'s Article Text genre.'],
                    'sourceSubmissionFileId' => ['type' => 'integer', 'description' => 'Optional previous file ID this revision replaces.'],
                ], 'required' => ['submissionId', 'fileName', 'contentBase64']],
                ToolRegistry::AUTHORS,
                self::uploadRevision(...),
                write: true,
            ),
            new ToolDefinition(
                'author_get_file',
                'Read my submission file',
                'Extract text or download (base64) a submission file the author is allowed to access (own manuscript/revision, viewable review attachment, copyedit/proof file, or discussion attachment).',
                'author',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'fileId' => ['type' => 'integer'],
                    'format' => ['type' => 'string', 'enum' => ['text', 'file'], 'description' => 'Default text.'],
                ], 'required' => ['submissionId', 'fileId']],
                ToolRegistry::AUTHORS,
                self::getFile(...),
            ),
            new ToolDefinition(
                'author_update_metadata',
                'Edit my submission metadata',
                'Update metadata of an unpublished version of the author\'s submission when OJS permits editing (draft submission or editor granted metadata editing permission).',
                'author',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => ['type' => 'integer']] + $metadataProps, 'required' => ['submissionId']],
                ToolRegistry::AUTHORS,
                self::updateMetadata(...),
                write: true,
            ),
        ];
    }

    /** @return int[] */
    protected static function authorSubmissionIds(int $userId, int $contextId): array
    {
        $assignments = StageAssignment::with(['userGroup'])
            ->withUserId($userId)
            ->get()
            ->filter(fn ($a) => (int) ($a->userGroup?->roleId ?? 0) === Role::ROLE_ID_AUTHOR && (int) ($a->userGroup?->contextId ?? 0) === $contextId);
        return $assignments->pluck('submissionId')->map(intval(...))->unique()->values()->all();
    }

    protected static function roundSummary(ReviewRound $round): array
    {
        $statusId = (int) $round->getStatus();
        return [
            'reviewRoundId' => $round->getId(),
            'stage' => Formatter::stageName((int) $round->getStageId()),
            'round' => (int) $round->getRound(),
            'statusId' => $statusId,
            'status' => __($round->getStatusKey()),
            'revisionsRequested' => in_array($statusId, [
                ReviewRound::REVIEW_ROUND_STATUS_REVISIONS_REQUESTED,
                ReviewRound::REVIEW_ROUND_STATUS_RESUBMIT_FOR_REVIEW,
            ], true),
        ];
    }

    public static function listSubmissions(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $ids = self::authorSubmissionIds($ctx->session->user->getId(), $context->getId());
        if (!$ids) {
            return ['journal' => $context->getPath(), 'itemsMax' => 0, 'offset' => 0, 'count' => 0, 'items' => []];
        }

        $collector = Repo::submission()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterBySubmissionIds($ids);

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

        if (!$ctx->boolArg('includeIncomplete', true)) {
            $collector->filterByIncomplete(false);
        }

        $collector->orderBy(Collector::ORDERBY_LAST_ACTIVITY, Collector::ORDER_DIR_DESC);
        $revisionsOnly = $ctx->boolArg('revisionsRequestedOnly', false);
        $sectionTitles = Formatter::sectionTitles($context);
        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');

        $all = [];
        foreach ($collector->getMany() as $submission) {
            $stageId = (int) $submission->getData('stageId');
            $round = in_array($stageId, [WORKFLOW_STAGE_ID_INTERNAL_REVIEW, WORKFLOW_STAGE_ID_EXTERNAL_REVIEW], true)
                ? $reviewRoundDao->getLastReviewRoundBySubmissionId($submission->getId(), $stageId)
                : null;
            $revisionsRequested = $round ? in_array((int) $round->getStatus(), [
                ReviewRound::REVIEW_ROUND_STATUS_REVISIONS_REQUESTED,
                ReviewRound::REVIEW_ROUND_STATUS_RESUBMIT_FOR_REVIEW,
            ], true) : false;
            if ($revisionsOnly && !$revisionsRequested) {
                continue;
            }
            $summary = Formatter::submissionSummary($submission, $context, $sectionTitles);
            $summary['revisionsRequested'] = $revisionsRequested;
            if ($round) {
                $summary['currentReviewRoundId'] = $round->getId();
                $summary['reviewRoundStatus'] = __($round->getStatusKey());
            }
            $all[] = $summary;
        }

        $count = min(self::MAX_COUNT, max(1, $ctx->intArg('count', 20)));
        $offset = max(0, $ctx->intArg('offset', 0));
        $page = array_slice($all, $offset, $count);
        return ['journal' => $context->getPath(), 'itemsMax' => count($all), 'offset' => $offset, 'count' => count($page), 'items' => $page];
    }

    public static function getSubmission(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->authorSubmission();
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

        $authorStages = $ctx->session->accessibleStages($context, $submission, ToolRegistry::AUTHORS);
        $readableFileStages = Repo::submissionFile()->getAssignedFileStages($authorStages, SubmissionFileAccessPolicy::SUBMISSION_FILE_ACCESS_READ);
        $files = $readableFileStages
            ? array_values(array_map(
                FileTools::fileSummary(...),
                Repo::submissionFile()->getCollector()->filterBySubmissionIds([$submission->getId()])->filterByFileStages($readableFileStages)->getMany()->all()
            ))
            : [];

        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        /** @var SubmissionCommentDAO $commentDao */
        $commentDao = DAORegistry::getDAO('SubmissionCommentDAO');
        /** @var \PKP\reviewForm\ReviewFormElementDAO $elementDao */
        $elementDao = DAORegistry::getDAO('ReviewFormElementDAO');
        /** @var \PKP\reviewForm\ReviewFormResponseDAO $responseDao */
        $responseDao = DAORegistry::getDAO('ReviewFormResponseDAO');

        $rounds = [];
        foreach ($reviewRoundDao->getBySubmissionId($submission->getId())->toArray() as $round) {
            $reviews = [];
            $assignments = Repo::reviewAssignment()->getCollector()->filterByReviewRoundIds([$round->getId()])->getMany();
            $index = 0;
            foreach ($assignments as $assignment) {
                if (!$assignment->getDateCompleted()) {
                    continue;
                }
                $index++;
                $isOpen = (int) $assignment->getReviewMethod() === ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN;
                $reviewerLabel = $isOpen ? $assignment->getReviewerFullName() : "Reviewer {$index}";

                $authorComments = [];
                $comments = $commentDao->getReviewerCommentsByReviewerId($submission->getId(), null, $assignment->getId());
                while ($comment = $comments->next()) {
                    // Never expose confidential editor-only comments (viewable=false).
                    if (!$comment->getViewable()) {
                        continue;
                    }
                    $authorComments[] = [
                        'title' => $comment->getCommentTitle() ?: null,
                        'comment' => $comment->getComments(),
                        'date' => $comment->getDatePosted(),
                    ];
                }

                $formAnswers = [];
                if ($assignment->getReviewFormId()) {
                    foreach ($elementDao->getByReviewFormId($assignment->getReviewFormId())->toArray() as $element) {
                        // Never expose review form answers excluded from author view.
                        if (!$element->getIncluded()) {
                            continue;
                        }
                        $response = $responseDao->getReviewFormResponse($assignment->getId(), $element->getId());
                        $value = $response?->getValue();
                        $options = $element->getLocalizedPossibleResponses();
                        if (is_array($options) && $value !== null) {
                            $value = is_array($value)
                                ? array_values(array_map(fn ($v) => $options[$v] ?? $v, $value))
                                : ($options[$value] ?? $value);
                        }
                        $formAnswers[] = ['question' => strip_tags((string) $element->getLocalizedQuestion()), 'answer' => $value];
                    }
                }

                $attachments = Repo::submissionFile()->getCollector()
                    ->filterBySubmissionIds([$submission->getId()])
                    ->filterByAssoc(Application::ASSOC_TYPE_REVIEW_ASSIGNMENT, [$assignment->getId()])
                    ->getMany()
                    ->filter(fn (SubmissionFile $f) => (bool) $f->getData('viewable'));
                $attachmentList = array_values(array_map(fn (SubmissionFile $f) => FileTools::fileSummary($f, !$isOpen), $attachments->all()));

                if (!$authorComments && !$formAnswers && !$attachmentList) {
                    continue;
                }
                $reviews[] = array_filter([
                    'reviewer' => $reviewerLabel,
                    'method' => ReviewTools::methodName((int) $assignment->getReviewMethod()),
                    'dateCompleted' => $assignment->getDateCompleted(),
                    'comments' => $authorComments ?: null,
                    'reviewFormAnswers' => $formAnswers ?: null,
                    'attachments' => $attachmentList ?: null,
                ], fn ($v) => $v !== null);
            }
            $rounds[] = self::roundSummary($round) + ['reviews' => $reviews];
        }

        $canEdit = Repo::submission()->canEditPublication($submission->getId(), $ctx->session->user->getId())
            || (bool) $submission->getData('submissionProgress');

        return [
            'submissionId' => $submission->getId(),
            'journal' => $context->getPath(),
            'stage' => Formatter::stageName((int) $submission->getData('stageId')),
            'status' => Formatter::statusName((int) $submission->getData('status')),
            'submissionProgress' => $submission->getData('submissionProgress') ?: null,
            'locale' => $submission->getData('locale'),
            'dateSubmitted' => $submission->getData('dateSubmitted'),
            'dateLastActivity' => $submission->getData('dateLastActivity'),
            'canEditMetadata' => $canEdit,
            'publication' => Formatter::publication($publication, Formatter::sectionTitles($context)),
            'versions' => $versions,
            'reviewRounds' => $rounds,
            'files' => $files,
        ];
    }

    public static function createSubmission(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $user = $ctx->session->user;
        $sectionId = $ctx->requireInt('sectionId');
        $section = Repo::section()->get($sectionId, $context->getId());
        if (!$section || $section->getIsInactive() || $section->getEditorRestricted()) {
            throw ToolError::invalid('invalid_section', 'Section not found, inactive, or restricted to editors.');
        }

        $title = $ctx->arg('title');
        if (!is_array($title) || !array_filter($title, fn ($v) => is_string($v) && trim($v) !== '')) {
            throw ToolError::invalid('invalid_argument', '"title" must be a non-empty locale => text object.');
        }

        $locale = (string) ($ctx->arg('locale') ?: $context->getSupportedDefaultSubmissionLocale());
        $supportedLocales = (array) $context->getSupportedSubmissionLocales();
        if ($supportedLocales && !in_array($locale, $supportedLocales, true)) {
            throw ToolError::invalid('invalid_locale', "Locale \"{$locale}\" is not enabled for submissions in this journal.");
        }

        $authorGroup = UserGroup::withContextIds([$context->getId()])
            ->withRoleIds([Role::ROLE_ID_AUTHOR])
            ->orderBy('user_group_id')
            ->first();
        if (!$authorGroup) {
            throw ToolError::invalid('no_author_group', 'This journal has no Author user group configured.');
        }

        $submit = $ctx->boolArg('submit', true);
        $contributors = is_array($ctx->arg('contributors')) ? $ctx->arg('contributors') : [];
        $files = is_array($ctx->arg('files')) ? $ctx->arg('files') : [];

        $plan = [
            'sectionId' => $sectionId,
            'section' => $section->getLocalizedTitle(),
            'locale' => $locale,
            'title' => $title,
            'contributorsCount' => $contributors ? count($contributors) : 1,
            'filesCount' => count($files),
            'submit' => $submit,
        ];
        $contributors = array_map(fn ($c) => self::contributorData($c, $locale, $user), array_values($contributors));
        $fileParams = [];
        foreach ($files as $f) {
            if (!is_array($f) || empty($f['fileName']) || empty($f['contentBase64'])) {
                throw ToolError::invalid('invalid_file', 'Each file needs "fileName" and "contentBase64".');
            }
            $fileParams[] = [
                'name' => FileTools::safeFileName((string) $f['fileName']),
                'content' => (string) $f['contentBase64'],
                'genreId' => self::checkedGenreId($context->getId(), isset($f['genreId']) ? (int) $f['genreId'] : null),
            ];
        }
        $pubData = self::newPublicationData($ctx, $title, $sectionId, $locale);
        if ($submit) {
            self::requireComplete(self::validateNew($ctx, $pubData, $contributors, array_column($fileParams, 'genreId')));
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview(($submit ? 'Create and submit' : 'Save draft') . ' manuscript in section "' . $section->getLocalizedTitle() . '".', $plan);
        }

        $now = Core::getCurrentDate();
        $submission = Repo::submission()->newDataObject([
            'contextId' => $context->getId(),
            'locale' => $locale,
            'stageId' => WORKFLOW_STAGE_ID_SUBMISSION,
            'status' => Submission::STATUS_QUEUED,
            'submissionProgress' => 'review',
            'commentsForTheEditors' => $ctx->arg('commentsForTheEditors') !== null ? (string) $ctx->arg('commentsForTheEditors') : null,
        ]);

        $publication = Repo::publication()->newDataObject($pubData);
        $submissionId = Repo::submission()->add($submission, $publication, $context);
        $submission = Repo::submission()->get($submissionId);
        $publication = $submission->getCurrentPublication();

        $primaryContactId = null;
        if (!$contributors) {
            $author = Repo::author()->newAuthorFromUser($user, $submission, $context);
            $author->setData('publicationId', $publication->getId());
            $author->setUserGroupId($authorGroup->id);
            $primaryContactId = Repo::author()->add($author);
        } else {
            foreach ($contributors as $idx => $c) {
                $author = self::newContributor($ctx, $c, $submission, [
                    'publicationId' => $publication->getId(),
                    'userGroupId' => $authorGroup->id,
                    'includeInBrowse' => true,
                    'seq' => $idx,
                ]);
                $aid = Repo::author()->add($author);
                if ($c['primaryContact'] || $primaryContactId === null) {
                    $primaryContactId = $aid;
                }
            }
        }
        Repo::publication()->edit($publication, ['primaryContactId' => $primaryContactId]);
        Repo::stageAssignment()->build($submissionId, $authorGroup->id, $user->getId(), false, true);

        $uploadedFileIds = [];
        foreach ($fileParams as $f) {
            $uploadedFileIds[] = self::storeSubmissionFile($ctx, $submission, $f['name'], $f['content'], $f['genreId']);
        }

        $submission = Repo::submission()->get($submissionId);
        if ($submit) {
            self::submitToJournal($ctx, $submission);
        } else {
            Repo::submission()->edit($submission, ['submissionProgress' => 'start', 'dateLastActivity' => $now]);
        }

        return [
            'applied' => true,
            'submissionId' => $submissionId,
            'submitted' => $submit,
            'fileIds' => $uploadedFileIds,
        ] + $plan;
    }

    /**
     * A contributor of author_create_submission, checked before anything is created.
     *
     * @return array{data: array, primaryContact: bool, own: bool}
     */
    public static function contributorData(mixed $c, string $locale, ?User $user = null): array
    {
        if (!is_array($c) || empty($c['givenName']) || empty($c['email'])) {
            throw ToolError::invalid('invalid_contributor', 'Each contributor needs "givenName" and "email".');
        }
        $country = strtoupper(trim((string) ($c['country'] ?? '')));
        if ($country !== '' && Locale::getCountries()->getByAlpha2($country) === null) {
            throw ToolError::invalid('invalid_contributor', '"country" must be a two-letter code (ISO 3166-1), e.g. ID.');
        }
        $email = trim((string) $c['email']);
        $own = $user !== null && strcasecmp($email, (string) $user->getEmail()) === 0;
        if ($country === '' && $own) {
            $country = (string) $user->getCountry();
        }
        $name = fn (mixed $value): array => is_array($value) ? $value : [$locale => (string) $value];
        return [
            'primaryContact' => !empty($c['primaryContact']),
            'own' => $own,
            'data' => array_filter([
                'givenName' => $name($c['givenName']),
                'familyName' => isset($c['familyName']) ? $name($c['familyName']) : null,
                'email' => $email,
                // The submitter's own comes from the account. Otherwise left empty when not given, as OJS
                // does: a guess would end up in the published metadata.
                'country' => $country ?: null,
                'orcid' => $c['orcid'] ?? null,
                'affiliations' => isset($c['affiliations']) ? PublicationTools::affiliations($c['affiliations'], $locale) : null,
            ], fn ($v) => $v !== null),
        ];
    }

    /** The author object of a contributor; the submitter's affiliation comes from the account when not given. */
    protected static function newContributor(ToolContext $ctx, array $contributor, Submission $submission, array $extra = []): Author
    {
        $author = Repo::author()->newDataObject($contributor['data'] + $extra);
        if ($contributor['own'] && !isset($contributor['data']['affiliations'])) {
            $affiliation = Repo::affiliation()->migrateUserAffiliation($ctx->session->user, $submission, $ctx->context());
            $author->setAffiliations($affiliation ? [$affiliation] : null);
        }
        return $author;
    }

    protected static function newPublicationData(ToolContext $ctx, array $title, int $sectionId, string $locale): array
    {
        $data = ['title' => $title, 'sectionId' => $sectionId, 'locale' => $locale, 'version' => 1, 'status' => Submission::STATUS_QUEUED];
        foreach (['subtitle', 'abstract'] as $field) {
            if (is_array($ctx->arg($field))) {
                $data[$field] = $ctx->arg($field);
            }
        }
        if (is_array($ctx->arg('keywords'))) {
            $data['keywords'] = [];
            foreach ($ctx->arg('keywords') as $loc => $terms) {
                $data['keywords'][$loc] = array_values(array_map(fn ($t) => ['name' => trim((string) $t)], array_filter((array) $terms, fn ($t) => is_scalar($t) && trim((string) $t) !== '')));
            }
        }
        return $data;
    }

    protected static function checkedGenreId(int $contextId, ?int $genreId): ?int
    {
        if ($genreId === null) {
            return FileTools::articleGenreId($contextId);
        }
        if (!DAORegistry::getDAO('GenreDAO')->getById($genreId, $contextId)) {
            throw ToolError::invalid('invalid_genre', 'File type (genreId) not found in this journal.');
        }
        return $genreId;
    }

    /**
     * What OJS would refuse in a submission that does not exist yet, so the preview does not promise
     * something that fails after the person approves. Nothing is saved.
     */
    protected static function validateNew(ToolContext $ctx, array $pubData, array $contributors, array $genreIds): array
    {
        $context = $ctx->context();
        // IDs of no row: checks that look in the database find nothing.
        $publication = Repo::publication()->newDataObject($pubData + ['id' => -1, 'submissionId' => -1]);
        $submission = Repo::submission()->newDataObject([
            'id' => -1,
            'contextId' => $context->getId(),
            'locale' => $pubData['locale'],
            'status' => Submission::STATUS_QUEUED,
            'submissionProgress' => 'review',
            'currentPublicationId' => -1,
            'publications' => collect([$publication]),
        ]);
        $publication->setData('authors', collect($contributors
            ? array_map(fn ($c) => self::newContributor($ctx, $c, $submission), $contributors)
            : [Repo::author()->newAuthorFromUser($ctx->session->user, $submission, $context)]));
        $errors = Repo::submission()->validateSubmit($submission, $context);
        $required = DAORegistry::getDAO('GenreDAO')->getRequiredToSubmit($context->getId())->map(fn ($genre) => (int) $genre->getId())->all();
        if (!array_diff($required, $genreIds)) {
            unset($errors['files']);
        }
        return $errors;
    }

    protected static function requireComplete(array $errors): void
    {
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused submission: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
    }

    protected static function storeSubmissionFile(ToolContext $ctx, Submission $submission, string $fileName, string $base64, ?int $genreId): int
    {
        return FileTools::store($ctx, $submission, $base64, $fileName, array_filter([
            'fileStage' => SubmissionFile::SUBMISSION_FILE_SUBMISSION,
            'genreId' => $genreId,
        ], fn ($v) => $v !== null));
    }

    protected static function submitToJournal(ToolContext $ctx, Submission $submission): void
    {
        self::requireComplete(Repo::submission()->validateSubmit($submission, $ctx->context()));
        if (method_exists(Repo::submission(), 'submit')) {
            Repo::submission()->submit($submission, $ctx->context());
        } else {
            Repo::submission()->edit($submission, [
                'submissionProgress' => '',
                'dateSubmitted' => Core::getCurrentDate(),
                'dateLastActivity' => Core::getCurrentDate(),
            ]);
            Repo::eventLog()->add(Repo::eventLog()->newDataObject([
                'assocType' => PKPApplication::ASSOC_TYPE_SUBMISSION,
                'assocId' => $submission->getId(),
                'eventType' => PKPSubmissionEventLogEntry::SUBMISSION_LOG_SUBMISSION_SUBMIT,
                'userId' => $ctx->session->user->getId(),
                'message' => 'submission.event.submissionSubmitted',
                'isTranslated' => false,
                'dateLogged' => Core::getCurrentDate(),
            ]));
            (new NotificationManager())->updateNotification(
                Application::get()->getRequest(),
                [Notification::NOTIFICATION_TYPE_EDITOR_ASSIGN],
                null,
                Application::ASSOC_TYPE_SUBMISSION,
                $submission->getId()
            );
        }
    }

    /** A submission of the author that is not submitted yet. */
    protected static function draft(ToolContext $ctx): Submission
    {
        $submission = $ctx->authorSubmission();
        if (!$submission->getData('submissionProgress')) {
            throw ToolError::invalid('already_submitted', 'This submission was already submitted. Files go in with author_upload_revision when the editor asks for a revision.');
        }
        return $submission;
    }

    public static function uploadDraftFile(ToolContext $ctx, array $args): array
    {
        $submission = self::draft($ctx);
        $fileName = FileTools::safeFileName($ctx->requireString('fileName'));
        $content = $ctx->requireString('contentBase64');
        $genreId = self::checkedGenreId($ctx->context()->getId(), $ctx->intArg('genreId'));
        $plan = [
            'submissionId' => $submission->getId(),
            'fileName' => $fileName,
            'approximateBytes' => (int) floor(strlen($content) * 3 / 4),
            'genreId' => $genreId,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Add {$fileName} to draft {$submission->getId()}.", $plan);
        }
        $id = self::storeSubmissionFile($ctx, $submission, $fileName, $content, $genreId);
        Repo::submission()->edit($submission, ['dateLastActivity' => Core::getCurrentDate()]);
        return ['applied' => true, 'submissionId' => $submission->getId(), 'file' => FileTools::fileSummary(Repo::submissionFile()->get($id))];
    }

    public static function submitDraft(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = self::draft($ctx);
        $publication = $submission->getCurrentPublication();
        $section = Repo::section()->get((int) $publication->getData('sectionId'), $context->getId());
        if (!$section || $section->getIsInactive() || $section->getEditorRestricted()) {
            throw ToolError::invalid('invalid_section', 'The section of this draft is inactive or restricted to editors: choose another one on the web.');
        }
        self::requireComplete(Repo::submission()->validateSubmit($submission, $context));
        $files = Repo::submissionFile()->getCollector()
            ->filterBySubmissionIds([$submission->getId()])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_SUBMISSION])
            ->getMany();
        $plan = [
            'submissionId' => $submission->getId(),
            'title' => $publication->getData('title'),
            'section' => $section->getLocalizedTitle(),
            'authors' => $publication->getData('authors')->map(fn ($a) => $a->getFullName())->values()->all(),
            'files' => $files->map(fn (SubmissionFile $f) => $f->getLocalizedData('name'))->values()->all(),
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Submit draft {$submission->getId()} to the journal.", $plan);
        }
        self::submitToJournal($ctx, $submission);
        return ['applied' => true, 'submitted' => true] + $plan;
    }

    public static function uploadRevision(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->authorSubmission();
        $stageId = (int) $submission->getData('stageId');
        if (!in_array($stageId, [WORKFLOW_STAGE_ID_INTERNAL_REVIEW, WORKFLOW_STAGE_ID_EXTERNAL_REVIEW], true)) {
            throw ToolError::invalid('not_in_review', 'The submission is not currently in a review stage.');
        }
        $round = ReviewTools::reviewRound($submission, $ctx->intArg('reviewRoundId'), $stageId);
        if ((int) $round->getStageId() !== $stageId) {
            throw ToolError::invalid('invalid_review_round', 'The review round does not belong to the submission\'s current stage.');
        }
        if (!in_array((int) $round->getStatus(), self::REVISION_ALLOWED_STATUSES, true)) {
            throw ToolError::invalid('revisions_not_requested', 'Revisions are not currently requested for this review round (status: ' . __($round->getStatusKey()) . ').');
        }

        $fileName = FileTools::safeFileName($ctx->requireString('fileName'));
        $genreId = FileTools::genreId($ctx, FileTools::articleGenreId($ctx->context()->getId()));
        $sourceFileId = $ctx->intArg('sourceSubmissionFileId');
        if ($sourceFileId !== null) {
            $source = Repo::submissionFile()->get($sourceFileId);
            if (!$source || (int) $source->getData('submissionId') !== $submission->getId()) {
                throw ToolError::invalid('invalid_source_file', 'sourceSubmissionFileId does not belong to this submission.');
            }
        }

        $fileStage = $stageId === WORKFLOW_STAGE_ID_INTERNAL_REVIEW
            ? SubmissionFile::SUBMISSION_FILE_INTERNAL_REVIEW_REVISION
            : SubmissionFile::SUBMISSION_FILE_REVIEW_REVISION;
        $size = (int) floor(strlen((string) $ctx->arg('contentBase64')) * 3 / 4);
        $plan = [
            'submissionId' => $submission->getId(),
            'reviewRoundId' => $round->getId(),
            'round' => (int) $round->getRound(),
            'fileStage' => FileTools::fileStageName($fileStage),
            'fileName' => $fileName,
            'approximateBytes' => $size,
            'genreId' => $genreId,
            'sourceSubmissionFileId' => $sourceFileId,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Upload revision {$fileName} for submission {$submission->getId()} (round {$round->getRound()}).", $plan);
        }

        $params = array_filter([
            'fileStage' => $fileStage,
            'assocType' => Application::ASSOC_TYPE_REVIEW_ROUND,
            'assocId' => $round->getId(),
            'genreId' => $genreId,
            'sourceSubmissionFileId' => $sourceFileId,
        ], fn ($v) => $v !== null);
        // OJS updates the revision notifications itself when the file is added.
        $id = FileTools::store($ctx, $submission, (string) $ctx->arg('contentBase64'), $fileName, $params);

        /** @var ReviewRoundDAO $reviewRoundDao */
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO');
        $reviewRoundDao->updateStatus($round);
        Repo::submission()->edit($submission, ['dateLastActivity' => Core::getCurrentDate()]);

        $refreshedRound = $reviewRoundDao->getById($round->getId());
        return [
            'applied' => true,
            'file' => FileTools::fileSummary(Repo::submissionFile()->get($id)),
            'reviewRoundId' => $round->getId(),
            'reviewRoundStatus' => $refreshedRound ? __($refreshedRound->getStatusKey()) : null,
        ];
    }

    public static function getFile(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->authorSubmission();
        $file = Repo::submissionFile()->get($ctx->requireInt('fileId'));
        if (!$file || (int) $file->getData('submissionId') !== $submission->getId()) {
            throw ToolError::notFound('File');
        }

        $stage = (int) $file->getData('fileStage');
        $authorStages = $ctx->session->accessibleStages($context, $submission, ToolRegistry::AUTHORS);
        $allowedStages = Repo::submissionFile()->getAssignedFileStages($authorStages, SubmissionFileAccessPolicy::SUBMISSION_FILE_ACCESS_READ);
        $anonymize = false;
        $canRead = in_array($stage, $allowedStages, true);

        if (!$canRead && $stage === SubmissionFile::SUBMISSION_FILE_REVIEW_ATTACHMENT && (bool) $file->getData('viewable')) {
            $canRead = true;
            if ((int) $file->getData('assocType') === Application::ASSOC_TYPE_REVIEW_ASSIGNMENT) {
                $assignment = Repo::reviewAssignment()->get((int) $file->getData('assocId'));
                $anonymize = !$assignment || (int) $assignment->getReviewMethod() !== ReviewAssignment::SUBMISSION_REVIEW_METHOD_OPEN;
            }
        }
        if (!$canRead && in_array($stage, [SubmissionFile::SUBMISSION_FILE_QUERY, SubmissionFile::SUBMISSION_FILE_NOTE], true) && (int) $file->getData('assocType') === Application::ASSOC_TYPE_NOTE) {
            $note = \PKP\note\Note::find((int) $file->getData('assocId'));
            $query = $note && (int) $note->assocType === Application::ASSOC_TYPE_QUERY ? \PKP\query\Query::find((int) $note->assocId) : null;
            if ($query && DiscussionTools::canSee($ctx, $submission, $query)) {
                $canRead = true;
            }
        }
        if (!$canRead) {
            throw ToolError::notFound('File');
        }
        return FileTools::readContent($ctx, $submission, $file, (string) $ctx->arg('format', 'text'), $anonymize);
    }

    public static function updateMetadata(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->authorSubmission();
        $publication = PublicationTools::publication($ctx, $submission);
        $canEdit = Repo::submission()->canEditPublication($submission->getId(), $ctx->session->user->getId())
            || (bool) $submission->getData('submissionProgress');
        if (!$canEdit) {
            throw ToolError::denied('cannot_edit_publication', 'The author account does not have permission to edit metadata of this submission.');
        }
        if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED) {
            throw ToolError::denied('published', 'A published version cannot be changed.');
        }

        $params = [];
        foreach (self::AUTHOR_TEXT_FIELDS as $field) {
            if (array_key_exists($field, $args)) {
                if (!is_array($args[$field])) {
                    throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => text.");
                }
                $params[$field] = array_map(fn ($v) => $v === null ? null : (string) $v, $args[$field]);
            }
        }
        foreach (PublicationTools::VOCAB_FIELDS as $field) {
            if (array_key_exists($field, $args)) {
                if (!is_array($args[$field])) {
                    throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => list of terms.");
                }
                $out = [];
                foreach ($args[$field] as $loc => $terms) {
                    $out[$loc] = array_values(array_map(fn ($t) => ['name' => trim((string) $t)], array_filter((array) $terms, fn ($t) => is_scalar($t) && trim((string) $t) !== '')));
                }
                $params[$field] = $out;
            }
        }
        if (array_key_exists('citationsRaw', $args)) {
            $params['citationsRaw'] = $args['citationsRaw'] === null ? null : (string) $args['citationsRaw'];
        }
        if (!$params) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one field to change.');
        }

        $params['id'] = $publication->getId();
        $params['submissionId'] = $submission->getId();
        $errors = Repo::publication()->validate($publication, $params, $submission, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the change: ' . WorkflowTools::flattenErrors($errors), $errors);
        }

        $changes = [];
        foreach ($params as $field => $value) {
            if (!in_array($field, ['id', 'submissionId'], true)) {
                $changes[$field] = ['before' => $field === 'citationsRaw' ? (string) $publication->getData($field) : $publication->getData($field), 'after' => $value];
            }
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change ' . implode(', ', array_keys($changes)) . " of submission {$submission->getId()} (version {$publication->getData('version')}).", ['publicationId' => $publication->getId(), 'changes' => $changes]);
        }
        Repo::publication()->edit($publication, $params);
        event(new MetadataChanged($submission));
        return ['applied' => true, 'publicationId' => $publication->getId(), 'changed' => array_keys($changes)];
    }
}
