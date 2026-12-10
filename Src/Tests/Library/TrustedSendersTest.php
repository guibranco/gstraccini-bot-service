<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\DatabaseException;
use GuiBranco\GStracciniBot\Library\TrustedSenderMatch;
use GuiBranco\GStracciniBot\Library\TrustedSenders;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Trusted senders whose database access is replaced by an in-memory list.
 */
class InMemoryTrustedSenders extends TrustedSenders
{
    /**
     * The users who trusted each sender, keyed by installation id then sender.
     *
     * @var array<int, array<string, string[]>>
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
     * @return string[]|null
     */
    protected function readTrustedBy(int $installationId, string $sender): ?array
    {
        $this->lookups[] = "{$installationId}:{$sender}";
        if ($this->databaseDown === true) {
            throw new DatabaseException('Failed to connect to MySQL');
        }

        return ($this->trusted[$installationId][$sender] ?? null);

    }//end readTrustedBy()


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
        $this->assertTrue((new TrustedSenders())->isValidLogin($login));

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
        $this->assertFalse((new TrustedSenders())->isValidLogin($login));

    }//end testInvalidLogins()


    /**
     * The built-in senders are the auto review and auto merge submitters of the config.
     *
     * @return void
     */
    public function testBuiltInAreReviewAndMergeSubmitters(): void
    {
        $senders = new TrustedSenders();
        $config = json_decode(
            '{"pullRequests":{"autoReviewSubmitters":["dependabot[bot]","depfu[bot]"],'
            .'"autoMergeSubmitters":["depfu[bot]","guibranco"]}}'
        );

        $this->assertSame(['dependabot[bot]', 'depfu[bot]', 'guibranco'], $senders->builtIn($config));
        $this->assertSame([], $senders->builtIn(json_decode('{}')));

    }//end testBuiltInAreReviewAndMergeSubmitters()


    /**
     * Logins are compared ignoring case, as GitHub does.
     *
     * @return void
     */
    public function testContainsIgnoresCase(): void
    {
        $senders = new TrustedSenders();

        $this->assertTrue($senders->contains('Dependabot[bot]', ['dependabot[bot]']));
        $this->assertFalse($senders->contains('depfu[bot]', ['dependabot[bot]']));
        $this->assertFalse($senders->contains('depfu[bot]', []));

    }//end testContainsIgnoresCase()


    /**
     * A sender is trusted on the installations whose users added it, and only there.
     *
     * @return void
     */
    public function testTrustedOnlyWhereAUserAddedIt(): void
    {
        $senders = new InMemoryTrustedSenders();
        $senders->trusted = [10 => ['renovate[bot]' => ['alice', 'bob']]];

        $match = $senders->findOnInstallation(10, 'renovate[bot]');
        $this->assertTrue($match->trusted);
        $this->assertSame(['alice', 'bob'], $match->trustedBy);
        $this->assertFalse($senders->findOnInstallation(11, 'renovate[bot]')->trusted);
        $this->assertFalse($senders->findOnInstallation(10, 'someone')->trusted);

    }//end testTrustedOnlyWhereAUserAddedIt()


    /**
     * Nothing is looked up for an invalid sender or installation.
     *
     * @return void
     */
    public function testNoLookupForInvalidInput(): void
    {
        $senders = new InMemoryTrustedSenders();

        $this->assertFalse($senders->findOnInstallation(10, 'not a login')->trusted);
        $this->assertFalse($senders->findOnInstallation(0, 'renovate[bot]')->trusted);
        $this->assertSame([], $senders->lookups);

    }//end testNoLookupForInvalidInput()


    /**
     * Trust is never granted when the list can't be read.
     *
     * @return void
     */
    public function testNotTrustedWhenTheDatabaseIsDown(): void
    {
        $senders = new InMemoryTrustedSenders();
        $senders->trusted = [10 => ['renovate[bot]' => ['alice']]];
        $senders->databaseDown = true;

        $this->assertFalse($senders->findOnInstallation(10, 'renovate[bot]')->trusted);
        $this->assertSame(['10:renovate[bot]'], $senders->lookups);

    }//end testNotTrustedWhenTheDatabaseIsDown()


    /**
     * Only the users who trusted the sender may approve as owner; a user without a known login gives trust
     * without the owner's approval.
     *
     * @return void
     */
    public function testOnlyTrustingUsersMayApprove(): void
    {
        $match = new TrustedSenderMatch(true, ['alice']);

        $this->assertTrue($match->isTrustedBy('Alice'));
        $this->assertFalse($match->isTrustedBy('bob'));
        $this->assertFalse($match->isTrustedBy(null));
        $this->assertFalse((new TrustedSenderMatch(true, []))->isTrustedBy('alice'));

    }//end testOnlyTrustingUsersMayApprove()


}//end class
