<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\DatabaseException;
use GuiBranco\GStracciniBot\Library\TrustedSenders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Trusted senders whose database access is replaced by an in-memory list.
 */
class InMemoryTrustedSenders extends TrustedSenders
{
    /**
     * The trusted logins, keyed by installation id.
     *
     * @var array<int, string[]>
     */
    public array $trusted = [];

    /**
     * Whether the database is down.
     *
     * @var boolean
     */
    public bool $databaseDown = false;

    /**
     * The lookups made, as "installationId:sender".
     *
     * @var string[]
     */
    public array $lookups = [];


    /**
     * Looks the sender up in the in-memory list.
     *
     * @param int    $installationId The installation.
     * @param string $sender         The sender's login.
     *
     * @return boolean
     */
    protected function readTrustedOnInstallation(int $installationId, string $sender): bool
    {
        $this->lookups[] = "{$installationId}:{$sender}";
        if ($this->databaseDown === true) {
            throw new DatabaseException('Failed to connect to MySQL');
        }

        return TrustedSenders::contains($sender, ($this->trusted[$installationId] ?? []));

    }//end readTrustedOnInstallation()


}//end class


/**
 * Tests the trusted pull request senders.
 */
class TrustedSendersTest extends TestCase
{


    /**
     * Valid GitHub logins.
     *
     * @return array<string, array{string}>
     */
    public static function validLogins(): array
    {
        return [
            'user'             => ['guibranco'],
            'hyphenated user'  => ['some-user-1'],
            'single character' => ['a'],
            'bot'              => ['dependabot[bot]'],
            'hyphenated bot'   => ['renovate-bot[bot]'],
            '39 characters'    => [str_repeat('a', 39)],
            '39 + bot suffix'  => [str_repeat('a', 34).'[bot]'],
        ];

    }//end validLogins()


    /**
     * Invalid GitHub logins.
     *
     * @return array<string, array{string}>
     */
    public static function invalidLogins(): array
    {
        return [
            'empty'             => [''],
            'leading hyphen'    => ['-user'],
            'trailing hyphen'   => ['user-'],
            'double hyphen'     => ['some--user'],
            'space'             => ['some user'],
            'at sign'           => ['@guibranco'],
            'slash'             => ['owner/repo'],
            'too long'          => [str_repeat('a', 40)],
            'bot only'          => ['[bot]'],
            'bot in the middle' => ['a[bot]b'],
            'sql'               => ["x' OR '1'='1"],
        ];

    }//end invalidLogins()


    /**
     * Accepts valid logins.
     *
     * @param string $login The login.
     *
     * @return void
     */
    #[DataProvider('validLogins')]
    public function testValidLogins(string $login): void
    {
        $this->assertTrue(TrustedSenders::isValidLogin($login));

    }//end testValidLogins()


    /**
     * Rejects invalid logins.
     *
     * @param string $login The login.
     *
     * @return void
     */
    #[DataProvider('invalidLogins')]
    public function testInvalidLogins(string $login): void
    {
        $this->assertFalse(TrustedSenders::isValidLogin($login));

    }//end testInvalidLogins()


    /**
     * The built-in senders are the auto review submitters of the config.
     *
     * @return void
     */
    public function testBuiltInSendersAreTheAutoReviewSubmitters(): void
    {
        $config = json_decode('{"pullRequests":{"autoReviewSubmitters":["dependabot[bot]","depfu[bot]"],"autoMergeSubmitters":["guibranco"]}}');

        $this->assertSame(['dependabot[bot]', 'depfu[bot]'], TrustedSenders::builtIn($config));
        $this->assertSame([], TrustedSenders::builtIn(json_decode('{}')));

    }//end testBuiltInSendersAreTheAutoReviewSubmitters()


    /**
     * Logins are compared ignoring case, as GitHub does.
     *
     * @return void
     */
    public function testContainsIgnoresCase(): void
    {
        $this->assertTrue(TrustedSenders::contains('Dependabot[bot]', ['dependabot[bot]']));
        $this->assertFalse(TrustedSenders::contains('depfu[bot]', ['dependabot[bot]']));
        $this->assertFalse(TrustedSenders::contains('depfu[bot]', []));

    }//end testContainsIgnoresCase()


    /**
     * A sender is trusted on the installations whose users added it, and only there.
     *
     * @return void
     */
    public function testTrustedOnTheInstallationsWhoseUsersAddedTheSender(): void
    {
        $senders = new InMemoryTrustedSenders();
        $senders->trusted = [10 => ['renovate[bot]']];

        $this->assertTrue($senders->isTrustedOnInstallation(10, 'renovate[bot]'));
        $this->assertFalse($senders->isTrustedOnInstallation(11, 'renovate[bot]'));
        $this->assertFalse($senders->isTrustedOnInstallation(10, 'someone'));

    }//end testTrustedOnTheInstallationsWhoseUsersAddedTheSender()


    /**
     * Nothing is looked up for an invalid sender or installation.
     *
     * @return void
     */
    public function testNoLookupForAnInvalidSenderOrInstallation(): void
    {
        $senders = new InMemoryTrustedSenders();

        $this->assertFalse($senders->isTrustedOnInstallation(10, 'not a login'));
        $this->assertFalse($senders->isTrustedOnInstallation(0, 'renovate[bot]'));
        $this->assertSame([], $senders->lookups);

    }//end testNoLookupForAnInvalidSenderOrInstallation()


    /**
     * Trust is never granted when the list can't be read.
     *
     * @return void
     */
    public function testNotTrustedWhenTheDatabaseIsDown(): void
    {
        $senders = new InMemoryTrustedSenders();
        $senders->trusted = [10 => ['renovate[bot]']];
        $senders->databaseDown = true;

        $this->assertFalse($senders->isTrustedOnInstallation(10, 'renovate[bot]'));
        $this->assertSame(['10:renovate[bot]'], $senders->lookups);

    }//end testNotTrustedWhenTheDatabaseIsDown()


}//end class
