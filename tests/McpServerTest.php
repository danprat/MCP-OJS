<?php

/**
 * @file plugins/generic/mcpOjs/tests/McpServerTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class McpServerTest
 *
 * @brief Where the server finds the token of a request.
 */

namespace APP\plugins\generic\mcpOjs\tests;

use APP\plugins\generic\mcpOjs\classes\mcp\McpServer;
use APP\plugins\generic\mcpOjs\classes\mcp\Prompts;
use APP\plugins\generic\mcpOjs\classes\mcp\Resources;
use APP\plugins\generic\mcpOjs\classes\tools\SettingsTools;
use APP\plugins\generic\mcpOjs\classes\tools\ToolRegistry;
use APP\plugins\generic\mcpOjs\classes\tools\WorkflowTools;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(McpServer::class)]
class McpServerTest extends PKPTestCase
{
    protected function request(array $headers): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        return Request::create('/index.php/index/api/v1/mcp', 'POST', [], [], [], $server);
    }

    public function testBearerToken(): void
    {
        $this->assertSame('abc', McpServer::tokenOf($this->request(['Authorization' => 'Bearer abc'])));
        $this->assertSame('abc', McpServer::tokenOf($this->request(['Authorization' => 'bearer abc'])));
        $this->assertSame('abc', McpServer::tokenOf($this->request(['Authorization' => 'Basic Zm9vOmJhcg==, Bearer abc'])));
    }

    public function testFallbackHeaderAndMissingToken(): void
    {
        $this->assertSame('xyz', McpServer::tokenOf($this->request(['X-MCP-Token' => 'xyz'])));
        $this->assertNull(McpServer::tokenOf($this->request(['Authorization' => 'Basic Zm9vOmJhcg=='])));
        $this->assertNull(McpServer::tokenOf($this->request([])));
    }

    public function testEventStreamIsChosenFromTheAcceptHeader(): void
    {
        $this->assertTrue(McpServer::acceptsEventStream($this->request(['Accept' => 'application/json, text/event-stream'])));
        $this->assertFalse(McpServer::acceptsEventStream($this->request(['Accept' => 'application/json'])));
        $this->assertFalse(McpServer::acceptsEventStream($this->request([])));
    }

    public function testResourceAddresses(): void
    {
        $this->assertSame(['journal' => 'my-journal', 'submissionId' => 12, 'fileId' => 34], Resources::parse(Resources::fileUri('my-journal', 12, 34)));
        $this->assertSame(['journal' => 'my-journal', 'submissionId' => null, 'fileId' => null], Resources::parse(Resources::policiesUri('my-journal')));
        foreach (['', 'ojs://', 'file:///etc/passwd', 'ojs://j/submissions/1/files/../../policies', 'ojs://j/submissions/0/files/1', 'ojs://j/submissions/1', 'ojs://../policies', "ojs://j/policies\n", 'ojs://j/policies/x', 'ojs://j/submissions/1/files/99999999999'] as $uri) {
            $this->assertNull(Resources::parse($uri), $uri);
        }
    }

    public function testPoliciesAreReadableText(): void
    {
        $text = Resources::policies('My Journal', [
            'authorGuidelines' => ['en' => '<h2>Style</h2><p>Use&nbsp;APA.</p><ul><li>One</li><li>Two &amp; three</li></ul>', 'id' => '<p>Pakai APA.</p>'],
            'reviewGuidelines' => ['en' => '<p></p>'],
            'privacyStatement' => ['en' => 'Private.'],
        ]);
        $this->assertStringStartsWith("# My Journal\n", $text);
        $this->assertStringContainsString("## Author guidelines (en)\n\nStyle\nUse APA.", $text);
        $this->assertStringContainsString("- One\n- Two & three", preg_replace('/\n+/', "\n", $text));
        $this->assertStringContainsString("## Author guidelines (id)\n\nPakai APA.", $text);
        $this->assertStringContainsString("## Privacy statement\n\nPrivate.", $text);
        $this->assertStringNotContainsString('Review guidelines', $text);
        $this->assertStringContainsString('no policies', Resources::policies('Empty', []));
    }

    public function testPromptsOnlyNameToolsAndDecisionsThereAre(): void
    {
        foreach (Prompts::TOOLS as $prompt => $tools) {
            foreach ($tools as $tool) {
                $this->assertNotNull(ToolRegistry::get($tool), "{$prompt} needs {$tool}.");
            }
        }
        foreach ([...array_keys(Prompts::LETTERS), ...Prompts::WITH_REVIEWS] as $decision) {
            $this->assertArrayHasKey($decision, WorkflowTools::DECISIONS);
        }
        foreach ([...Resources::FILE_TOOLS, Resources::POLICIES_TOOL] as $tool) {
            $this->assertFalse(ToolRegistry::get($tool)->write, $tool);
        }
        $this->assertSame([], array_diff(array_keys(Resources::POLICIES), SettingsTools::TEXT_SETTINGS));
    }

    public function testSupportedProtocolVersionsAreNewestFirst(): void
    {
        $versions = McpServer::PROTOCOL_VERSIONS;
        $sorted = $versions;
        rsort($sorted);
        $this->assertSame($sorted, $versions);
        $this->assertContains('2025-06-18', $versions);
        $this->assertContains('2025-03-26', $versions);
    }
}
