<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\GitHubAccount;
use GuiBranco\GStracciniBot\Library\GitHubAccountLookup;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A lookup whose GitHub answers and cache live in memory.
 */
class InMemoryGitHubAccountLookup extends GitHubAccountLookup
{
    /**
     * The answer per URL: [status, body].
     *
     * @var array<string, array{0: int, 1: string}>
     */
    public array $answers = [];

    /**
     * The URLs requested.
     *
     * @var string[]
     */
    public array $requested = [];

    /**
     * The cached accounts.
     *
     * @var array<string, GitHubAccount>
     */
    public array $cache = [];


    /**
     * Answers from memory.
     *
     * @param string $url The URL.
     *
     * @return array{0: int, 1: string}
     */
    protected function fetch(string $url): array
    {
        $this->requested[] = $url;

        return ($this->answers[$url] ?? [0, '']);

    }//end fetch()


    /**
     * Reads the in-memory cache.
     *
     * @param string $key The cache key.
     *
     * @return GitHubAccount|null
     */
    protected function cacheFetch(string $key): ?GitHubAccount
    {
        return ($this->cache[$key] ?? null);

    }//end cacheFetch()


    /**
     * Writes the in-memory cache.
     *
     * @param string        $key     The cache key.
     * @param GitHubAccount $account The account.
     *
     * @return void
     */
    protected function cacheStore(string $key, GitHubAccount $account): void
    {
        $this->cache[$key] = $account;

    }//end cacheStore()


}//end class


/**
 * Tests the GitHub account lookup.
 */
class GitHubAccountLookupTest extends TestCase
{
    private const RENOVATE_URL = 'https://api.github.com/users/renovate%5Bbot%5D';


    /**
     * A bot account is found with its id, its login as GitHub spells it and its type, and then cached.
     *
     * @return void
     */
    public function testFindsAndCachesTheAccount(): void
    {
        $lookup = new InMemoryGitHubAccountLookup();
        $lookup->answers[self::RENOVATE_URL] = [200, '{"login":"renovate[bot]","id":29139614,"type":"Bot"}'];

        $account = $lookup->find('renovate[bot]');
        $again = $lookup->find('Renovate[bot]');

        $this->assertSame(29139614, $account->accountId);
        $this->assertSame('renovate[bot]', $account->login);
        $this->assertSame('Bot', $account->type);
        $this->assertSame($account, $again);
        $this->assertCount(1, $lookup->requested);

    }//end testFindsAndCachesTheAccount()


    /**
     * Adding a sender looks the login up afresh: a cached account may since have renamed and its login been claimed.
     *
     * @return void
     */
    public function testFreshLookupBypassesTheCache(): void
    {
        $lookup = new InMemoryGitHubAccountLookup();
        $lookup->cache['gstraccini:github-account:renovate[bot]'] = new GitHubAccount(1, 'renovate[bot]', 'User');
        $lookup->answers[self::RENOVATE_URL] = [200, '{"login":"renovate[bot]","id":29139614,"type":"Bot"}'];

        $this->assertSame(1, $lookup->find('renovate[bot]')->accountId);
        $this->assertSame(29139614, $lookup->findFresh('renovate[bot]')->accountId);
        $this->assertCount(1, $lookup->requested);

    }//end testFreshLookupBypassesTheCache()


    /**
     * An unknown login is not an error.
     *
     * @return void
     */
    public function testUnknownLoginIsNull(): void
    {
        $lookup = new InMemoryGitHubAccountLookup();
        $lookup->answers['https://api.github.com/users/nobody-here'] = [404, '{"message":"Not Found"}'];

        $this->assertNull($lookup->find('nobody-here'));
        $this->assertSame([], $lookup->cache);

    }//end testUnknownLoginIsNull()


    /**
     * A rate limit or an unreachable GitHub is an error, never a missing account.
     *
     * @return void
     */
    public function testGitHubUnavailableThrows(): void
    {
        $lookup = new InMemoryGitHubAccountLookup();
        $lookup->answers[self::RENOVATE_URL] = [403, '{"message":"API rate limit exceeded"}'];

        $this->expectException(RuntimeException::class);
        $lookup->find('renovate[bot]');

    }//end testGitHubUnavailableThrows()


    /**
     * The avatar is built from the account id, which works for [bot] accounts too.
     *
     * @return void
     */
    public function testAvatarUrlUsesTheAccountId(): void
    {
        $account = new GitHubAccount(49699333, 'dependabot[bot]', 'Bot');

        $this->assertSame('https://avatars.githubusercontent.com/u/49699333?v=4&s=64', $account->avatarUrl());

    }//end testAvatarUrlUsesTheAccountId()


}//end class
