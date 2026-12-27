<?php

/**
 * @file plugins/generic/mcpOjs/classes/mcp/McpServer.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class McpServer
 *
 * @brief JSON-RPC 2.0 for the Model Context Protocol: initialize, ping, tools/list and
 *  tools/call, resources (Resources) and prompts (Prompts). Stateless: every request carries the token and
 *  is authorised on its own, so revocation, a disabled account or a lost role apply on the next
 *  request. Every tool call is written to the audit log, refused or failed ones included.
 */

namespace APP\plugins\generic\mcpOjs\classes\mcp;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\mcpOjs\classes\migration\SchemaMigration;
use APP\plugins\generic\mcpOjs\classes\security\AgentSession;
use APP\plugins\generic\mcpOjs\classes\security\AuditLog;
use APP\plugins\generic\mcpOjs\classes\security\Credential;
use APP\plugins\generic\mcpOjs\classes\security\CredentialRepository;
use APP\plugins\generic\mcpOjs\classes\tools\ImpersonationTools;
use APP\plugins\generic\mcpOjs\classes\tools\ToolRegistry;
use APP\plugins\generic\mcpOjs\McpOjsPlugin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;
use PKP\context\Context;
use PKP\user\User;
use Throwable;

class McpServer
{
    /** Protocol revisions this server speaks, newest first. */
    public const PROTOCOL_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const PARSE_ERROR = -32700;
    public const INVALID_REQUEST = -32600;
    public const METHOD_NOT_FOUND = -32601;
    public const INVALID_PARAMS = -32602;
    public const INTERNAL_ERROR = -32603;

    protected AuditLog $audit;
    protected ?AgentSession $session = null;
    protected string $ip = '';
    protected string $userAgent = '';

    public function __construct(protected McpOjsPlugin $plugin, protected ?Context $endpointContext)
    {
        $this->audit = new AuditLog();
    }

    public function handle(Request $request): JsonResponse|Response|StreamedResponse
    {
        $this->ip = Application::get()->getRequest()->getRemoteAddr();
        $this->userAgent = (string) $request->header('User-Agent', '');

        $auth = $this->authenticate($request);
        if ($auth instanceof Response || $auth instanceof JsonResponse) {
            return $auth;
        }
        $this->session = $auth;

        $body = $request->getContent();
        $message = json_decode($body, true);
        if (!is_array($message) || $body === '' || json_last_error() !== JSON_ERROR_NONE) {
            return $this->json($this->error(null, self::PARSE_ERROR, 'Parse error: the body must be a JSON-RPC 2.0 message.'), Response::HTTP_BAD_REQUEST);
        }

        // A single request from a client that accepts an event stream: answered as SSE, with the
        // tool's progress notifications sent while it runs, then the response.
        if (!array_is_list($message) && isset($message['id'], $message['method']) && self::acceptsEventStream($request)) {
            return $this->stream($message);
        }

        $isBatch = array_is_list($message);
        $responses = [];
        foreach ($isBatch ? $message : [$message] as $item) {
            $response = $this->dispatch($item);
            if ($response !== null) {
                $responses[] = $response;
            }
        }

        if (!$responses) {
            // Only notifications or responses: accepted, nothing to answer.
            return response('', Response::HTTP_ACCEPTED);
        }
        return $this->json($isBatch ? $responses : $responses[0]);
    }

    /**
     * Why the tools are off on this OJS (older than the one the plugin is certified on), or null.
     * The session still connects and lists its tools, so the agent gets this text as the error of
     * any tool it calls and can tell the person; an HTTP error would read as a server that is down.
     */
    public static function unsupportedNotice(): ?string
    {
        if (McpOjsPlugin::ojsSupported()) {
            return null;
        }
        return 'The mcpOjs tools are disabled on this site: it runs OJS ' . McpOjsPlugin::ojsVersion()
            . ', older than OJS ' . McpOjsPlugin::MIN_OJS_VERSION . ', the version the plugin is certified on.'
            . ' No tool can read or change anything until the site administrator updates OJS.'
            . ' Tell the person this; do not answer from earlier results, which may be out of date.';
    }

    public static function acceptsEventStream(Request $request): bool
    {
        return str_contains(strtolower((string) $request->header('Accept', '')), 'text/event-stream');
    }

    /** Progress token the client sent with the request (params._meta.progressToken). */
    protected ?string $progressToken = null;

    /** @var null|\Closure(array): void */
    protected ?\Closure $emit = null;

    /** Answer one request as a Server-Sent Events stream (Streamable HTTP transport). */
    protected function stream(array $message): StreamedResponse
    {
        $token = $message['params']['_meta']['progressToken'] ?? null;
        $this->progressToken = is_string($token) || is_int($token) ? (string) $token : null;
        return new StreamedResponse(function () use ($message) {
            while (ob_get_level() > 0) {
                ob_end_flush();
            }
            $this->emit = function (array $payload): void {
                echo "event: message\n";
                echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n\n";
                flush();
            };
            $response = $this->dispatch($message);
            if ($response !== null) {
                ($this->emit)($response);
            }
        }, Response::HTTP_OK, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }

    /** notifications/progress for the request being streamed. */
    protected function sendProgress(float $done, ?float $total, ?string $message): void
    {
        if (!$this->emit || $this->progressToken === null) {
            return;
        }
        ($this->emit)(['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => array_filter([
            'progressToken' => is_numeric($this->progressToken) ? (int) $this->progressToken : $this->progressToken,
            'progress' => $done,
            'total' => $total,
            'message' => $message !== null ? mb_substr($message, 0, 200) : null,
        ], fn ($v) => $v !== null)]);
    }

    /** The token of the request: Authorization: Bearer, or the X-MCP-Token header for hosts that strip Authorization. */
    public static function tokenOf(Request $request): ?string
    {
        $header = (string) ($request->header('Authorization')
            ?? $request->server('REDIRECT_HTTP_AUTHORIZATION')
            ?? self::rawAuthorizationHeader()
            ?? '');
        foreach (explode(',', $header) as $clause) {
            $parts = preg_split('/\s+/', trim($clause));
            if (count($parts) === 2 && strcasecmp($parts[0], 'Bearer') === 0) {
                return $parts[1];
            }
        }
        $fallback = trim((string) $request->header('X-MCP-Token', ''));
        return $fallback !== '' ? $fallback : null;
    }

    /**
     * Under mod_php, PHP leaves a Bearer Authorization header out of $_SERVER; Apache still has
     * it in the raw request headers.
     */
    protected static function rawAuthorizationHeader(): ?string
    {
        $headers = function_exists('getallheaders') ? getallheaders() : (function_exists('apache_request_headers') ? apache_request_headers() : []);
        foreach ((array) $headers as $name => $value) {
            if (strcasecmp((string) $name, 'Authorization') === 0) {
                return (string) $value;
            }
        }
        return null;
    }

    protected function authenticate(Request $request): AgentSession|JsonResponse
    {
        try {
            SchemaMigration::ensureUpToDate();
        } catch (Throwable $e) {
            error_log('mcpOjs: schema update check failed: ' . $e->getMessage());
        }
        $token = self::tokenOf($request);
        $repository = new CredentialRepository();
        $credential = $token !== null ? $repository->findByToken($token) : null;

        $reason = match (true) {
            $token === null => 'missing_token',
            $credential === null => 'invalid_token',
            $credential->isRevoked() => 'revoked',
            $credential->isExpired() => 'expired',
            default => null,
        };

        $user = null;
        if ($reason === null) {
            $user = Repo::user()->get($credential->userId, true);
            if (!$user || $user->getDisabled()) {
                $reason = 'account_disabled';
            }
        }

        if ($reason !== null) {
            $this->audit->log([
                'event' => AuditLog::EVENT_AUTH,
                'result' => AuditLog::RESULT_UNAUTHENTICATED,
                'errorCode' => $reason,
                'credentialId' => $credential?->id,
                'userId' => $credential?->userId,
                'contextId' => $this->endpointContext?->getId(),
                'ip' => $this->ip,
                'userAgent' => $this->userAgent,
            ]);
            return response()->json(
                $this->error(null, self::INVALID_REQUEST, 'Unauthorized: ' . str_replace('_', ' ', $reason) . '.'),
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer realm="MCP OJS", error="invalid_token"']
            );
        }

        $repository->touch($credential, $this->ip);
        return $this->openSession($credential, $user);
    }

    /**
     * The session of a credential now: its owner, or the account of the active Login As session.
     * When that session is over, the owner's session is returned but callTool() refuses to work
     * with it until the agent says which account it wants (see Credential::lapsedActAsUserId()).
     */
    protected function openSession(Credential $credential, User $owner): AgentSession
    {
        $ownerSession = new AgentSession($credential, $owner, $this->plugin, $this->endpointContext, $owner);
        $actAsId = $credential->activeActAsUserId();
        if ($actAsId === null) {
            return $ownerSession;
        }
        $target = Repo::user()->get($actAsId, true);
        $errorCode = 'not_found';
        if ($target) {
            try {
                $ownerSession->validateImpersonationTarget($target);
                return $ownerSession->withActingUser($target);
            } catch (ToolError $e) {
                $errorCode = $e->errorCode;
            }
        }

        $repository = new CredentialRepository();
        if ($repository->lapseActAs($credential->id, $actAsId)) {
            $this->audit->log([
                'event' => AuditLog::EVENT_IMPERSONATION_STOP,
                'result' => AuditLog::RESULT_SUCCESS,
                'errorCode' => $errorCode,
                'credentialId' => $credential->id,
                'userId' => $credential->userId,
                'actingUserId' => $actAsId,
                'contextId' => $this->endpointContext?->getId(),
                'message' => 'Login As session ended: the target account can no longer be used.',
                'ip' => $this->ip,
                'userAgent' => $this->userAgent,
            ]);
        }
        return new AgentSession($repository->get($credential->id), $owner, $this->plugin, $this->endpointContext, $owner);
    }

    /** logout_as always works while there is a Login As session to end, even if the owner lost the role to start one. */
    protected function endsLoginAs(string $tool): bool
    {
        return $tool === 'logout_as' && $this->session->credential->actAsUserId !== null;
    }

    protected function dispatch(mixed $message): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
            return $this->error(null, self::INVALID_REQUEST, 'Invalid request: not a JSON-RPC 2.0 message.');
        }
        $hasId = array_key_exists('id', $message);
        $id = $message['id'] ?? null;
        $method = $message['method'] ?? null;

        if (!is_string($method)) {
            // A response from the client (we never send requests to it) or garbage.
            return $hasId && !isset($message['result']) && !isset($message['error'])
                ? $this->error($id, self::INVALID_REQUEST, 'Invalid request: method missing.')
                : null;
        }
        if (!$hasId) {
            // Notifications (initialized, cancelled...): nothing to answer.
            return null;
        }

        $params = is_array($message['params'] ?? null) ? $message['params'] : [];
        try {
            return match ($method) {
                'initialize' => $this->result($id, $this->initialize($params)),
                'ping' => $this->result($id, new \stdClass()),
                'tools/list' => $this->result($id, ['tools' => $this->listTools()]),
                'tools/call' => $this->result($id, $this->callTool($params)),
                'resources/list' => $this->result($id, $this->resources()->list(isset($params['cursor']) ? (string) $params['cursor'] : null)),
                'resources/templates/list' => $this->result($id, ['resourceTemplates' => $this->resources()->templates()]),
                'resources/read' => $this->result($id, $this->resources()->read(is_string($params['uri'] ?? null) ? $params['uri'] : '')),
                'prompts/list' => $this->result($id, ['prompts' => (new Prompts($this->session))->list()]),
                'prompts/get' => $this->result($id, (new Prompts($this->session))->get($params['name'] ?? null, $params['arguments'] ?? [])),
                default => $this->error($id, self::METHOD_NOT_FOUND, "Method not found: {$method}"),
            };
        } catch (JsonRpcError $e) {
            return $this->error($id, $e->getCode(), $e->getMessage());
        } catch (Throwable $e) {
            error_log('mcpOjs: ' . $e);
            return $this->error($id, self::INTERNAL_ERROR, 'Internal error.');
        }
    }

    protected function resources(): Resources
    {
        return new Resources($this->session, $this->plugin, fn (string $name, array $args): array => $this->callTool(['name' => $name, 'arguments' => $args]));
    }

    protected function initialize(array $params): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');
        $journals = array_map(fn (Context $c) => $c->getPath() . ' (' . $c->getLocalizedName() . ')', $this->session->contexts());
        $instructions = 'Editorial tools of Open Journal Systems, acting as the OJS account "' . $this->session->user->getUsername()
            . '" and limited to what that account may do. Journals: ' . ($journals ? implode('; ', $journals) : 'none available now') . '. '
            . 'Pass "journal" (URL path) when there is more than one. Start with '
            . ($this->session->credential->allowsTool('get_my_tasks') ? 'get_my_tasks (what needs attention now), ' : '') . 'list_journals or list_submissions.';
        if ($this->session->isImpersonating()) {
            $instructions .= ' Currently acting as "' . $this->session->user->getUsername() . '" via Login As (credential owner: "' . $this->session->ownerUser->getUsername() . '").';
        }
        if ($this->session->credential->lapsedActAsUserId() !== null) {
            $instructions .= ' The last Login As session is over: call logout_as (back to the credential owner) or login_as before any other tool.';
        }
        if ($this->session->ownerCanImpersonate()) {
            $instructions .= ' Login As is enabled on this credential: use login_as/logout_as/whoami or pass per-call "actAs" (user ID or username) to act as reviewers, authors, or other editors.';
        }
        if (($notice = self::unsupportedNotice()) !== null) {
            $instructions = $notice . ' ' . $instructions;
        }
        if ($this->session->credential->confirmWrites) {
            $instructions .= ' Tools that change OJS (decisions, assignments, emails, publication) first return a preview: show it to the person and repeat the call with confirm=true only after they approve.';
        }
        return [
            'protocolVersion' => in_array($requested, self::PROTOCOL_VERSIONS, true) ? $requested : self::PROTOCOL_VERSIONS[0],
            'capabilities' => [
                'tools' => ['listChanged' => false],
                'resources' => ['listChanged' => false, 'subscribe' => false],
                'prompts' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'mcp-ojs',
                'title' => 'MCP OJS',
                'version' => $this->plugin->getCurrentVersion()?->getVersionString() ?? '',
            ],
            'instructions' => $instructions,
        ];
    }

    /**
     * Tools the credential allows and the account could use in at least one of its journals.
     * Discovery is a convenience: every call is authorised again.
     */
    protected function listTools(): array
    {
        $allowImpersonation = $this->session->ownerCanImpersonate();
        $roles = [];
        if ($allowImpersonation) {
            $roles = AgentSession::ACTIVE_ROLES;
        } else {
            foreach ($this->session->contexts() as $context) {
                $roles = array_merge($roles, $this->session->rolesIn($context->getId()));
            }
        }
        $tools = [];
        foreach (ToolRegistry::all() as $tool) {
            if ($this->endsLoginAs($tool->name)) {
                $tools[] = $tool->toMcp($this->session->credential->confirmWrites, $allowImpersonation);
                continue;
            }
            if (!$allowImpersonation && in_array($tool->name, ['login_as', 'logout_as'], true)) {
                continue;
            }
            if ($this->session->credential->allowsTool($tool->name) && array_intersect($tool->roles, $roles)
                && ($tool->plugin === null || $this->pluginOnInAnyJournal($tool->plugin))) {
                $tools[] = $tool->toMcp($this->session->credential->confirmWrites, $allowImpersonation);
            }
        }
        return $tools;
    }

    /** A bridged plugin is on in at least one journal of the session. */
    protected function pluginOnInAnyJournal(string $folder): bool
    {
        foreach ($this->session->contexts() as $context) {
            if (\APP\plugins\generic\mcpOjs\classes\tools\bridges\BridgeRegistry::pluginEnabled($folder, $context->getId())) {
                return true;
            }
        }
        return false;
    }

    protected function callTool(array $params): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if (!is_string($name) || !is_array($args)) {
            throw new JsonRpcError('Invalid params: "name" (string) and "arguments" (object) expected.', self::INVALID_PARAMS);
        }
        $started = microtime(true);
        $credential = $this->session->credential;
        $tool = ToolRegistry::get($name);
        $activeSession = $this->session;
        $callSession = $activeSession;
        $toolArgs = $args;
        $ctx = null;

        $entry = [
            'event' => AuditLog::EVENT_TOOL,
            'tool' => $name,
            'credentialId' => $credential->id,
            'userId' => $credential->userId,
            'actingUserId' => $activeSession->isImpersonating() ? $activeSession->user->getId() : null,
            'contextId' => $this->endpointContext?->getId(),
            'details' => $args,
            'ip' => $this->ip,
            'userAgent' => $this->userAgent,
        ];

        try {
            if (!$tool) {
                throw new JsonRpcError("Unknown tool: {$name}", self::INVALID_PARAMS);
            }
            if (($notice = self::unsupportedNotice()) !== null) {
                throw new ToolError('ojs_unsupported', $notice);
            }
            if (!$credential->allowsTool($tool->name) && !$this->endsLoginAs($tool->name)) {
                throw ToolError::denied('tool_not_allowed', "The tool {$tool->name} is not enabled for this credential.");
            }
            $limit = $this->plugin->getRateLimit();
            if ($limit > 0 && $this->audit->countRecentCalls($credential->id, 60) >= $limit) {
                throw new ToolError('rate_limited', "Rate limit of {$limit} tool calls per minute reached for this credential. Try again shortly.", AuditLog::RESULT_LIMITED);
            }

            if (!$tool->asOwner && array_key_exists('actAs', $args) && $args['actAs'] !== null && $args['actAs'] !== '') {
                $ownerSession = $activeSession->asOwner();
                $ownerSession->requireImpersonation();
                $target = ImpersonationTools::resolveTargetUser($args['actAs']);
                $ownerSession->validateImpersonationTarget($target);
                $callSession = $ownerSession->withActingUser($target);
                unset($toolArgs['actAs']);
                $entry['actingUserId'] = $callSession->isImpersonating() ? $callSession->user->getId() : null;
            } elseif ($tool->asOwner) {
                // Keep activeSession on ToolContext so whoami sees both ownerUser and active acting user.
                $callSession = $activeSession;
                unset($toolArgs['actAs']);
            } elseif ($credential->lapsedActAsUserId() !== null) {
                // Never fall back to the owner in silence: the agent believes it is someone else.
                $entry['actingUserId'] = $credential->lapsedActAsUserId();
                throw ToolError::denied('impersonation_expired', 'Nothing was done: the Login As session of this credential is over (it expired, or the target account can no longer be used). Call logout_as to work as the credential owner, or login_as to act as a user again.');
            }

            $ctx = new ToolContext($callSession, $tool, $toolArgs, $this->plugin);
            if ($this->emit && $this->progressToken !== null) {
                $ctx->progressSink = $this->sendProgress(...);
                $ctx->progress(0, null, "Running {$tool->name}");
            }

            if ($tool->asOwner) {
                $ownerSession = $activeSession->asOwner();
                $hasRole = $this->endsLoginAs($tool->name)
                    || $ownerSession->ownerIsSiteAdmin() && in_array(\PKP\security\Role::ROLE_ID_SITE_ADMIN, $tool->roles, true);
                if (!$hasRole) {
                    foreach ($ownerSession->contexts() as $ownerContext) {
                        if (array_intersect($ownerSession->ownerRolesIn($ownerContext->getId()), $tool->roles)) {
                            $hasRole = true;
                            break;
                        }
                    }
                }
                if (!$hasRole) {
                    throw ToolError::denied('role_required', "The tool {$tool->name} needs a role the credential owner does not have.");
                }
            } elseif ($tool->needsJournal) {
                $context = $ctx->context();
                $entry['contextId'] = $context->getId();
                $callSession->requireRoles($context, $tool->roles, "The tool {$tool->name}");
                if ($tool->plugin !== null && !\APP\plugins\generic\mcpOjs\classes\tools\bridges\BridgeRegistry::pluginEnabled($tool->plugin, $context->getId())) {
                    throw ToolError::invalid('plugin_not_enabled', "The tool {$tool->name} needs the plugin {$tool->plugin}, which is not installed or not on in this journal.");
                }
            } else {
                $hasRole = false;
                foreach ($callSession->contexts() as $c) {
                    if ($callSession->hasAnyRole($c->getId(), $tool->roles)) {
                        $hasRole = true;
                        break;
                    }
                }
                if (!$hasRole && $callSession->contexts()) {
                    throw ToolError::denied('role_required', "The tool {$tool->name} needs a role the account does not have.");
                }
            }

            $data = $ctx->asAgent(function () use ($tool, $ctx) {
                if (!$tool->write) {
                    return ($tool->handler)($ctx, $ctx->args);
                }
                return DB::transaction(fn () => ($tool->handler)($ctx, $ctx->args));
            });

            if (isset($data['_auditEvent'])) {
                $entry['event'] = $data['_auditEvent'];
                $entry['actingUserId'] = $data['_auditActingUserId'];
                unset($data['_auditEvent'], $data['_auditActingUserId']);
                // The account changed: the next messages of a JSON-RPC batch run as the new one.
                $this->session = $this->openSession((new CredentialRepository())->get($credential->id), $activeSession->ownerUser);
            }

            $entry['result'] = ($data['preview'] ?? false) ? AuditLog::RESULT_PREVIEW : AuditLog::RESULT_SUCCESS;
            $result = $this->toolResult($data, false);
        } catch (JsonRpcError $e) {
            $entry['result'] = AuditLog::RESULT_INVALID;
            $entry['errorCode'] = 'unknown_tool';
            $this->finish($entry, $ctx, $started);
            throw $e;
        } catch (ToolError $e) {
            $entry['result'] = $e->result;
            $entry['errorCode'] = $e->errorCode;
            $entry['message'] = $e->getMessage();
            $result = $this->toolResult(['error' => $e->errorCode, 'message' => $e->getMessage()] + ($e->data ? ['details' => $e->data] : []), true);
        } catch (Throwable $e) {
            if ($tool?->plugin !== null && str_contains($e->getMessage(), 'Base table or view not found')) {
                $e = new ToolError('plugin_not_set_up', "The plugin {$tool->plugin} is installed but its tables are missing: turn it off and on again in the plugins list (or upgrade it) so it creates them.");
                $entry['result'] = AuditLog::RESULT_ERROR;
                $entry['errorCode'] = $e->errorCode;
                $entry['message'] = $e->getMessage();
                $result = $this->toolResult(['error' => $e->errorCode, 'message' => $e->getMessage()], true);
                $this->finish($entry, $ctx, $started);
                return $result;
            }
            error_log('mcpOjs: tool ' . $name . ' failed: ' . $e);
            $entry['result'] = AuditLog::RESULT_ERROR;
            $entry['errorCode'] = 'exception';
            $entry['message'] = get_class($e);
            $result = $this->toolResult(['error' => 'internal_error', 'message' => 'The tool failed inside OJS. The administrator can find the details in the server error log.'], true);
        }

        $this->finish($entry, $ctx, $started);
        return $result;
    }

    protected function finish(array $entry, ?ToolContext $ctx, float $started): void
    {
        if ($ctx) {
            $entry['contextId'] = $ctx->context?->getId() ?? $entry['contextId'];
            $entry['submissionId'] = $ctx->submissionId;
        }
        $entry['durationMs'] = (int) round((microtime(true) - $started) * 1000);
        $this->audit->log($entry);
    }

    /**
     * A tool result: the data as text (every client reads it) and as structured content. Content
     * blocks the tool passes in "_mcpContent" (a file) follow the text, and only there.
     */
    protected function toolResult(array $data, bool $isError): array
    {
        $blocks = $data['_mcpContent'] ?? [];
        unset($data['_mcpContent']);
        return [
            'content' => [[
                'type' => 'text',
                'text' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE),
            ], ...$blocks],
            'structuredContent' => (object) $data,
            'isError' => $isError,
        ];
    }

    protected function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    protected function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }

    protected function json(array $payload, int $status = Response::HTTP_OK): JsonResponse
    {
        return response()->json($payload, $status, [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
