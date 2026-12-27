<?php

/**
 * @file plugins/generic/mcpOjs/classes/mcp/Resources.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class Resources
 *
 * @brief MCP resources: the files of submissions and the policies of a journal, for clients that let a
 *  person attach them. Reading one is a call of the tool that gives the same content, so the
 *  credential, the roles of the account, the rate limit and the audit log apply as they do there.
 */

namespace APP\plugins\generic\mcpOjs\classes\mcp;

use APP\plugins\generic\mcpOjs\classes\security\AgentSession;
use APP\plugins\generic\mcpOjs\classes\tools\FileTools;
use APP\plugins\generic\mcpOjs\classes\tools\ToolRegistry;
use APP\plugins\generic\mcpOjs\McpOjsPlugin;
use Closure;
use PKP\context\Context;

class Resources
{
    /** "Resource not found" of the specification. */
    public const NOT_FOUND = -32002;

    /** Submissions looked at for one page of resources/list. */
    public const SUBMISSIONS_PER_PAGE = 10;

    public const FILE_TOOLS = ['list_submissions', 'list_submission_files', 'get_submission_file'];
    public const POLICIES_TOOL = 'get_journal_settings';

    /** Settings that are policies, with their headings, in the order a reader needs them. */
    public const POLICIES = [
        'about' => 'About the journal',
        'authorGuidelines' => 'Author guidelines',
        'submissionChecklist' => 'Submission checklist',
        'reviewGuidelines' => 'Review guidelines',
        'competingInterests' => 'Competing interests',
        'openAccessPolicy' => 'Open access policy',
        'copyrightNotice' => 'Copyright notice',
        'privacyStatement' => 'Privacy statement',
    ];

    /** @param Closure(string, array): array $callTool runs a tool as tools/call does */
    public function __construct(protected AgentSession $session, protected McpOjsPlugin $plugin, protected Closure $callTool)
    {
    }

    public static function fileUri(string $journal, int $submissionId, int $fileId): string
    {
        return "ojs://{$journal}/submissions/{$submissionId}/files/{$fileId}";
    }

    public static function policiesUri(string $journal): string
    {
        return "ojs://{$journal}/policies";
    }

    /** @return ?array{journal: string, submissionId: ?int, fileId: ?int} null when it is no address of ours */
    public static function parse(string $uri): ?array
    {
        if (!preg_match('~^ojs://([A-Za-z0-9][A-Za-z0-9._-]*)/(?:policies|submissions/([1-9]\d{0,9})/files/([1-9]\d{0,9}))$~D', $uri, $m)) {
            return null;
        }
        return ['journal' => $m[1], 'submissionId' => isset($m[2]) ? (int) $m[2] : null, 'fileId' => isset($m[3]) ? (int) $m[3] : null];
    }

    public function templates(): array
    {
        $templates = [];
        if ($this->allows(['get_submission_file'])) {
            $templates[] = [
                'uriTemplate' => 'ojs://{journal}/submissions/{submissionId}/files/{fileId}',
                'name' => 'submission-file',
                'title' => 'File of a submission',
                'description' => 'A manuscript, review file, revision, galley... "journal" is the URL path; the IDs are those of list_submission_files.',
            ];
        }
        if ($this->allows([self::POLICIES_TOOL])) {
            $templates[] = [
                'uriTemplate' => 'ojs://{journal}/policies',
                'name' => 'journal-policies',
                'title' => 'Policies of a journal',
                'description' => 'About, author and review guidelines, submission checklist, competing interests, open access, copyright and privacy.',
                'mimeType' => 'text/markdown',
            ];
        }
        return $templates;
    }

    /**
     * One page: the policies of a journal, then the files of its submissions. Newest first: unlike the
     * last activity, that order stays the same from one page to the next.
     */
    public function list(?string $cursor): array
    {
        $contexts = array_values($this->session->contexts());
        [$index, $offset] = $this->position($cursor);
        if (!isset($contexts[$index])) {
            if ($cursor !== null) {
                throw new JsonRpcError('Invalid cursor.', McpServer::INVALID_PARAMS);
            }
            return ['resources' => []];
        }
        $context = $contexts[$index];
        $resources = [];
        if ($offset === 0 && $this->allows([self::POLICIES_TOOL]) && $this->hasRoleOf(self::POLICIES_TOOL, $context)) {
            $resources[] = [
                'uri' => self::policiesUri($context->getPath()),
                'name' => $context->getPath() . '-policies',
                'title' => $context->getLocalizedName() . ': policies and guidelines',
                'mimeType' => 'text/markdown',
            ];
        }
        $more = false;
        if ($this->allows(self::FILE_TOOLS) && $this->hasRoleOf('get_submission_file', $context)) {
            $page = $this->tool('list_submissions', ['journal' => $context->getPath(), 'orderBy' => 'id', 'orderDirection' => 'DESC', 'count' => self::SUBMISSIONS_PER_PAGE, 'offset' => $offset]);
            foreach ($page['items'] as $submission) {
                $resources = array_merge($resources, $this->files($context, $submission));
            }
            $more = $offset + self::SUBMISSIONS_PER_PAGE < (int) $page['itemsMax'];
        }
        $next = $more ? [$index, $offset + self::SUBMISSIONS_PER_PAGE] : (isset($contexts[$index + 1]) ? [$index + 1, 0] : null);
        return ['resources' => $resources] + ($next ? ['nextCursor' => base64_encode(implode(':', $next))] : []);
    }

    public function read(string $uri): array
    {
        $address = self::parse($uri);
        if (!$address) {
            throw new JsonRpcError("Resource not found: {$uri}", self::NOT_FOUND);
        }
        if ($address['fileId'] === null) {
            $settings = $this->tool(self::POLICIES_TOOL, ['journal' => $address['journal'], 'keys' => array_keys(self::POLICIES)]);
            $context = $this->session->resolveContext($address['journal']);
            return ['contents' => [['uri' => $uri, 'mimeType' => 'text/markdown', 'text' => self::policies($context->getLocalizedName(), $settings)]]];
        }
        $result = $this->tool('get_submission_file', ['journal' => $address['journal'], 'submissionId' => $address['submissionId'], 'fileId' => $address['fileId'], 'format' => 'file'], $blocks);
        $file = $blocks[0]['resource'];
        $content = base64_decode($file['blob']);
        // Text goes as text, which every client can show.
        return ['contents' => [str_starts_with($file['mimeType'], 'text/') && mb_check_encoding($content, 'UTF-8')
            ? ['uri' => $uri, 'mimeType' => $file['mimeType'], 'text' => $content]
            : ['uri' => $uri] + $file]];
    }

    /** The policies as Markdown, in every language the journal has them in. */
    public static function policies(string $journal, array $settings): string
    {
        $out = ["# {$journal}"];
        foreach (self::POLICIES as $key => $heading) {
            $texts = array_filter(array_map(self::plainText(...), array_filter((array) ($settings[$key] ?? []), is_string(...))), fn ($t) => $t !== '');
            foreach ($texts as $locale => $text) {
                $out[] = "## {$heading}" . (count($texts) > 1 ? " ({$locale})" : '') . "\n\n{$text}";
            }
        }
        if (count($out) === 1) {
            $out[] = 'The journal has no policies filled in.';
        }
        return implode("\n\n", $out) . "\n";
    }

    protected static function plainText(string $html): string
    {
        $text = preg_replace(['~<li\b[^>]*>\s*~i', '~<(?:br|/p|/div|/h[1-6]|/li|/ul|/ol|/tr)\b[^>]*>~i'], ["\n- ", "\n"], $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace(['/[ \t\x{00A0}]+/u', '/ ?\n ?/', '/\n{3,}/'], [' ', "\n", "\n\n"], $text));
    }

    /** The files of a submission of the page. The submission was just authorised; the stages are here. */
    protected function files(Context $context, array $submission): array
    {
        $tool = ToolRegistry::get('list_submission_files');
        $ctx = new ToolContext($this->session, $tool, ['journal' => $context->getPath(), 'submissionId' => $submission['submissionId']], $this->plugin);
        try {
            $ctx->context();
            $files = $ctx->asAgent(fn () => FileTools::listFiles($ctx, $ctx->args))['files'];
        } catch (ToolError) {
            return [];
        }
        $title = is_array($submission['title'] ?? null) ? (string) (reset($submission['title']) ?: '') : (string) ($submission['title'] ?? '');
        return array_map(fn (array $file) => array_filter([
            'uri' => self::fileUri($context->getPath(), (int) $submission['submissionId'], (int) $file['fileId']),
            'name' => (string) $file['name'],
            'title' => "#{$submission['submissionId']} " . mb_strimwidth($title, 0, 80, '...') . ": {$file['name']}",
            'description' => "File stage: {$file['fileStage']}",
            'mimeType' => $file['mimetype'] ?? null,
            'size' => $file['size'] ?? null,
        ], fn ($v) => $v !== null && $v !== ''), $files);
    }

    /** @param string[] $tools */
    protected function allows(array $tools): bool
    {
        foreach ($tools as $tool) {
            if (!$this->session->credential->allowsTool($tool)) {
                return false;
            }
        }
        return true;
    }

    protected function hasRoleOf(string $tool, Context $context): bool
    {
        return $this->session->hasAnyRole($context->getId(), ToolRegistry::get($tool)->roles);
    }

    /** @return array{0: int, 1: int} journal and submission a page starts at */
    protected function position(?string $cursor): array
    {
        if ($cursor === null) {
            return [0, 0];
        }
        if (!preg_match('/^(\d{1,6}):(\d{1,9})$/D', (string) base64_decode($cursor, true), $m)) {
            throw new JsonRpcError('Invalid cursor.', McpServer::INVALID_PARAMS);
        }
        return [(int) $m[1], (int) $m[2]];
    }

    protected function tool(string $name, array $args, ?array &$blocks = null): array
    {
        $result = ($this->callTool)($name, $args);
        $data = (array) $result['structuredContent'];
        if ($result['isError']) {
            throw new JsonRpcError(($data['message'] ?? 'The resource cannot be read.') . ' (' . ($data['error'] ?? 'error') . ')', self::NOT_FOUND);
        }
        $blocks = array_slice($result['content'], 1);
        return $data;
    }
}
