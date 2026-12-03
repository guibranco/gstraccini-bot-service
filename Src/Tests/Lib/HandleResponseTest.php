<?php

namespace GuiBranco\GStracciniBot\Tests\Lib;

use GuiBranco\GStracciniBot\Tests\Handlers\LogStreamSpy;
use GuiBranco\Pancake\Response;
use PHPUnit\Framework\TestCase;

require_once sprintf("%s/../../lib/github.php", __DIR__);

/**
 * How handleGitHubResponse() and handleResponse() log what GitHub answers:
 * errors, unless the caller said it expects that status, in which case only
 * at debug level.
 */
class HandleResponseTest extends TestCase
{
    /** What is logged for GitHub's 403 when rulesets aren't on the repository's plan. */
    private const NOT_ON_PLAN = "Invalid GitHub response. HTTP Status Code: 403 - Upgrade to GitHub Pro.";

    /**
     * What is sent to LogStream.
     *
     * @var LogStreamSpy
     */
    private LogStreamSpy $logStream;

    /**
     * What is sent to the legacy logger.
     *
     * @var LoggerSpy
     */
    private LoggerSpy $logger;


    /**
     * Logs to the spies.
     *
     * @return void
     */
    protected function setUp(): void
    {
        global $logger, $logStream;

        $this->logStream = new LogStreamSpy();
        $this->logger    = new LoggerSpy();
        $logStream       = $this->logStream;
        $logger          = $this->logger;

    }//end setUp()


    /**
     * Stops logging to the spies.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        global $logger, $logStream;

        $logger    = null;
        $logStream = null;

    }//end tearDown()


    /**
     * A 403 the caller expects is logged at debug level only.
     *
     * @return void
     */
    public function testAnExpectedStatusIsOnlyDebugged(): void
    {
        handleGitHubResponse($this->answer(403, "not-on-plan.json"), "GET", "application/vnd.github+json", [403]);

        $expected = sprintf("debug: GitHub API GET request returned an expected HTTP 403: %s", self::NOT_ON_PLAN);
        $this->assertSame([], $this->logger->messages());
        $this->assertSame([$expected], $this->logStream->lines());

    }//end testAnExpectedStatusIsOnlyDebugged()


    /**
     * A 403 the caller doesn't expect is still logged as an error, to both loggers.
     *
     * @return void
     */
    public function testAnUnexpectedStatusIsAnError(): void
    {
        handleGitHubResponse($this->answer(403, "not-on-plan.json"), "GET", "application/vnd.github+json", []);

        $expected = sprintf("error: GitHub API GET request failed with HTTP 403: %s", self::NOT_ON_PLAN);
        $this->assertSame([self::NOT_ON_PLAN], $this->logger->messages());
        $this->assertSame([$expected], $this->logStream->lines());

    }//end testAnUnexpectedStatusIsAnError()


    /**
     * The validation errors and the documentation link GitHub sends are part of the logged message.
     *
     * @return void
     */
    public function testTheErrorMessageKeepsGitHubsDetails(): void
    {
        handleResponse($this->answer(422, "validation-failed.json"), "POST", "application/vnd.github+json");

        $this->assertSame([$this->fixture("validation-failed.txt")], $this->logger->messages());

    }//end testTheErrorMessageKeepsGitHubsDetails()


    /**
     * A failed request carries what was sent in the error context, so it can be replayed.
     *
     * @return void
     */
    public function testAFailedRequestIsInTheErrorContext(): void
    {
        $request = describeGitHubRequest(
            "POST",
            "https://api.github.com/repos/owner/repo/pulls/652/reviews",
            "application/vnd.github+json",
            '{"event":"APPROVE"}',
            "github_pat_secretvalue"
        );

        handleGitHubResponse($this->answer(403, "not-on-plan.json"), "POST", "application/vnd.github+json", [], $request);

        $context = $this->logStream->errors()[0]["context"];
        $this->assertSame($request, $context["request"]);
        $this->assertSame("https://api.github.com/repos/owner/repo/pulls/652/reviews", $context["request"]["url"]);
        $this->assertSame('{"event":"APPROVE"}', $context["request"]["payload"]);

    }//end testAFailedRequestIsInTheErrorContext()


    /**
     * The token never reaches the logs, only its kind.
     *
     * @return void
     */
    public function testTheTokenIsRedactedToItsKind(): void
    {
        $request = describeGitHubRequest("GET", "url", "application/vnd.github+json", null, "ghs_secretvalue");

        $this->assertSame("Bearer ghs_*** (installation token)", $request["headers"]["Authorization"]);
        $this->assertStringNotContainsString("secretvalue", json_encode($request));
        $this->assertSame("*** (unknown token kind)", describeGitHubToken("v1.secretvalue"));
        $this->assertSame("github_pat_*** (fine-grained personal access token)", describeGitHubToken("github_pat_x"));

    }//end testTheTokenIsRedactedToItsKind()


    /**
     * A large payload is cut down, keeping its full size.
     *
     * @return void
     */
    public function testALargePayloadIsTruncated(): void
    {
        $data = str_repeat("a", GITHUB_LOGGED_PAYLOAD_LIMIT + 10);
        $request = describeGitHubRequest("POST", "url", "application/vnd.github+json", $data, "ghs_x");

        $expected = str_repeat("a", GITHUB_LOGGED_PAYLOAD_LIMIT) . sprintf("… (%d bytes)", strlen($data));
        $this->assertSame($expected, $request["payload"]);

    }//end testALargePayloadIsTruncated()


    /**
     * An answer GitHub could give.
     *
     * @param int    $statusCode The status code.
     * @param string $fixture    The file holding the body.
     *
     * @return Response
     */
    private function answer(int $statusCode, string $fixture): Response
    {
        return new Response(false, $this->fixture($fixture), "", $statusCode, "url", null);

    }//end answer()


    /**
     * The content of a fixture file.
     *
     * @param string $name The file name.
     *
     * @return string
     */
    private function fixture(string $name): string
    {
        return file_get_contents(sprintf("%s/Fixtures/%s", __DIR__, $name));

    }//end fixture()


}//end class
