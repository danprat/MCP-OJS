<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/PublicationTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class PublicationTools
 *
 * @brief The publication tab of the workflow: metadata, contributors, issue and scheduling,
 *  publishing, unpublishing and new versions. Each tool repeats the checks of the core's REST
 *  endpoint (PKPSubmissionController) and calls the same repository methods.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\author\Author;
use APP\core\Application;
use APP\facades\Repo;
use APP\notification\NotificationManager;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolDefinition;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use APP\publication\Publication;
use APP\submission\Submission;
use Illuminate\Support\Facades\Mail;
use PKP\affiliation\Affiliation;
use PKP\db\DAORegistry;
use PKP\mail\mailables\PublicationVersionNotify;
use PKP\notification\Notification;
use PKP\notification\NotificationSubscriptionSettingsDAO;
use PKP\observers\events\MetadataChanged;
use PKP\security\Role;
use PKP\stageAssignment\StageAssignment;
use PKP\userGroup\UserGroup;

class PublicationTools
{
    /** Multilingual text fields an editor may change: locale => text. */
    public const TEXT_FIELDS = ['title', 'subtitle', 'prefix', 'abstract', 'coverage', 'type', 'source', 'rights', 'dataAvailability', 'copyrightHolder'];

    /** Controlled vocabularies: locale => [terms]. */
    public const VOCAB_FIELDS = ['keywords', 'subjects', 'disciplines', 'languages', 'supportingAgencies'];

    /** Other fields. */
    public const SCALAR_FIELDS = ['sectionId' => 'integer', 'pages' => 'string', 'urlPath' => 'string', 'licenseUrl' => 'string', 'copyrightYear' => 'integer', 'citationsRaw' => 'string', 'issueId' => 'integer', 'datePublished' => 'string'];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $submissionId = ['type' => 'integer', 'description' => 'Submission ID.'];
        $publicationId = ['type' => 'integer', 'description' => 'Version; default the current one.'];
        $multilingual = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'locale => text (HTML where OJS allows it), e.g. {"en": "..."}.'];
        $vocab = ['type' => 'object', 'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']], 'description' => 'locale => list of terms; replaces the list of that locale.'];
        $fields = [];
        foreach (self::TEXT_FIELDS as $field) {
            $fields[$field] = $multilingual;
        }
        foreach (self::VOCAB_FIELDS as $field) {
            $fields[$field] = $vocab;
        }
        foreach (self::SCALAR_FIELDS as $field => $type) {
            $fields[$field] = ['type' => $type];
        }
        $fields['issueId']['description'] = 'Assign to an issue without publishing (use publish_publication to schedule or publish).';
        $fields['datePublished']['description'] = 'YYYY-MM-DD.';

        return [
            new ToolDefinition(
                'update_publication_metadata',
                'Edit metadata',
                'Change the metadata of a version (title, abstract, keywords, section, pages, license, references...). Also of a published version: readers see it at once (the preview warns), and its DOI needs a new deposit. For a correction that should stay on record, create_publication_version instead.',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => $publicationId] + $fields, 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::updateMetadata(...),
                write: true,
            ),
            new ToolDefinition(
                'update_contributor',
                'Edit contributor',
                'Change a contributor (author) of a version: names, affiliations, email, country, URL, biography, competing interests, listing in browse, place in the order of authors, primary contact. Also of a published version: readers see it at once (the preview warns), and its DOI needs a new deposit.',
                'publication',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'publicationId' => $publicationId,
                    'contributorId' => ['type' => 'integer'],
                    'givenName' => $multilingual,
                    'familyName' => $multilingual,
                    'preferredPublicName' => $multilingual,
                    'affiliations' => ['type' => 'array', 'items' => $multilingual, 'description' => 'Institutions, one item each, e.g. [{"en": "Universitas Gadjah Mada"}]. Replaces the ones there are; [] removes them.'],
                    'biography' => $multilingual,
                    'competingInterests' => $multilingual,
                    'email' => ['type' => 'string'],
                    'country' => ['type' => 'string', 'description' => 'ISO 3166-1 alpha-2.'],
                    'url' => ['type' => 'string'],
                    'includeInBrowse' => ['type' => 'boolean'],
                    'position' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Place in the order of authors, from 1.'],
                    'primaryContact' => ['type' => 'boolean', 'description' => 'true makes this the primary contact.'],
                ], 'required' => ['submissionId', 'contributorId']],
                ToolRegistry::EDITORS,
                self::updateContributor(...),
                write: true,
            ),
            new ToolDefinition(
                'add_contributor',
                'Add contributor',
                'Add a contributor (co-author, translator...) to a version. This gives the person no account; the order of authors ends with the new one unless position is given. Also of a published version: readers see it at once (the preview warns), and its DOI needs a new deposit.',
                'publication',
                ['properties' => [
                    'submissionId' => $submissionId,
                    'publicationId' => $publicationId,
                    'givenName' => $multilingual,
                    'familyName' => $multilingual,
                    'email' => ['type' => 'string'],
                    'affiliations' => ['type' => 'array', 'items' => $multilingual, 'description' => 'Institutions, one item each, e.g. [{"en": "Universitas Gadjah Mada"}].'],
                    'country' => ['type' => 'string', 'description' => 'Two-letter code (ISO 3166-1), e.g. ID. Leave out if not known.'],
                    'userGroupId' => ['type' => 'integer', 'description' => 'Author group of the journal (get_journal userGroups with role author); default the first, Author.'],
                    'position' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Place in the order of authors, from 1.'],
                    'primaryContact' => ['type' => 'boolean'],
                    'includeInBrowse' => ['type' => 'boolean', 'description' => 'Default true.'],
                ], 'required' => ['submissionId', 'givenName', 'email']],
                ToolRegistry::EDITORS,
                self::addContributor(...),
                write: true,
            ),
            new ToolDefinition(
                'remove_contributor',
                'Remove contributor',
                'Remove a contributor from a version. The person\'s account and access to the submission, if any, stay (remove_participant). Also of a published version: readers see it at once (the preview warns), and its DOI needs a new deposit.',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => $publicationId, 'contributorId' => ['type' => 'integer']], 'required' => ['submissionId', 'contributorId']],
                ToolRegistry::EDITORS,
                self::removeContributor(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'publish_publication',
                'Schedule or publish',
                'Publish a version, or schedule it in an unpublished issue. Pass issueId to assign the issue first. OJS checks its publishing requirements (issue, section, required metadata) and reports what is missing.',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => $publicationId, 'issueId' => ['type' => 'integer'], 'datePublished' => ['type' => 'string', 'description' => 'YYYY-MM-DD; default the issue date or today.']], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::publish(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'unpublish_publication',
                'Unpublish',
                'Take a published or scheduled version off the site (it returns to unpublished).',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => $publicationId], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::unpublish(...),
                write: true,
                destructive: true,
            ),
            new ToolDefinition(
                'create_publication_version',
                'New version',
                'Create a new version of a published submission, to correct its metadata or files. The participants are notified.',
                'publication',
                ['properties' => ['submissionId' => $submissionId, 'publicationId' => ['type' => 'integer', 'description' => 'Version to copy; default the current one.']], 'required' => ['submissionId']],
                ToolRegistry::EDITORS,
                self::createVersion(...),
                write: true,
            ),
        ];
    }

    /** A version of the submission (default current). */
    public static function publication(ToolContext $ctx, Submission $submission): Publication
    {
        $publicationId = $ctx->intArg('publicationId');
        $publication = $publicationId ? Repo::publication()->get($publicationId) : $submission->getCurrentPublication();
        if (!$publication || (int) $publication->getData('submissionId') !== $submission->getId()) {
            throw ToolError::notFound('Publication');
        }
        return $publication;
    }

    /** PublicationWritePolicy: an assignment that may change metadata, or a manager. */
    protected static function requireCanEdit(ToolContext $ctx, Submission $submission): void
    {
        if (!$ctx->session->hasAnyRole($ctx->context()->getId(), [Role::ROLE_ID_SITE_ADMIN])
            && !Repo::submission()->canEditPublication($submission->getId(), $ctx->session->user->getId())) {
            throw ToolError::denied('cannot_edit_publication', 'The account may not edit the publication of this submission (no assignment with permission to change metadata).');
        }
    }

    /** Production stage roles for publishing, as the core endpoint requires. */
    protected static function requireProduction(ToolContext $ctx, Submission $submission): void
    {
        $ctx->session->requireStageRole($ctx->context(), $submission, WORKFLOW_STAGE_ID_PRODUCTION, ToolRegistry::EDITORS, 'Publishing');
    }

    protected static function vocabValue(mixed $value, string $field): array
    {
        if (!is_array($value)) {
            throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => list of terms.");
        }
        $out = [];
        foreach ($value as $locale => $terms) {
            $out[$locale] = array_values(array_map(fn ($t) => ['name' => trim((string) $t)], array_filter((array) $terms, fn ($t) => is_scalar($t) && trim((string) $t) !== '')));
        }
        return $out;
    }

    public static function updateMetadata(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireCanEdit($ctx, $submission);

        $params = [];
        foreach (self::TEXT_FIELDS as $field) {
            if (array_key_exists($field, $args)) {
                if (!is_array($args[$field])) {
                    throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => text.");
                }
                $params[$field] = array_map(fn ($v) => $v === null ? null : (string) $v, $args[$field]);
            }
        }
        foreach (self::VOCAB_FIELDS as $field) {
            if (array_key_exists($field, $args)) {
                $params[$field] = self::vocabValue($args[$field], $field);
            }
        }
        foreach (self::SCALAR_FIELDS as $field => $type) {
            if (array_key_exists($field, $args)) {
                $params[$field] = $args[$field] === null || $args[$field] === '' ? null : ($type === 'integer' ? (int) $args[$field] : (string) $args[$field]);
            }
        }
        if (!$params) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one field to change.');
        }
        if (array_key_exists('issueId', $params)) {
            $issue = $params['issueId'] ? Repo::issue()->get($params['issueId'], $context->getId()) : null;
            if ($params['issueId'] && !$issue) {
                throw ToolError::notFound('Issue');
            }
            if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED && !$issue?->getData('published')) {
                throw ToolError::invalid('issue_not_published', 'A published article only moves to a published issue. For a future issue, unpublish_publication first, then publish_publication with that issueId.');
            }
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
            return $ctx->preview('Change ' . implode(', ', array_keys($changes)) . " of submission {$submission->getId()} (version {$publication->getData('version')}).", ['publicationId' => $publication->getId(), 'changes' => $changes] + self::publishedWarning($publication));
        }
        Repo::publication()->edit($publication, $params);
        self::metadataChanged($submission, $publication);
        return ['applied' => true, 'publicationId' => $publication->getId(), 'changed' => array_keys($changes)];
    }

    /**
     * Affiliations from the argument of a tool: a list with one name per institution, as locale => name
     * or as text in the language of the submission.
     *
     * @return Affiliation[]
     */
    public static function affiliations(mixed $value, string $locale): array
    {
        if (!is_array($value) || !array_is_list($value)) {
            throw ToolError::invalid('invalid_argument', '"affiliations" must be a list with one item per institution, e.g. [{"' . $locale . '": "Universitas Gadjah Mada"}].');
        }
        return array_map(function (mixed $item) use ($locale): Affiliation {
            $names = array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', is_array($item) ? $item : [$locale => $item]), fn ($v) => $v !== '');
            if (!isset($names[$locale])) {
                throw ToolError::invalid('invalid_argument', "Each affiliation needs its name in the language of the submission ({$locale}).");
            }
            $affiliation = Repo::affiliation()->newDataObject();
            foreach ($names as $loc => $name) {
                $affiliation->setName($name, (string) $loc);
            }
            return $affiliation;
        }, $value);
    }

    /**
     * What a preview says of a published version. OJS takes changes there too, with a warning of its own;
     * authors never change it (Repository::canEditPublication()).
     */
    public static function publishedWarning(Publication $publication): array
    {
        return (int) $publication->getData('status') === Submission::STATUS_PUBLISHED
            ? ['warning' => 'This version is published: readers see the change at once, and nothing on the article page tells them. For a correction that should stay on record, use create_publication_version.']
            : [];
    }

    /** After metadata or contributors change: the search index, and the DOIs of a published version. */
    public static function metadataChanged(Submission $submission, Publication $publication): void
    {
        event(new MetadataChanged($submission));
        if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED) {
            // Those deposited become stale, as when a version is published.
            Repo::doi()->markStale(Repo::doi()->getDoisForSubmission($submission->getId()));
        }
    }

    /** The version whose contributors change, if the account may edit it. */
    protected static function editableVersion(ToolContext $ctx, Submission $submission): Publication
    {
        $publication = self::publication($ctx, $submission);
        self::requireCanEdit($ctx, $submission);
        return $publication;
    }

    /** @return Author[] in the order of the article */
    protected static function contributors(Publication $publication): array
    {
        return array_values(Repo::author()->getCollector()->filterByPublicationIds([$publication->getId()])->getMany()
            ->sortBy(fn (Author $a) => (int) $a->getData('seq'))->all());
    }

    /** @return string[] */
    protected static function contributorNames(Publication $publication): array
    {
        return array_map(fn (Author $a) => $a->getFullName(false), self::contributors($publication));
    }

    protected static function moveContributor(Publication $publication, int $authorId, int $position): void
    {
        $authors = self::contributors($publication);
        $moved = array_values(array_filter($authors, fn (Author $a) => $a->getId() === $authorId));
        $others = array_values(array_filter($authors, fn (Author $a) => $a->getId() !== $authorId));
        array_splice($others, max(0, $position - 1), 0, $moved);
        Repo::author()->setAuthorsOrder($publication->getId(), $others);
    }

    public static function addContributor(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::editableVersion($ctx, $submission);
        $contributor = AuthorTools::contributorData($args, (string) $submission->getData('locale'));
        $groups = UserGroup::withContextIds([$context->getId()])->withRoleIds([Role::ROLE_ID_AUTHOR])->orderBy('user_group_id')->get();
        $group = $ctx->intArg('userGroupId') === null ? $groups->first() : $groups->first(fn ($g) => (int) $g->id === $ctx->intArg('userGroupId'));
        if (!$group) {
            throw ToolError::invalid('invalid_user_group', 'Not an author group of this journal.');
        }
        foreach (self::contributors($publication) as $author) {
            if (strcasecmp((string) $author->getData('email'), $contributor['data']['email']) === 0) {
                throw ToolError::invalid('already_contributor', "{$author->getFullName(false)} already has this email in this version (contributorId {$author->getId()}): use update_contributor.");
            }
        }
        $affiliations = $contributor['data']['affiliations'] ?? [];
        $data = array_diff_key($contributor['data'], ['affiliations' => 1]) + [
            'publicationId' => $publication->getId(),
            'userGroupId' => (int) $group->id,
            'includeInBrowse' => $ctx->boolArg('includeInBrowse', true),
        ];
        $errors = Repo::author()->validate(null, $data, $submission, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the contributor: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        $plan = [
            'submissionId' => $submission->getId(),
            'publicationId' => $publication->getId(),
            'contributor' => array_diff_key($data, ['publicationId' => 1]) + ['affiliations' => array_map(fn (Affiliation $a) => $a->getName(), $affiliations)],
            'position' => $ctx->intArg('position'),
            'primaryContact' => $ctx->boolArg('primaryContact'),
        ] + self::publishedWarning($publication);
        if (!$ctx->confirmed()) {
            return $ctx->preview("Add a contributor to submission {$submission->getId()}.", $plan);
        }
        $author = Repo::author()->newDataObject($data);
        $author->setAffiliations($affiliations);
        $id = Repo::author()->add($author);
        if ($ctx->intArg('position') !== null) {
            self::moveContributor($publication, $id, $ctx->intArg('position'));
        }
        if ($ctx->boolArg('primaryContact') || !$publication->getData('primaryContactId')) {
            Repo::publication()->edit($publication, ['primaryContactId' => $id]);
        }
        self::metadataChanged($submission, $publication);
        return ['applied' => true, 'contributorId' => $id, 'contributors' => self::contributorNames($publication)];
    }

    public static function removeContributor(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $publication = self::editableVersion($ctx, $submission);
        $author = Repo::author()->get($ctx->requireInt('contributorId'), $publication->getId());
        if (!$author) {
            throw ToolError::notFound('Contributor');
        }
        if (count(self::contributors($publication)) === 1) {
            throw ToolError::invalid('last_contributor', 'This is the only contributor: add the right one first.');
        }
        if ((int) $publication->getData('primaryContactId') === $author->getId()) {
            throw ToolError::invalid('primary_contact', 'This is the primary contact: make another contributor the primary contact first (update_contributor primaryContact=true).');
        }
        $plan = ['submissionId' => $submission->getId(), 'publicationId' => $publication->getId(), 'contributorId' => $author->getId(), 'name' => $author->getFullName(false)] + self::publishedWarning($publication);
        if (!$ctx->confirmed()) {
            return $ctx->preview("Remove {$plan['name']} from the contributors of submission {$submission->getId()}.", $plan);
        }
        Repo::author()->delete($author);
        self::metadataChanged($submission, $publication);
        return ['applied' => true] + $plan + ['contributors' => self::contributorNames($publication)];
    }

    public static function updateContributor(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::editableVersion($ctx, $submission);
        $author = Repo::author()->get($ctx->requireInt('contributorId'), $publication->getId());
        if (!$author) {
            throw ToolError::notFound('Contributor');
        }
        $position = $ctx->intArg('position');
        $primary = $ctx->boolArg('primaryContact');
        $params = [];
        foreach (['givenName', 'familyName', 'preferredPublicName', 'biography', 'competingInterests'] as $field) {
            if (array_key_exists($field, $args)) {
                if (!is_array($args[$field])) {
                    throw ToolError::invalid('invalid_argument', "\"{$field}\" must be an object locale => text.");
                }
                $params[$field] = $args[$field];
            }
        }
        foreach (['email', 'country', 'url'] as $field) {
            if (array_key_exists($field, $args)) {
                $params[$field] = $args[$field] === null ? null : (string) $args[$field];
            }
        }
        if (array_key_exists('includeInBrowse', $args)) {
            $params['includeInBrowse'] = $ctx->boolArg('includeInBrowse');
        }
        $affiliations = array_key_exists('affiliations', $args) ? self::affiliations($args['affiliations'], (string) $submission->getData('locale')) : null;
        if (!$params && $affiliations === null && $position === null && !$primary) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one field to change.');
        }
        $errors = $params ? Repo::author()->validate($author, $params, $submission, $context) : [];
        foreach ($affiliations ?? [] as $affiliation) {
            $affiliation->setAuthorId($author->getId());
            $errors += Repo::affiliation()->validate(null, ['authorId' => $author->getId(), 'name' => $affiliation->getName()], $submission, $context);
        }
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the change: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        $changes = [];
        if ($affiliations !== null) {
            $names = fn (array $list): array => array_values(array_map(fn (Affiliation $a) => $a->getLocalizedName(), $list));
            $changes['affiliations'] = ['before' => $names($author->getAffiliations()), 'after' => $names($affiliations)];
        }
        foreach ($params as $field => $value) {
            $changes[$field] = ['before' => $author->getData($field), 'after' => $value];
        }
        if ($position !== null) {
            $changes['position'] = ['before' => array_search($author->getId(), array_map(fn (Author $a) => $a->getId(), self::contributors($publication)), true) + 1, 'after' => $position];
        }
        if ($primary) {
            $changes['primaryContact'] = ['before' => (int) $publication->getData('primaryContactId') === $author->getId(), 'after' => true];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview("Change contributor {$author->getFullName(false)} of submission {$submission->getId()}.", ['changes' => $changes] + self::publishedWarning($publication));
        }
        if ($affiliations !== null) {
            $author->setAffiliations($affiliations);
        }
        if ($params || $affiliations !== null) {
            Repo::author()->edit($author, $params);
        }
        if ($position !== null) {
            self::moveContributor($publication, $author->getId(), $position);
        }
        if ($primary) {
            Repo::publication()->edit($publication, ['primaryContactId' => $author->getId()]);
        }
        self::metadataChanged($submission, $publication);
        return ['applied' => true, 'contributorId' => $author->getId(), 'changed' => array_keys($changes)];
    }

    public static function publish(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireProduction($ctx, $submission);
        if ((int) $publication->getData('status') === Submission::STATUS_PUBLISHED) {
            throw ToolError::invalid('already_published', 'This version is already published.');
        }

        $issue = null;
        if ($issueId = $ctx->intArg('issueId')) {
            $issue = Repo::issue()->get($issueId, $context->getId());
            if (!$issue) {
                throw ToolError::notFound('Issue');
            }
        } elseif ($publication->getData('issueId')) {
            $issue = Repo::issue()->get((int) $publication->getData('issueId'), $context->getId());
        }
        $datePublished = $ctx->arg('datePublished');
        if ($datePublished !== null && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $datePublished) || !strtotime((string) $datePublished))) {
            throw ToolError::invalid('invalid_argument', '"datePublished" must be a date YYYY-MM-DD.');
        }

        // Check on a copy with the new issue and date, so the preview reports what is missing.
        $candidate = clone $publication;
        if ($issueId) {
            $candidate->setData('issueId', $issueId);
        }
        if ($datePublished) {
            $candidate->setData('datePublished', $datePublished);
        }
        $errors = Repo::publication()->validatePublish($candidate, $submission, (array) $context->getData('supportedSubmissionLocales'), (string) $submission->getData('locale'));
        if ($errors) {
            throw ToolError::invalid('cannot_publish', 'OJS cannot publish this version yet: ' . WorkflowTools::flattenErrors($errors), $errors);
        }

        $scheduled = $issue && !$issue->getData('published');
        $plan = [
            'publicationId' => $publication->getId(),
            'version' => $publication->getData('version'),
            'issue' => $issue ? ['issueId' => $issue->getId(), 'identification' => $issue->getIssueIdentification(), 'published' => (bool) $issue->getData('published')] : null,
            'result' => $scheduled ? 'scheduled (goes online when the issue is published)' : 'published now',
            'datePublished' => $datePublished,
        ];
        if (!$ctx->confirmed()) {
            return $ctx->preview(($scheduled ? 'Schedule' : 'Publish') . " submission {$submission->getId()}" . ($issue ? ' in ' . $issue->getIssueIdentification() : '') . '.', $plan);
        }

        $changes = [];
        if ($issueId) {
            $changes['issueId'] = $issueId;
        }
        if ($datePublished) {
            $changes['datePublished'] = $datePublished;
        }
        if ($changes) {
            Repo::publication()->edit($publication, $changes);
            $publication = Repo::publication()->get($publication->getId());
        }
        Repo::publication()->publish($publication);
        foreach (StageAssignment::withSubmissionIds([$submission->getId()])->get() as $assignment) {
            if ($assignment->userGroup && $assignment->userGroup->roleId === Role::ROLE_ID_AUTHOR) {
                $assignment->canChangeMetadata = 0;
                $assignment->save();
            }
        }
        $publication = Repo::publication()->get($publication->getId());
        return ['applied' => true, 'status' => Formatter::statusName((int) $publication->getData('status')), 'datePublished' => $publication->getData('datePublished')] + $plan;
    }

    public static function unpublish(ToolContext $ctx, array $args): array
    {
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireProduction($ctx, $submission);
        if (!in_array((int) $publication->getData('status'), [Submission::STATUS_PUBLISHED, Submission::STATUS_SCHEDULED], true)) {
            throw ToolError::invalid('not_published', 'This version is not published or scheduled.');
        }
        $plan = ['publicationId' => $publication->getId(), 'version' => $publication->getData('version'), 'status' => Formatter::statusName((int) $publication->getData('status'))];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Unpublish version {$publication->getData('version')} of submission {$submission->getId()}: it leaves the site.", $plan);
        }
        Repo::publication()->unpublish($publication);
        return ['applied' => true] + $plan;
    }

    public static function createVersion(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $submission = $ctx->submission();
        $publication = self::publication($ctx, $submission);
        self::requireProduction($ctx, $submission);
        if ((int) $submission->getCurrentPublication()->getData('status') !== Submission::STATUS_PUBLISHED) {
            throw ToolError::invalid('not_published', 'A new version is created from a published submission; this one is not published.');
        }
        $plan = ['copyOf' => ['publicationId' => $publication->getId(), 'version' => $publication->getData('version')]];
        if (!$ctx->confirmed()) {
            return $ctx->preview("Create a new version of submission {$submission->getId()}; its participants are notified.", $plan);
        }
        $newId = Repo::publication()->version($publication);

        // As PKPSubmissionController::versionPublication().
        $notificationManager = new NotificationManager();
        /** @var NotificationSubscriptionSettingsDAO $subscriptions */
        $subscriptions = DAORegistry::getDAO('NotificationSubscriptionSettingsDAO');
        foreach (Repo::user()->getCollector()->filterByContextIds([$context->getId()])->assignedTo($submission->getId())->getMany() as $user) {
            $notification = $notificationManager->createNotification($user->getId(), Notification::NOTIFICATION_TYPE_SUBMISSION_NEW_VERSION, $context->getId(), Application::ASSOC_TYPE_SUBMISSION, $submission->getId(), Notification::NOTIFICATION_LEVEL_TASK);
            if (!$notification || in_array(Notification::NOTIFICATION_TYPE_SUBMISSION_NEW_VERSION, $subscriptions->getNotificationSubscriptionSettings(NotificationSubscriptionSettingsDAO::BLOCKED_EMAIL_NOTIFICATION_KEY, $user->getId(), $context->getId()))) {
                continue;
            }
            $template = Repo::emailTemplate()->getByKey($context->getId(), PublicationVersionNotify::getEmailTemplateKey());
            $mailable = (new PublicationVersionNotify($context, $submission))
                ->from($context->getData('contactEmail'), $context->getData('contactName'))
                ->recipients([$user])
                ->body($template->getLocalizedData('body'))
                ->subject($template->getLocalizedData('subject'))
                ->allowUnsubscribe($notification);
            Mail::send($mailable);
        }
        $new = Repo::publication()->get($newId);
        return ['applied' => true, 'publicationId' => $newId, 'version' => $new?->getData('version')] + $plan;
    }
}
