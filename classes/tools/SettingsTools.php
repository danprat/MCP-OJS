<?php

/**
 * @file plugins/generic/mcpOjs/classes/tools/SettingsTools.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class SettingsTools
 *
 * @brief Journal settings for managers: reading and changing a fixed list of settings (texts
 *  of the journal, policies, guidelines, contact, ISSN, review defaults, license, submissions on
 *  or off, languages of submissions) through the core's context service (validate() then edit(), as the settings forms),
 *  and creating or changing sections.
 */

namespace APP\plugins\generic\mcpOjs\classes\tools;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolContext;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolDefinition;
use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use PKP\context\Context;
use PKP\facades\Locale;
use PKP\services\interfaces\EntityWriteInterface;

class SettingsTools
{
    /** Multilingual texts (HTML where OJS allows it). */
    public const TEXT_SETTINGS = ['name', 'acronym', 'abbreviation', 'description', 'about', 'authorGuidelines', 'submissionChecklist', 'copyrightNotice', 'privacyStatement', 'openAccessPolicy', 'reviewGuidelines', 'competingInterests', 'contactAffiliation', 'beginSubmissionHelp', 'searchDescription'];

    /** Other settings and their JSON types. */
    public const VALUE_SETTINGS = [
        'contactName' => 'string', 'contactEmail' => 'string', 'contactPhone' => 'string',
        'supportName' => 'string', 'supportEmail' => 'string', 'supportPhone' => 'string',
        'onlineIssn' => 'string', 'printIssn' => 'string', 'publisherInstitution' => 'string', 'mailingAddress' => 'string', 'country' => 'string',
        'numWeeksPerResponse' => 'integer', 'numWeeksPerReview' => 'integer', 'defaultReviewMode' => 'integer',
        'restrictReviewerFileAccess' => 'boolean', 'reviewerAccessKeysEnabled' => 'boolean', 'notifyAllAuthors' => 'boolean',
        'licenseUrl' => 'string', 'copyrightHolderType' => 'string', 'copyrightYearBasis' => 'string',
        'enableDois' => 'boolean', 'doiPrefix' => 'string',
        'disableSubmissions' => 'boolean', 'enableAnnouncements' => 'boolean', 'itemsPerPage' => 'integer', 'emailSignature' => 'string',
    ];

    /** Languages of submissions: argument => setting of the context. */
    public const LOCALE_SETTINGS = [
        'submissionLocales' => 'supportedSubmissionLocales',
        'submissionMetadataLocales' => 'supportedSubmissionMetadataLocales',
        'defaultSubmissionLocale' => 'supportedDefaultSubmissionLocale',
    ];

    /** @return ToolDefinition[] */
    public static function definitions(): array
    {
        $settings = [];
        foreach (self::TEXT_SETTINGS as $key) {
            $settings[$key] = ['type' => 'object', 'additionalProperties' => ['type' => 'string'], 'description' => 'locale => text.'];
        }
        foreach (self::VALUE_SETTINGS as $key => $type) {
            $settings[$key] = ['type' => $type];
        }
        $settings['defaultReviewMode']['description'] = '1 anonymous reviewer, 2 double anonymous, 3 open.';
        $settings['copyrightHolderType']['description'] = 'author, context or other.';
        $settings['copyrightYearBasis']['description'] = 'issue or submission.';
        $settings['doiPrefix']['description'] = 'DOI prefix of the journal, e.g. 10.12345.';
        $settings['submissionLocales'] = ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'All the languages authors may submit in, e.g. ["en", "id"]; one left out is closed to new submissions. The language of the website is not changed.'];
        $settings['submissionMetadataLocales'] = ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'All the languages titles, abstracts and keywords can be given in. The languages of submissions are always added.'];
        $settings['defaultSubmissionLocale'] = ['type' => 'string', 'description' => 'Language a new submission starts in, e.g. id. Added to the languages of submissions.'];
        $section = [
            'title' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'abbrev' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'policy' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'identifyType' => ['type' => 'object', 'additionalProperties' => ['type' => 'string']],
            'isInactive' => ['type' => 'boolean', 'description' => 'Closed to new submissions.'],
            'editorRestricted' => ['type' => 'boolean', 'description' => 'Only editors can submit.'],
            'metaReviewed' => ['type' => 'boolean', 'description' => 'Peer reviewed.'],
            'metaIndexed' => ['type' => 'boolean'],
            'abstractsNotRequired' => ['type' => 'boolean'],
            'hideTitle' => ['type' => 'boolean'],
            'hideAuthor' => ['type' => 'boolean'],
            'wordCount' => ['type' => 'integer', 'description' => 'Abstract word limit (0: none).'],
            'reviewFormId' => ['type' => 'integer'],
        ];
        return [
            new ToolDefinition(
                'get_journal_settings',
                'Journal settings (full)',
                'The editable settings of the journal: names and description, about, author and review guidelines, submission checklist, policies (copyright, privacy, open access, competing interests), contact and support, ISSN, publisher, review defaults, license, whether submissions are open, languages of submissions.',
                'settings',
                ['properties' => ['keys' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Only these settings.']]],
                ToolRegistry::MANAGERS,
                self::getSettings(...),
            ),
            new ToolDefinition(
                'update_journal_settings',
                'Change journal settings',
                'Change settings of the journal, also the languages of submissions (only the keys given; multilingual texts replace the given locales). Validated by OJS as in the settings forms.',
                'settings',
                ['properties' => $settings],
                ToolRegistry::MANAGERS,
                self::updateSettings(...),
                write: true,
            ),
            new ToolDefinition(
                'create_section',
                'Create section',
                'Create a section of the journal.',
                'settings',
                ['properties' => $section, 'required' => ['title', 'abbrev']],
                ToolRegistry::MANAGERS,
                self::createSection(...),
                write: true,
            ),
            new ToolDefinition(
                'update_section',
                'Change section',
                'Change a section (sectionId from get_journal): titles, policy, open or closed to submissions, peer review, abstract word limit.',
                'settings',
                ['properties' => ['sectionId' => ['type' => 'integer']] + $section, 'required' => ['sectionId']],
                ToolRegistry::MANAGERS,
                self::updateSection(...),
                write: true,
            ),
        ];
    }

    public static function getSettings(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $keys = array_merge(self::TEXT_SETTINGS, array_keys(self::VALUE_SETTINGS), array_keys(self::LOCALE_SETTINGS));
        $only = array_values(array_intersect($keys, (array) $ctx->arg('keys', [])));
        $out = ['journal' => $context->getPath()];
        foreach ($only ?: $keys as $key) {
            $value = $context->getData(self::LOCALE_SETTINGS[$key] ?? $key);
            $out[$key] = in_array($key, self::TEXT_SETTINGS, true) ? Formatter::multilingual($value) : $value;
        }
        return array_filter($out, fn ($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** The settings of the arguments, typed, or an error naming an unknown key. */
    protected static function params(array $args, array $textKeys, array $valueKeys, array $ignore = ['journal', 'confirm']): array
    {
        $params = [];
        foreach ($args as $key => $value) {
            if (in_array($key, $ignore, true)) {
                continue;
            }
            if (in_array($key, $textKeys, true)) {
                if (!is_array($value)) {
                    throw ToolError::invalid('invalid_argument', "\"{$key}\" must be an object locale => text.");
                }
                $params[$key] = array_map(fn ($v) => $v === null ? null : (string) $v, $value);
            } elseif (isset($valueKeys[$key])) {
                $params[$key] = $value === null ? null : match ($valueKeys[$key]) {
                    'integer' => (int) $value,
                    'boolean' => filter_var($value, FILTER_VALIDATE_BOOLEAN),
                    default => (string) $value,
                };
            } else {
                throw ToolError::invalid('unknown_setting', "\"{$key}\" cannot be changed with this tool.");
            }
        }
        if (!$params) {
            throw ToolError::invalid('nothing_to_change', 'Pass at least one setting to change.');
        }
        return $params;
    }

    /**
     * The settings behind the language arguments, consistent with each other as the languages tables
     * of the website settings keep them.
     */
    protected static function localeParams(Context $context, array $args): array
    {
        $given = array_intersect_key($args, self::LOCALE_SETTINGS);
        if (!$given) {
            return [];
        }
        $check = function (mixed $locale): string {
            if (!is_string($locale) || !Locale::isLocaleValid($locale)) {
                throw ToolError::invalid('invalid_locale', 'Not a language code of OJS: ' . mb_substr(is_scalar($locale) ? (string) $locale : gettype($locale), 0, 32) . '. Use e.g. en, id, pt_BR.');
            }
            return $locale;
        };
        $list = function (string $key) use ($given, $check, $context): array {
            if (!array_key_exists($key, $given)) {
                return (array) $context->getData(self::LOCALE_SETTINGS[$key]);
            }
            if (!is_array($given[$key]) || !$given[$key]) {
                throw ToolError::invalid('invalid_argument', "\"{$key}\" must be a list with at least one language code.");
            }
            return array_map($check, array_values($given[$key]));
        };
        $sorted = function (array ...$lists): array {
            $all = array_values(array_unique(array_merge(...$lists)));
            sort($all);
            return $all;
        };
        $submission = $list('submissionLocales');
        $default = $context->getSupportedDefaultSubmissionLocale();
        if (array_key_exists('defaultSubmissionLocale', $given)) {
            $default = $check($given['defaultSubmissionLocale']);
            $submission[] = $default;
        } elseif (!in_array($default, $submission, true)) {
            throw ToolError::invalid('default_locale_left_out', "\"{$default}\" is the default language of submissions: keep it in the list, or pass another defaultSubmissionLocale.");
        }
        $submission = $sorted($submission);
        $metadata = $sorted($list('submissionMetadataLocales'), $submission);
        return [
            'supportedSubmissionLocales' => $submission,
            'supportedSubmissionMetadataLocales' => $metadata,
            'supportedDefaultSubmissionLocale' => $default,
            'supportedAddedSubmissionLocales' => $sorted($context->getSupportedAddedSubmissionLocales(), $metadata),
        ];
    }

    public static function updateSettings(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $localeParams = self::localeParams($context, $args);
        $others = array_diff_key($args, self::LOCALE_SETTINGS);
        $params = $localeParams && !array_diff_key($others, ['journal' => 1, 'confirm' => 1]) ? [] : self::params($others, self::TEXT_SETTINGS, self::VALUE_SETTINGS);
        $service = app()->get('context');
        // Not the languages: validate() only takes those installed on the site, while the submission
        // languages table takes any OJS knows. localeParams() checked them the same way.
        $errors = $service->validate(EntityWriteInterface::VALIDATE_ACTION_EDIT, $params, $context->getSupportedFormLocales(), $context->getPrimaryLocale());
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the settings: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        $changes = [];
        foreach ($params as $key => $value) {
            $changes[$key] = ['before' => $context->getData($key), 'after' => $value];
        }
        foreach ($localeParams ? self::LOCALE_SETTINGS : [] as $key => $setting) {
            if (array_key_exists($key, $args) || $context->getData($setting) != $localeParams[$setting]) {
                $changes[$key] = ['before' => $context->getData($setting), 'after' => $localeParams[$setting]];
            }
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change the journal settings ' . implode(', ', array_keys($changes)) . '.', ['changes' => $changes]);
        }
        // Multilingual values merge into the other locales, as the settings forms send them.
        foreach (self::TEXT_SETTINGS as $key) {
            if (isset($params[$key])) {
                $params[$key] = array_merge((array) $context->getData($key), $params[$key]);
            }
        }
        $request = Application::get()->getRequest();
        $known = array_merge((array) $context->getSupportedSubmissionMetadataLocales(), (array) $context->getSupportedFormLocales());
        $context = $service->edit($context, $params + $localeParams, $request);
        // The default texts and email templates of a new language, as OJS does. Not for a language the
        // settings forms already have: its texts may have been changed.
        foreach (array_diff($localeParams['supportedSubmissionMetadataLocales'] ?? [], $known) as $locale) {
            $context = $service->restoreLocaleDefaults($context, $request, $locale);
        }
        return ['applied' => true, 'changed' => array_keys($changes)];
    }

    protected static function sectionParams(array $args): array
    {
        $text = ['title', 'abbrev', 'policy', 'identifyType'];
        $values = ['isInactive' => 'boolean', 'editorRestricted' => 'boolean', 'metaReviewed' => 'boolean', 'metaIndexed' => 'boolean', 'abstractsNotRequired' => 'boolean', 'hideTitle' => 'boolean', 'hideAuthor' => 'boolean', 'wordCount' => 'integer', 'reviewFormId' => 'integer'];
        return self::params($args, $text, $values, ['journal', 'confirm', 'sectionId']);
    }

    public static function createSection(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $params = self::sectionParams($args) + ['contextId' => $context->getId(), 'metaReviewed' => true, 'metaIndexed' => true, 'sequence' => REALLY_BIG_NUMBER];
        $errors = Repo::section()->validate(null, $params, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the section: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Create the section "' . Formatter::localized($params['title']) . '".', $params);
        }
        $id = Repo::section()->add(Repo::section()->newDataObject($params));
        return ['applied' => true, 'sectionId' => $id];
    }

    public static function updateSection(ToolContext $ctx, array $args): array
    {
        $context = $ctx->context();
        $section = Repo::section()->get($ctx->requireInt('sectionId'), $context->getId());
        if (!$section) {
            throw ToolError::notFound('Section');
        }
        $params = self::sectionParams($args);
        foreach (['title', 'abbrev', 'policy', 'identifyType'] as $key) {
            if (isset($params[$key])) {
                $params[$key] = array_merge((array) $section->getData($key), $params[$key]);
            }
        }
        $errors = Repo::section()->validate($section, $params, $context);
        if ($errors) {
            throw ToolError::invalid('validation_failed', 'OJS refused the change: ' . WorkflowTools::flattenErrors($errors), $errors);
        }
        $changes = [];
        foreach ($params as $key => $value) {
            $changes[$key] = ['before' => $section->getData($key), 'after' => $value];
        }
        if (!$ctx->confirmed()) {
            return $ctx->preview('Change the section "' . $section->getLocalizedTitle() . '".', ['changes' => $changes]);
        }
        Repo::section()->edit($section, $params);
        return ['applied' => true, 'sectionId' => $section->getId(), 'changed' => array_keys($changes)];
    }
}
