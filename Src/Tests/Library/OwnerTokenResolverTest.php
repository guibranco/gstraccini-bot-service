<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\CryptoHelper;
use GuiBranco\GStracciniBot\Library\DatabaseException;
use GuiBranco\GStracciniBot\Library\OwnerCredentials;
use GuiBranco\GStracciniBot\Library\OwnerTokenResolver;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Resolver whose database access is replaced by an in-memory candidate.
 */
class InMemoryOwnerTokenResolver extends OwnerTokenResolver
{
    /**
     * The user id of the in-memory candidate.
     */
    public const USER_ID = 42;

    /**
     * The candidate findCandidate() returns.
     *
     * @var stdClass|null
     */
    public ?stdClass $candidate = null;

    /**
     * The lookups made, as "installationId:repositoryOwner".
     *
     * @var string[]
     */
    public array $lookups = [];

    /**
     * The user ids whose token was recorded as used.
     *
     * @var integer[]
     */
    public array $used = [];

    /**
     * The errors recorded, keyed by user id.
     *
     * @var string[]
     */
    public array $errors = [];

    /**
     * The integration error notifications, as [userId, login, error, disabled].
     *
     * @var array[]
     */
    public array $notified = [];

    /**
     * The errors recorded without disabling the token, keyed by user id.
     *
     * @var string[]
     */
    public array $warnings = [];

    /**
     * Whether findCandidate() fails as the database would.
     *
     * @var boolean
     */
    public bool $databaseDown = false;


    /**
     * Returns the in-memory candidate.
     *
     * @param int    $installationId  The installation looked up.
     * @param string $repositoryOwner The preferred login.
     *
     * @return stdClass|null The candidate.
     */
    protected function findCandidate(int $installationId, string $repositoryOwner): ?stdClass
    {
        $this->lookups[] = "{$installationId}:{$repositoryOwner}";
        if ($this->databaseDown === true) {
            throw new DatabaseException("Failed to connect to MySQL");
        }

        return $this->candidate;

    }//end findCandidate()


    /**
     * Keeps the user id instead of writing it to the database.
     *
     * @param int $userId The user whose integration was used.
     *
     * @return void
     */
    protected function recordUsage(int $userId): void
    {
        $this->used[] = $userId;

    }//end recordUsage()


    /**
     * Keeps the error instead of writing it to the database.
     *
     * @param int    $userId         The user whose integration failed.
     * @param string $encryptedToken The stored value that failed to decrypt.
     * @param string $error          Why the token can't be used.
     *
     * @return void
     */
    protected function recordError(int $userId, string $encryptedToken, string $error): void
    {
        $this->errors[$userId] = "{$error} ({$encryptedToken})";

    }//end recordError()


    /**
     * Keeps the warning instead of writing it to the database.
     *
     * @param int    $userId         The user whose integration failed.
     * @param string $encryptedToken The stored value that failed.
     * @param string $error          The error returned for it.
     *
     * @return void
     */
    protected function recordWarning(int $userId, string $encryptedToken, string $error): void
    {
        $this->warnings[$userId] = "{$error} ({$encryptedToken})";

    }//end recordWarning()


    /**
     * Keeps the notification instead of writing it to the database.
     *
     * @param int    $userId   The user whose integration failed.
     * @param string $login    The login of the user who stored the key.
     * @param string $error    Why the key failed.
     * @param bool   $disabled Whether the key is no longer used.
     *
     * @return void
     */
    protected function notifyIntegrationError(int $userId, string $login, string $error, bool $disabled): void
    {
        $this->notified[] = [$userId, $login, $error, $disabled];

    }//end notifyIntegrationError()


}//end class


/**
 * Tests the owner token resolution: stored integration, fallback and failures.
 */
class OwnerTokenResolverTest extends TestCase
{
    /**
     * The service-wide token given to the resolver.
     */
    private const FALLBACK_TOKEN = "fallback-token";

    /**
     * The login of the service-wide token.
     */
    private const FALLBACK_LOGIN = "fallback-login";

    /**
     * Encrypts the stored tokens of the tests.
     *
     * @var CryptoHelper
     */
    private CryptoHelper $crypto;


    /**
     * Builds the CryptoHelper with a test key.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->crypto = new CryptoHelper(base64_encode(str_repeat("k", 32)));
        $this->createResolver("")->forgetIssuedTokens();

    }//end setUp()


    /**
     * Builds a resolver with the fallback configured.
     *
     * @param string $fallbackToken The service-wide token.
     *
     * @return InMemoryOwnerTokenResolver The resolver.
     */
    private function createResolver(string $fallbackToken): InMemoryOwnerTokenResolver
    {
        return new InMemoryOwnerTokenResolver($this->crypto, $fallbackToken, self::FALLBACK_LOGIN);

    }//end createResolver()


    /**
     * Builds a stored candidate whose token was encrypted with the given helper.
     *
     * @param CryptoHelper $crypto The helper that encrypted the stored token.
     *
     * @return stdClass The candidate.
     */
    private function createCandidate(CryptoHelper $crypto): stdClass
    {
        $candidate = new stdClass();
        $candidate->userId = InMemoryOwnerTokenResolver::USER_ID;
        $candidate->login = "octocat";
        $candidate->encryptedToken = $crypto->encrypt("stored-token");
        return $candidate;

    }//end createCandidate()


    /**
     * A stored integration of the installation wins over the fallback.
     *
     * @return void
     */
    public function testUsesStoredIntegration(): void
    {
        $resolver = $this->createResolver(self::FALLBACK_TOKEN);
        $resolver->candidate = $this->createCandidate($this->crypto);

        $owner = $resolver->resolve(123, "octo-org");

        $this->assertNotNull($owner);
        $this->assertSame("stored-token", $owner->token);
        $this->assertSame("octocat", $owner->login);
        $this->assertSame(OwnerCredentials::SOURCE_DATABASE, $owner->source);
        $this->assertSame(["123:octo-org"], $resolver->lookups);
        $this->assertSame([InMemoryOwnerTokenResolver::USER_ID], $resolver->used);

    }//end testUsesStoredIntegration()


    /**
     * Without a stored integration, the service-wide token is used.
     *
     * @return void
     */
    public function testFallsBackWithoutIntegration(): void
    {
        $resolver = $this->createResolver(self::FALLBACK_TOKEN);

        $owner = $resolver->resolve(123, "octo-org");

        $this->assertNotNull($owner);
        $this->assertSame(self::FALLBACK_TOKEN, $owner->token);
        $this->assertSame(self::FALLBACK_LOGIN, $owner->login);
        $this->assertSame(OwnerCredentials::SOURCE_FALLBACK, $owner->source);

    }//end testFallsBackWithoutIntegration()


    /**
     * A token that can't be decrypted is recorded as an error and skipped.
     *
     * @return void
     */
    public function testRecordsUndecryptableToken(): void
    {
        $resolver = $this->createResolver(self::FALLBACK_TOKEN);
        $resolver->candidate = $this->createCandidate(new CryptoHelper(base64_encode(str_repeat("x", 32))));

        $owner = $resolver->resolve(123, "octo-org");

        $this->assertSame(OwnerCredentials::SOURCE_FALLBACK, $owner?->source);
        $this->assertStringContainsString($resolver->candidate->encryptedToken, $resolver->errors[InMemoryOwnerTokenResolver::USER_ID]);
        $this->assertSame([], $resolver->used);

    }//end testRecordsUndecryptableToken()


    /**
     * A database failure falls back to the service-wide token instead of failing.
     *
     * @return void
     */
    public function testFallsBackWhenDatabaseFails(): void
    {
        $resolver = $this->createResolver(self::FALLBACK_TOKEN);
        $resolver->databaseDown = true;

        $owner = $resolver->resolve(123, "octo-org");

        $this->assertSame(OwnerCredentials::SOURCE_FALLBACK, $owner?->source);
        $this->assertSame(self::FALLBACK_TOKEN, $owner?->token);

    }//end testFallsBackWhenDatabaseFails()


    /**
     * Without a stored integration or a service-wide token, there is no owner.
     *
     * @return void
     */
    public function testReturnsNullWithoutAnySource(): void
    {
        $resolver = $this->createResolver("");

        $this->assertNull($resolver->resolve(123, "octo-org"));

    }//end testReturnsNullWithoutAnySource()


    /**
     * GitHub rejecting a stored token (HTTP 401) marks its integration as an error.
     *
     * @return void
     */
    public function testRecordsRejectedStoredToken(): void
    {
        $resolver = $this->createResolver(self::FALLBACK_TOKEN);
        $resolver->candidate = $this->createCandidate($this->crypto);
        $resolver->resolve(123, "octo-org");

        $recorded = $resolver->recordGitHubError("stored-token", 401, "Bad credentials");

        $this->assertTrue($recorded);
        $this->assertStringContainsString("Bad credentials", $resolver->errors[InMemoryOwnerTokenResolver::USER_ID]);
        $this->assertStringContainsString($resolver->candidate->encryptedToken, $resolver->errors[InMemoryOwnerTokenResolver::USER_ID]);
        $this->assertSame([], $resolver->warnings);
        $this->assertCount(1, $resolver->notified);
        $this->assertStringContainsString("Bad credentials", $resolver->notified[0][2]);
        $this->assertTrue($resolver->notified[0][3], "A rejected token is no longer used.");

        // The rejected token is forgotten: a second error isn't recorded again.
        $this->assertFalse($resolver->recordGitHubError("stored-token", 401, "Bad credentials"));

    }//end testRecordsRejectedStoredToken()


    /**
     * A permission refusal (HTTP 403) is recorded without disabling the token.
     *
     * @return void
     */
    public function testRecordsForbiddenWithoutDisabling(): void
    {
        $resolver = $this->createResolver(self::FALLBACK_TOKEN);
        $resolver->candidate = $this->createCandidate($this->crypto);
        $resolver->resolve(123, "octo-org");

        $recorded = $resolver->recordGitHubError("stored-token", 403, "Resource not accessible by personal access token");

        $this->assertTrue($recorded);
        $this->assertStringContainsString("Resource not accessible", $resolver->warnings[InMemoryOwnerTokenResolver::USER_ID]);
        $this->assertSame([], $resolver->errors);
        $this->assertCount(1, $resolver->notified);
        $this->assertFalse($resolver->notified[0][3], "A token refused for one request is still used.");

    }//end testRecordsForbiddenWithoutDisabling()


    /**
     * Rate limits, other statuses and tokens not read from the database are not recorded.
     *
     * @return void
     */
    public function testIgnoresUnrelatedErrors(): void
    {
        $resolver = $this->createResolver(self::FALLBACK_TOKEN);
        $resolver->candidate = $this->createCandidate($this->crypto);
        $resolver->resolve(123, "octo-org");

        $this->assertFalse($resolver->recordGitHubError("stored-token", 403, "API rate limit exceeded for user ID 1."));
        $this->assertFalse($resolver->recordGitHubError("stored-token", 422, "Validation Failed"));
        $this->assertFalse($resolver->recordGitHubError(self::FALLBACK_TOKEN, 401, "Bad credentials"));
        $this->assertFalse($resolver->recordGitHubError("installation-token", 401, "Bad credentials"));
        $this->assertSame([], $resolver->errors);
        $this->assertSame([], $resolver->warnings);
        $this->assertSame([], $resolver->notified);

    }//end testIgnoresUnrelatedErrors()


    /**
     * The recorded error is cut to the size of the LastError column.
     *
     * @return void
     */
    public function testTruncatesLongErrors(): void
    {
        $resolver = $this->createResolver(self::FALLBACK_TOKEN);
        $resolver->candidate = $this->createCandidate($this->crypto);
        $resolver->resolve(123, "octo-org");

        $resolver->recordGitHubError("stored-token", 403, str_repeat("e", 900));

        $recorded = $resolver->warnings[InMemoryOwnerTokenResolver::USER_ID];
        $this->assertStringStartsWith(sprintf("%s (", str_repeat("e", OwnerTokenResolver::LAST_ERROR_LENGTH)), $recorded);

    }//end testTruncatesLongErrors()


}//end class
