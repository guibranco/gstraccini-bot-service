<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\ReviewEffortLevels;
use PHPUnit\Framework\TestCase;

/**
 * How ReviewEffortLevels turns scores into levels, names and labels.
 */
class ReviewEffortLevelsTest extends TestCase
{
    /** The label of the moderate level. */
    private const MODERATE_LABEL = "review-effort/moderate";

    /**
     * The levels under test.
     *
     * @var ReviewEffortLevels
     */
    private ReviewEffortLevels $levels;


    /**
     * Starts each test with the levels.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->levels = new ReviewEffortLevels();

    }//end setUp()


    /**
     * Each score falls in the heaviest level whose minimum it reaches.
     *
     * @return void
     */
    public function testLevelFor(): void
    {
        $expected = [];
        $expected["0"]    = "trivial";
        $expected["4.9"]  = "trivial";
        $expected["5"]    = "light";
        $expected["14.9"] = "light";
        $expected["15"]   = "moderate";
        $expected["35"]   = "heavy";
        $expected["70"]   = "very-heavy";
        $expected["500"]  = "very-heavy";

        foreach ($expected as $score => $level) {
            $this->assertSame($level, $this->levels->levelFor((float) $score), "score {$score}");
        }

    }//end testLevelFor()


    /**
     * Each level has a display name and a label under the review-effort/ prefix.
     *
     * @return void
     */
    public function testNamesAndLabels(): void
    {
        $this->assertSame("🧠 Moderate (~30 min)", $this->levels->nameOf("moderate"));
        $this->assertSame("🪓 Very heavy (consider splitting)", $this->levels->nameOf("very-heavy"));
        $this->assertSame("unknown", $this->levels->nameOf("unknown"));
        $this->assertSame(self::MODERATE_LABEL, $this->levels->labelFor("moderate"));
        $this->assertSame("review-effort/very-heavy", $this->levels->labelFor("very-heavy"));

    }//end testNamesAndLabels()


    /**
     * Only labels under the review-effort/ prefix are review effort labels.
     *
     * @return void
     */
    public function testIsEffortLabel(): void
    {
        $this->assertTrue($this->levels->isEffortLabel(self::MODERATE_LABEL));
        $this->assertTrue($this->levels->isEffortLabel("Review-Effort/Heavy"));
        $this->assertFalse($this->levels->isEffortLabel("medium effort"));
        $this->assertFalse($this->levels->isEffortLabel("size/M"));

    }//end testIsEffortLabel()


    /**
     * The other review effort labels are stale; other families and the target are not.
     *
     * @return void
     */
    public function testStaleLabels(): void
    {
        $current   = [];
        $current[] = "size/M";
        $current[] = "review-effort/light";
        $current[] = self::MODERATE_LABEL;
        $current[] = "medium effort";

        $this->assertSame(["review-effort/light"], $this->levels->staleLabels($current, self::MODERATE_LABEL));
        $this->assertSame([], $this->levels->staleLabels(["size/M"], self::MODERATE_LABEL));

    }//end testStaleLabels()


    /**
     * The target label is found whatever its case.
     *
     * @return void
     */
    public function testHasLabel(): void
    {
        $this->assertTrue($this->levels->hasLabel(["Review-Effort/Moderate"], self::MODERATE_LABEL));
        $this->assertFalse($this->levels->hasLabel(["review-effort/light"], self::MODERATE_LABEL));

    }//end testHasLabel()


}//end class
