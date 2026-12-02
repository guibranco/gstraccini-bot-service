<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\WorkflowLogStepSlicer;
use PHPUnit\Framework\TestCase;

/**
 * How WorkflowLogStepSlicer keeps the lines of one step of a job log.
 */
class WorkflowLogStepSlicerTest extends TestCase
{
    /** A job whose install step recovered from an npm error before a test step failed. */
    private const LOG = <<<'LOG'
        2026-12-02T16:26:17.1000000Z ##[group]Run npm ci || npm install
        2026-12-02T16:26:18.2000000Z npm error code ERESOLVE
        2026-12-02T16:26:19.3000000Z added 512 packages
        2026-12-02T16:26:21.0000000Z ##[group]Run npm test
        2026-12-02T16:26:22.5000000Z FAIL src/App.test.tsx
          Expected: 2, Received: 3
        2026-12-02T16:26:23.9000000Z ##[error]Process completed with exit code 1.
        LOG;

    /**
     * The slicer under test.
     *
     * @var WorkflowLogStepSlicer|null
     */
    private ?WorkflowLogStepSlicer $slicer = null;


    /**
     * Creates the slicer.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->slicer = new WorkflowLogStepSlicer();

    }//end setUp()


    /**
     * Only the lines stamped while the step ran are kept, with the unstamped lines that follow them.
     *
     * @return void
     */
    public function testKeepsTheLinesOfTheStep(): void
    {
        $step = (object) [
            "started_at"   => "2026-12-02T16:26:21Z",
            "completed_at" => "2026-12-02T16:26:23Z",
        ];

        $slice = $this->slicer->slice(self::LOG, $step);

        $this->assertStringNotContainsString("ERESOLVE", $slice);
        $this->assertStringContainsString("FAIL src/App.test.tsx", $slice);
        $this->assertStringContainsString("Expected: 2, Received: 3", $slice);
        $this->assertStringContainsString("exit code 1", $slice);

    }//end testKeepsTheLinesOfTheStep()


    /**
     * An install step that really failed keeps its error.
     *
     * @return void
     */
    public function testKeepsTheErrorOfAFailedInstallStep(): void
    {
        $step = (object) [
            "started_at"   => "2026-12-02T16:26:17Z",
            "completed_at" => "2026-12-02T16:26:19Z",
        ];

        $slice = $this->slicer->slice(self::LOG, $step);

        $this->assertStringContainsString("npm error code ERESOLVE", $slice);
        $this->assertStringNotContainsString("FAIL src/App.test.tsx", $slice);

    }//end testKeepsTheErrorOfAFailedInstallStep()


    /**
     * Without the step's times, or with times no line falls within, the whole log is kept.
     *
     * @return void
     */
    public function testKeepsTheWholeLogWhenTheStepCannotBePlaced(): void
    {
        $this->assertSame(self::LOG, $this->slicer->slice(self::LOG, (object) ["name" => "Test"]));

        $elsewhere = (object) [
            "started_at"   => "2026-12-03T00:00:00Z",
            "completed_at" => "2026-12-03T00:00:05Z",
        ];
        $this->assertSame(self::LOG, $this->slicer->slice(self::LOG, $elsewhere));

    }//end testKeepsTheWholeLogWhenTheStepCannotBePlaced()


}//end class
