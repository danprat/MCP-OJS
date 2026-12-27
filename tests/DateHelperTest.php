<?php

/**
 * @file plugins/generic/mcpOjs/tests/DateHelperTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class DateHelperTest
 *
 * @brief Unit tests for DateHelper::normalize() and DateHelper::formatChanges().
 */

namespace APP\plugins\generic\mcpOjs\tests;

use APP\plugins\generic\mcpOjs\classes\mcp\ToolError;
use APP\plugins\generic\mcpOjs\classes\tools\DateHelper;
use PHPUnit\Framework\Attributes\CoversClass;
use PKP\tests\PKPTestCase;

#[CoversClass(DateHelper::class)]
class DateHelperTest extends PKPTestCase
{
    public const NOW = '2026-06-15 12:30:00';

    public function testDateOnlyPreservesExistingTime(): void
    {
        $this->assertSame('2025-03-10 08:45:12', DateHelper::normalize('2025-03-10', 'dateSubmitted', '2026-01-01 08:45:12', false, self::NOW));
        $this->assertSame('2025-03-10 14:22:33', DateHelper::normalize('2025-03-10', 'dateSubmitted', '2026-01-01T14:22:33.123', false, self::NOW));
        $this->assertSame('2025-03-10 00:00:00', DateHelper::normalize('2025-03-10', 'dateSubmitted', null, false, self::NOW));
    }

    public function testDateOnlyTodayCapsPreservedTimeToNow(): void
    {
        $this->assertSame('2026-06-15 12:30:00', DateHelper::normalize('2026-06-15', 'dateSubmitted', '2025-01-01 23:59:59', false, self::NOW));
        $this->assertSame('2026-06-15 09:00:00', DateHelper::normalize('2026-06-15', 'dateSubmitted', '2025-01-01 09:00:00', false, self::NOW));
        // Due dates allow future times even on the same day.
        $this->assertSame('2026-06-15 23:59:59', DateHelper::normalize('2026-06-15', 'dateDue', '2025-01-01 23:59:59', true, self::NOW));
    }

    public function testFullDatetimeNormalizesSeparatorAndAllowsLeapYear(): void
    {
        $this->assertSame('2024-02-29 14:05:09', DateHelper::normalize('2024-02-29 14:05:09', 'dateDecided', null, false, self::NOW));
        $this->assertSame('2024-02-29 14:05:09', DateHelper::normalize('  2024-02-29T14:05:09  ', 'dateDecided', null, false, self::NOW));
    }

    public function testFutureDatesAreRefusedUnlessAllowed(): void
    {
        $this->assertSame('2027-01-01 00:00:00', DateHelper::normalize('2027-01-01', 'dateDue', null, true, self::NOW));
        $this->assertSame('2027-01-01 18:00:00', DateHelper::normalize('2027-01-01 18:00:00', 'dateDue', null, true, self::NOW));

        foreach (['2026-06-16', '2026-06-15 12:30:01', '2027-01-01'] as $future) {
            try {
                DateHelper::normalize($future, 'dateCompleted', null, false, self::NOW);
                $this->fail("Expected future_date for {$future}");
            } catch (ToolError $e) {
                $this->assertSame('future_date', $e->errorCode, $future);
            }
        }
    }

    public function testInvalidCalendarDatesAreRefused(): void
    {
        foreach (['', '   ', '2025-02-29', '2025-02-30', '2025-13-01', '1899-12-31', '2101-01-01', '2025-01-01 25:00:00', '2025-01-01 12:60:00', '2025-01-01 12:00:60', 'not-a-date', 20250101] as $bad) {
            try {
                DateHelper::normalize($bad, 'dateSubmitted', null, true, self::NOW);
                $this->fail('Expected invalid_date for ' . json_encode($bad));
            } catch (ToolError $e) {
                $this->assertSame('invalid_date', $e->errorCode, json_encode($bad));
            }
        }
    }

    public function testFormatChanges(): void
    {
        $text = DateHelper::formatChanges([
            'dateSubmitted' => ['before' => '2026-01-01 09:00:00', 'after' => '2025-05-01 09:00:00'],
            'dateLastActivity' => ['before' => null, 'after' => '2025-05-02 10:00:00'],
        ]);
        $this->assertSame('dateSubmitted: 2026-01-01 09:00:00 -> 2025-05-01 09:00:00; dateLastActivity: (none) -> 2025-05-02 10:00:00', $text);
    }
}
