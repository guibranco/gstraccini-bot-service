<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\ReviewEffortCommentBuilder;
use GuiBranco\GStracciniBot\Library\ReviewEffortEstimator;
use PHPUnit\Framework\TestCase;

/**
 * How ReviewEffortCommentBuilder writes the review effort comment.
 */
class ReviewEffortCommentBuilderTest extends TestCase
{
    /** The web page of the check run. */
    private const CHECK_URL = "https://github.com/o/r/pull/1/checks?check_run_id=42";

    /** The head commit. */
    private const HEAD_SHA = "abcdef0123456789";

    /**
     * The builder under test.
     *
     * @var ReviewEffortCommentBuilder
     */
    private ReviewEffortCommentBuilder $builder;

    /**
     * Makes the estimates to comment on.
     *
     * @var ReviewEffortEstimator
     */
    private ReviewEffortEstimator $estimator;

    /**
     * Builds the diffs.
     *
     * @var ReviewEffortDiffFixtures
     */
    private ReviewEffortDiffFixtures $fixtures;


    /**
     * Starts each test with a builder, an estimator and the fixtures.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->builder   = new ReviewEffortCommentBuilder();
        $this->estimator = new ReviewEffortEstimator();
        $this->fixtures  = new ReviewEffortDiffFixtures();

    }//end setUp()


    /**
     * The comment of a diff.
     *
     * @param string $diff The unified diff.
     *
     * @return string
     */
    private function commentOf(string $diff): string
    {
        return $this->builder->build($this->estimator->estimateDiff($diff), self::CHECK_URL, self::HEAD_SHA);

    }//end commentOf()


    /**
     * The comment starts with its marker and the bucket, and ends with the link and the commit.
     *
     * @return void
     */
    public function testCommentHasMarkerBucketAndLink(): void
    {
        $comment = $this->commentOf($this->fixtures->addedDiff("Src/a.php", 5, ReviewEffortDiffFixtures::PLAIN_CODE));

        $this->assertStringStartsWith(ReviewEffortCommentBuilder::MARKER, $comment);
        $this->assertStringContainsString("### Review effort: ⚡ Trivial (~5 min)", $comment);
        $this->assertStringContainsString(sprintf("[See the full estimate](%s)", self::CHECK_URL), $comment);
        $this->assertStringContainsString("Estimated for abcdef0.", $comment);

    }//end testCommentHasMarkerBucketAndLink()


    /**
     * The comment gives the score and the main signals on one line.
     *
     * @return void
     */
    public function testCommentListsTheSignals(): void
    {
        $diff  = $this->fixtures->addedDiff("Src/a.php", 1, ReviewEffortDiffFixtures::PLAIN_CODE);
        $diff .= $this->fixtures->addedDiff("Sql/0001.sql", 1, "SELECT 1;");

        $comment = $this->commentOf($diff);

        $this->assertMatchesRegularExpression('/Score \*\*[0-9.]+\*\* · 2 file\(s\) · 2 hunk\(s\) · 2 module\(s\) · 2 language\(s\) \(php, sql\)/', $comment);

    }//end testCommentListsTheSignals()


    /**
     * The comment notes sensitive paths and missing tests, and names the heaviest files.
     *
     * @return void
     */
    public function testCommentAddsNotesAndHeaviestFiles(): void
    {
        $diff  = $this->fixtures->addedDiff("Src/Library/TokenStore.php", 20, ReviewEffortDiffFixtures::PLAIN_CODE);
        $diff .= $this->fixtures->addedDiff("README.md", 1, "text");

        $comment = $this->commentOf($diff);

        $this->assertStringContainsString("- 🔐 Sensitive paths changed: `Src/Library/TokenStore.php`.", $comment);
        $this->assertStringContainsString("- 🧪 Source code changed without any test changes.", $comment);
        $this->assertMatchesRegularExpression('/Heaviest files: `Src\/Library\/TokenStore\.php` \([0-9.]+\), `README\.md` \([0-9.]+\)/', $comment);

    }//end testCommentAddsNotesAndHeaviestFiles()


    /**
     * An empty diff gives no notes, no files and no languages.
     *
     * @return void
     */
    public function testCommentWithoutFiles(): void
    {
        $comment = $this->commentOf("");

        $this->assertStringContainsString("· 0 file(s) · 0 hunk(s) · 0 module(s)\n", $comment);
        $this->assertStringNotContainsString("Heaviest files", $comment);
        $this->assertStringNotContainsString("🔐", $comment);

    }//end testCommentWithoutFiles()


    /**
     * The rough comment says the diff could not be read.
     *
     * @return void
     */
    public function testRoughComment(): void
    {
        $comment = $this->builder->buildRough($this->estimator->estimateTotals(10, 100, 0), self::CHECK_URL, self::HEAD_SHA);

        $this->assertStringStartsWith(ReviewEffortCommentBuilder::MARKER, $comment);
        $this->assertStringContainsString("### Review effort: 🧠 Moderate (~30 min)", $comment);
        $this->assertStringContainsString("Score **15**, a rough estimate", $comment);
        $this->assertStringContainsString("Estimated for abcdef0.", $comment);

    }//end testRoughComment()


}//end class
