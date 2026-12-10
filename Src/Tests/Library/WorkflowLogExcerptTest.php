<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\WorkflowLogExcerpt;
use PHPUnit\Framework\TestCase;

/**
 * How WorkflowLogExcerpt picks the lines that show why a job failed.
 */
class WorkflowLogExcerptTest extends TestCase
{
    /**
     * The excerpt under test.
     *
     * @var WorkflowLogExcerpt
     */
    private ?WorkflowLogExcerpt $excerpt = null;


    /**
     * Creates the excerpt.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->excerpt = new WorkflowLogExcerpt();

    }//end setUp()


    /**
     * The lines from before the first error to the last one are kept, without timestamps, colours,
     * the runner's step headers nor GitHub Actions' markers.
     *
     * @return void
     */
    public function testKeepsLinesAroundTheErrors(): void
    {
        $log  = "2026-12-07T12:32:13.7138881Z ##[group]Run npm test\n";
        $log .= "2026-12-07T12:32:13.7138881Z \x1B[36;1mnpm test\x1B[0m\n";
        $log .= "2026-12-07T12:32:13.7138881Z shell: /usr/bin/bash -e {0}\n";
        $log .= "2026-12-07T12:32:13.7138881Z ##[endgroup]\n";
        $log .= "2026-12-07T12:32:13.7898370Z \x1B[31mFAIL\x1B[0m src/App.test.tsx\n";
        $log .= "2026-12-07T12:32:13.7898370Z   Expected: 2, Received: 3\n";
        $log .= "2026-12-07T12:32:13.7919954Z ##[error]Tests failed.\n";
        $log .= "2026-12-07T12:32:13.7919954Z something between\n";
        $log .= "2026-12-07T12:32:13.7919954Z ##[error]Process completed with exit code 1.\n";
        $log .= "2026-12-07T12:32:13.7919954Z Post job cleanup.\n";

        $this->assertSame([
            "FAIL src/App.test.tsx",
            "  Expected: 2, Received: 3",
            "Error: Tests failed.",
            "something between",
            "Error: Process completed with exit code 1.",
        ], $this->excerpt->extract($log));

    }//end testKeepsLinesAroundTheErrors()


    /**
     * Only the lines just before the first error are kept, and a long excerpt is cut.
     *
     * @return void
     */
    public function testLimitsTheContextAndTheLength(): void
    {
        $log = "";
        for ($i = 1; $i <= 30; $i++) {
            $log .= "line {$i}\n";
        }

        for ($i = 1; $i <= 30; $i++) {
            $log .= "##[error]error {$i}\n";
        }

        $lines = $this->excerpt->extract($log);

        $this->assertCount(41, $lines);
        $this->assertSame("line 16", $lines[0]);
        $this->assertSame("line 25", $lines[9]);
        $this->assertSame("… 5 more line(s)", $lines[10]);
        $this->assertSame("Error: error 1", $lines[11]);
        $this->assertSame("Error: error 30", end($lines));

    }//end testLimitsTheContextAndTheLength()


    /**
     * A very long line, such as minified output, is cut.
     *
     * @return void
     */
    public function testCutsAVeryLongLine(): void
    {
        $lines = $this->excerpt->extract(str_repeat("x", 2000)."\n##[error]Process completed with exit code 1.\n");

        $this->assertSame(str_repeat("x", 500)."…", $lines[0]);

    }//end testCutsAVeryLongLine()


    /**
     * A log without an error shows its end.
     *
     * @return void
     */
    public function testShowsTheEndOfALogWithoutAnError(): void
    {
        $log = "";
        for ($i = 1; $i <= 30; $i++) {
            $log .= "line {$i}\n";
        }

        $lines = $this->excerpt->extract($log."##[endgroup]\n\n");

        $this->assertCount(20, $lines);
        $this->assertSame("line 11", $lines[0]);
        $this->assertSame("line 30", end($lines));

    }//end testShowsTheEndOfALogWithoutAnError()


}//end class
