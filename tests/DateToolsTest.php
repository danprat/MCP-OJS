<?php

/**
 * @file plugins/generic/mcpOjs/tests/DateToolsTest.php
 *
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 */

namespace APP\plugins\generic\mcpOjs\tests;

use APP\plugins\generic\mcpOjs\classes\tools\DateTools;
use PKP\tests\PKPTestCase;

class DateToolsTest extends PKPTestCase
{
    public function testCorrectionsAreWrittenInTheLanguageOfTheManuscript(): void
    {
        $id = DateTools::correctionMessage('id', 'submission', '2026-12-27', '2026-09-24', 'Diterima lewat email');
        $this->assertStringContainsString('Koreksi tanggal (submission) dari 2026-12-27 menjadi 2026-09-24', $id);
        $this->assertStringContainsString('dicatat di OJS pada ' . date('Y-m-d'), $id);
        $this->assertStringContainsString('Alasan: Diterima lewat email', $id);

        $en = DateTools::correctionMessage('en', 'submission', '2026-12-27', '2026-09-24', 'Received by email');
        $this->assertStringContainsString('corrected from 2026-12-27 to 2026-09-24', $en);
        $this->assertStringNotContainsString('Koreksi', $en);
    }

    public function testEveryCorrectableEventNeedsItsId(): void
    {
        foreach (DateTools::EVENTS as $event => $id) {
            $this->assertTrue($id === null || in_array($id, ['decisionId', 'reviewAssignmentId'], true), $event);
        }
    }
}
