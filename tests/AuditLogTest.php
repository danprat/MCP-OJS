<?php

/**
 * @file plugins/generic/mcpOjs/tests/AuditLogTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class AuditLogTest
 *
 * @brief What goes into an audit entry: identifiers and options only, never tokens or content;
 *  and which entries can be deleted.
 */

namespace APP\plugins\generic\mcpOjs\tests;

use APP\plugins\generic\mcpOjs\classes\migration\SchemaMigration;
use APP\plugins\generic\mcpOjs\classes\security\AuditLog;
use APP\plugins\generic\mcpOjs\classes\security\CredentialRepository;
use Illuminate\Support\Facades\DB;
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
            'eventType' => 16777216,
            'senderId' => 5,
            'recipientUserIds' => [8, 9],
            'message' => 'Should be dropped',
            'subject' => 'Should be dropped',
            'body' => 'Should be dropped',
            'from' => 'editor@example.org',
            'recipients' => 'author@example.org',
            'cc' => 'cc@example.org',
            'bcc' => 'bcc@example.org',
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
            'eventType' => 16777216,
            'senderId' => 5,
            'recipientUserIds' => [8, 9],
        ], $details);
    }

    /** Everything the test writes is rolled back, and only entries of this tool name are touched. */
    protected const PURGE_TOOL = 'purge_test_tool';

    protected function insertAged(int $ageSeconds, array $values = []): int
    {
        return DB::table(SchemaMigration::TABLE_AUDIT)->insertGetId($values + [
            'created_at' => date('Y-m-d H:i:s', time() - $ageSeconds),
            'credential_id' => 987654,
            'event' => AuditLog::EVENT_TOOL,
            'tool' => self::PURGE_TOOL,
            'result' => AuditLog::RESULT_SUCCESS,
        ], 'audit_id');
    }

    protected function remaining(array $ids): array
    {
        return DB::table(SchemaMigration::TABLE_AUDIT)->whereIn('audit_id', $ids)->orderBy('audit_id')->pluck('audit_id')->map(intval(...))->all();
    }

    protected function rolledBack(callable $test): void
    {
        DB::beginTransaction();
        try {
            $test(new AuditLog());
        } finally {
            DB::rollBack();
        }
    }

    public function testPurgeDeletesOnlyOldEntriesOfTheFilterAndRecordsItself(): void
    {
        $this->rolledBack(function (AuditLog $audit) {
            $day = AuditLog::PURGE_MIN_AGE_SECONDS;
            $old = $this->insertAged($day + 60);
            $error = $this->insertAged($day + 60, ['result' => AuditLog::RESULT_ERROR]);
            $otherTool = $this->insertAged($day + 60, ['tool' => 'purge_test_other']);
            $recent = $this->insertAged($day - 60);
            $record = $this->insertAged($day * 30, ['event' => AuditLog::EVENT_PURGE]);
            $filters = ['credentialId' => '987654', 'tool' => self::PURGE_TOOL, 'result' => AuditLog::RESULT_SUCCESS, 'dateFrom' => '', 'dateTo' => ''];

            $preview = $audit->previewPurge($filters);
            $this->assertSame(['total' => 1, 'upToId' => $old], $preview);
            $this->assertSame(1, $audit->purge($filters, $preview['upToId'], ['actorId' => 1, 'ip' => '127.0.0.1']));
            $this->assertSame([$error, $otherTool, $recent, $record], $this->remaining([$old, $error, $otherTool, $recent, $record]));

            $entry = DB::table(SchemaMigration::TABLE_AUDIT)->orderByDesc('audit_id')->first();
            $this->assertSame(AuditLog::EVENT_PURGE, $entry->event);
            $this->assertSame(1, (int) $entry->actor_id);
            $this->assertEquals(
                ['deleted' => 1, 'auditCredential' => '987654', 'auditResult' => 'success', 'auditTool' => self::PURGE_TOOL],
                json_decode($entry->details, true)
            );
            $this->assertNull($entry->tool, 'A deletion is not a tool call: it must not count for the rate limit.');
        });
    }

    public function testPurgeWithoutFilterKeepsRecentEntriesAndEarlierRecords(): void
    {
        $this->rolledBack(function (AuditLog $audit) {
            $old = $this->insertAged(AuditLog::PURGE_MIN_AGE_SECONDS * 2);
            $record = $this->insertAged(AuditLog::PURGE_MIN_AGE_SECONDS * 2, ['event' => AuditLog::EVENT_PURGE, 'tool' => null]);
            $recent = $this->insertAged(10);
            $audit->purge([], $audit->previewPurge([])['upToId'], ['actorId' => 1]);
            $this->assertSame([$record, $recent], $this->remaining([$old, $record, $recent]));
        });
    }

    public function testPurgeStopsAtTheEntriesTheCountIncluded(): void
    {
        $this->rolledBack(function (AuditLog $audit) {
            $filters = ['tool' => self::PURGE_TOOL];
            $shown = $this->insertAged(AuditLog::PURGE_MIN_AGE_SECONDS + 60);
            $upToId = $audit->previewPurge($filters)['upToId'];
            $later = $this->insertAged(AuditLog::PURGE_MIN_AGE_SECONDS + 30);
            $this->assertSame(1, $audit->purge($filters, $upToId, ['actorId' => 1]));
            $this->assertSame([$later], $this->remaining([$shown, $later]));

            // Nothing deleted: nothing recorded.
            $last = DB::table(SchemaMigration::TABLE_AUDIT)->max('audit_id');
            $this->assertSame(0, $audit->purge($filters, 0, ['actorId' => 1]));
            $this->assertSame($last, DB::table(SchemaMigration::TABLE_AUDIT)->max('audit_id'));
        });
    }

    public function testNoToolDeletesTheAuditLog(): void
    {
        $source = '';
        foreach (glob(dirname(__DIR__) . '/classes/{tools,tools/bridges,mcp}/*.php', GLOB_BRACE) as $file) {
            $source .= file_get_contents($file);
        }
        $this->assertStringNotContainsString('->purge(', $source);
    }
}
