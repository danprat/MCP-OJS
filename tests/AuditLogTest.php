<?php

/**
 * @file plugins/generic/mcpOjs/tests/AuditLogTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AuditLogTest
 *
 * @brief What goes into an audit entry: identifiers and options only, never tokens or content.
 */

namespace APP\plugins\generic\mcpOjs\tests;

use APP\plugins\generic\mcpOjs\classes\security\AuditLog;
use APP\plugins\generic\mcpOjs\classes\security\CredentialRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(AuditLog::class)]
class AuditLogTest extends PKPTestCase
{
    public function testDetailsKeepIdentifiersAndDropContent(): void
    {
        $details = AuditLog::safeDetails([
            'journal' => 'journala',
            'submissionId' => 12,
            'decision' => 'accept',
            'confirm' => true,
            'fileIds' => [1, 2],
            'promoteFileIds' => [3],
            'title' => ['en' => 'A secret title'],
            'abstract' => ['en' => 'Content'],
            'message' => '<p>Dear author</p>',
            'body' => 'Email body',
            'subject' => 'Subject',
            'contentBase64' => base64_encode('file'),
            'emails' => ['notifyAuthors' => ['body' => 'x']],
            'search' => 'name of a person',
        ]);
        $this->assertSame(['journal' => 'journala', 'submissionId' => 12, 'decision' => 'accept', 'confirm' => true], $details);
    }

    public function testTokensAreRedactedFromFreeText(): void
    {
        $token = CredentialRepository::generateToken();
        $text = AuditLog::redact("client sent {$token} by mistake");
        $this->assertStringNotContainsString(substr($token, 7), $text);
        $this->assertStringContainsString('ojsmcp_[redacted]', $text);
        $this->assertSame(['journal' => 'ojsmcp_[redacted]'], AuditLog::safeDetails(['journal' => $token]));
    }

    public function testLongValuesAreCut(): void
    {
        $details = AuditLog::safeDetails(['locale' => str_repeat('x', 500), 'fields' => array_merge(range(1, 80), [str_repeat('y', 200)])]);
        $this->assertSame(64, mb_strlen($details['locale']));
        $this->assertCount(50, $details['fields']);
    }

    public function testImpersonationAndReviewDetailsFiltering(): void
    {
        $details = AuditLog::safeDetails([
            'actAs' => 'reviewer',
            'targetUserId' => 4,
            'recommendation' => 'revisions_required',
            'saveDraft' => false,
            'commentsForAuthor' => 'Private review feedback',
            'commentsForEditor' => 'Confidential editor note',
            'declineReason' => 'Conflict of interest',
        ]);
        $this->assertSame([
            'actAs' => 'reviewer',
            'targetUserId' => 4,
            'recommendation' => 'revisions_required',
            'saveDraft' => false,
        ], $details);
    }

    public function testDateAndLogDetailsFiltering(): void
    {
        $details = AuditLog::safeDetails([
            'journal' => 'journala',
            'submissionId' => 22,
            'logId' => 91,
            'decisionId' => 7,
            'dateLogged' => '2024-03-08 07:08:09',
            'dateSent' => '2024-03-10 12:13:14',
            'dateSubmitted' => '2024-02-29 09:15:30',
            'dateLastActivity' => '2024-03-01 10:20:30',
            'dateDecided' => '2024-05-01 16:00:00',
            'createdAt' => '2024-04-18 08:00:00',
            'updatedAt' => '2024-04-20 09:30:00',
            'dateAssigned' => '2024-03-06 09:00:00',
            'dateDue' => '2024-04-01 23:59:59',
            'syncLogs' => true,
            'logEvent' => false,
            'includeEmails' => true,
            'subject' => 'Should be dropped',
        ]);
        $this->assertSame([
            'journal' => 'journala',
            'submissionId' => 22,
            'logId' => 91,
            'decisionId' => 7,
            'dateLogged' => '2024-03-08 07:08:09',
            'dateSent' => '2024-03-10 12:13:14',
            'dateSubmitted' => '2024-02-29 09:15:30',
            'dateLastActivity' => '2024-03-01 10:20:30',
            'dateDecided' => '2024-05-01 16:00:00',
            'createdAt' => '2024-04-18 08:00:00',
            'updatedAt' => '2024-04-20 09:30:00',
            'dateAssigned' => '2024-03-06 09:00:00',
            'dateDue' => '2024-04-01 23:59:59',
            'syncLogs' => true,
            'logEvent' => false,
            'includeEmails' => true,
        ], $details);
    }
}
