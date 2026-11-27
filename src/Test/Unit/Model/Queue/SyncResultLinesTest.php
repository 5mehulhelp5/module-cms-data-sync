<?php
/**
 * @author    Sutunam
 * @copyright Copyright (c) 2026 Sutunam https://www.sutunam.com/
 */

declare(strict_types=1);

namespace Sutunam\CmsDataSync\Test\Unit\Model\Queue;

use PHPUnit\Framework\TestCase;
use Sutunam\CmsDataSync\Model\Queue\SyncResultLines;

class SyncResultLinesTest extends TestCase
{
    /**
     * @var SyncResultLines
     */
    private $resultLines;

    /**
     * Create the grouping
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->resultLines = new SyncResultLines();
    }

    /**
     * The same message of several items, in several batches, is one line with the count and the IDs
     *
     * @return void
     */
    public function testSameMessageIsGroupedAcrossBatches(): void
    {
        $dropped = 0;
        $groups = $this->resultLines->add([], [
            'ID 1083: Overwrite disabled on the remote host DEV',
            'ID 1084: Overwrite disabled on the remote host DEV',
        ], $dropped);
        $groups = $this->resultLines->add($groups, ['ID 1085: Overwrite disabled on the remote host DEV'], $dropped);

        $this->assertSame(
            ['Overwrite disabled on the remote host DEV (3 items, IDs: 1083, 1084, 1085)'],
            $this->resultLines->render($groups)
        );
        $this->assertSame(0, $dropped);
    }

    /**
     * A message of one item keeps its original line, and different messages are not grouped
     *
     * @return void
     */
    public function testSingleAndDifferentMessagesAreKept(): void
    {
        $dropped = 0;
        $groups = $this->resultLines->add([], [
            'ID 7: Fail to update remote block ID 7 — Reason: Error: 400',
            'ID 8: Overwrite disabled on the remote host DEV',
        ], $dropped);

        $this->assertSame(
            [
                'ID 7: Fail to update remote block ID 7 — Reason: Error: 400',
                'ID 8: Overwrite disabled on the remote host DEV',
            ],
            $this->resultLines->render($groups)
        );
    }

    /**
     * The "Pull All" lines of the processors are grouped too
     *
     * @return void
     */
    public function testPullAllLinesAreGrouped(): void
    {
        $dropped = 0;
        $groups = $this->resultLines->add([], [
            'Pull Block — ID: 74, Status: Skip - Unchanged',
            'Pull Block — ID: 75, Status: Skip - Unchanged',
            'Pull Page — ID: 76, Status: Skip - Unchanged',
            'Pull Page — ID: 77, Status: Skip - Unchanged',
            'Pull Widget — ID: 78, Status: Skip - Unchanged',
            'Pull Widget — ID: 79, Status: Skip - Unchanged',
        ], $dropped);

        $this->assertSame(
            [
                'Pull Block — Skip - Unchanged (2 items, IDs: 74, 75)',
                'Pull Page — Skip - Unchanged (2 items, IDs: 76, 77)',
                'Pull Widget — Skip - Unchanged (2 items, IDs: 78, 79)',
            ],
            $this->resultLines->render($groups),
            'the three CMS types give the same line'
        );
    }

    /**
     * The "Pull All" lines of older versions ("Pull Block ID: 74 || Status: ...") are still grouped
     *
     * @return void
     */
    public function testOlderPullAllLinesAreGrouped(): void
    {
        $dropped = 0;
        $groups = $this->resultLines->add([], [
            'Pull Block ID: 74 || Status: Skip - Overwrite disabled.',
            'Pull Block ID: 75 || Status: Skip - Overwrite disabled.',
        ], $dropped);

        $this->assertSame(
            ['Pull Block Skip - Overwrite disabled. (2 items, IDs: 74, 75)'],
            $this->resultLines->render($groups)
        );
    }

    /**
     * The lines translated in French ("ID : 74, Statut : ...") are grouped too
     *
     * @return void
     */
    public function testFrenchLinesAreGrouped(): void
    {
        $dropped = 0;
        $groups = $this->resultLines->add([], [
            'Récupération du bloc — ID : 74, Statut : Ignoré — écrasement désactivé',
            'Récupération du bloc — ID : 75, Statut : Ignoré — écrasement désactivé',
            'ID 76 : Ignoré — écrasement désactivé',
            'ID 77 : Ignoré — écrasement désactivé',
        ], $dropped);

        $this->assertSame(
            [
                'Récupération du bloc — Ignoré — écrasement désactivé (2 items, IDs: 74, 75)',
                'Ignoré — écrasement désactivé (2 items, IDs: 76, 77)',
            ],
            $this->resultLines->render($groups)
        );
    }

    /**
     * Only the first IDs are listed, and the messages beyond the maximum are counted as dropped
     *
     * @return void
     */
    public function testLimits(): void
    {
        $lines = [];
        for ($id = 1; $id <= SyncResultLines::MAX_IDS + 5; $id++) {
            $lines[] = 'ID ' . $id . ': Same message';
        }
        for ($i = 1; $i <= SyncResultLines::MAX_GROUPS + 2; $i++) {
            $lines[] = 'Run error ' . $i;
        }

        $dropped = 0;
        $rendered = $this->resultLines->render($this->resultLines->add([], $lines, $dropped));

        $this->assertCount(SyncResultLines::MAX_GROUPS, $rendered);
        $this->assertStringContainsString('(25 items, IDs: 1, 2,', $rendered[0]);
        $this->assertStringEndsWith(', 20, ...)', $rendered[0]);
        $this->assertSame(3, $dropped);
    }
}
