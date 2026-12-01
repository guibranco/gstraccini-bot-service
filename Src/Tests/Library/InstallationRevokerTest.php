<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\InstallationRevoker;
use GuiBranco\GStracciniBot\Library\UninstalledInstallationRepository;
use GuiBranco\GStracciniBot\Tests\Handlers\LogStreamSpy;
use PHPUnit\Framework\TestCase;

/**
 * What retiring an installation GitHub no longer knows writes, and in which order.
 */
class InstallationRevokerTest extends TestCase
{
    private const INSTALLATION_ID = 184790140;


    /**
     * Gives the revoker a log stream to write to.
     *
     * @return void
     */
    protected function setUp(): void
    {
        global $logStream;

        $logStream = new LogStreamSpy();

    }//end setUp()


    /**
     * Leaves the other tests without a log stream.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        global $logStream;

        $logStream = null;

    }//end tearDown()


    /**
     * The repositories are removed, then the queued items retired (after the removed rows were
     * appended, so those leave the queue too) and the pending confirmations cancelled; the
     * installation is marked uninstalled last, so a failed step leaves it to be retried.
     *
     * @return void
     */
    public function testRetiresEverythingOfTheInstallation(): void
    {
        $repository = new FakeUninstalledRepository();
        $revoker    = new InstallationRevoker('2.2.0', $repository);

        $report = $revoker->revoke(self::INSTALLATION_ID, 'token request answered 404');

        $expected   = [];
        $expected[] = sprintf('markRepositoriesRemoved:%d:installation_revoker:2.2.0', self::INSTALLATION_ID);
        $expected[] = sprintf('retireQueuedItems:%d', self::INSTALLATION_ID);
        $expected[] = sprintf('cancelPendingConfirmations:%d', self::INSTALLATION_ID);
        $expected[] = sprintf('markInstallationUninstalled:%d', self::INSTALLATION_ID);
        $this->assertSame($expected, $repository->calls);
        $this->assertTrue($report['installationMarked']);
        $this->assertSame(3, $report['repositoriesRemoved']);
        $this->assertSame(7, array_sum($report['queuedItemsRetired']));
        $this->assertSame(1, $report['confirmationsCancelled']);

    }//end testRetiresEverythingOfTheInstallation()


    /**
     * The retirement is logged as a warning naming the installation and what was retired.
     *
     * @return void
     */
    public function testLogsTheRetirement(): void
    {
        global $logStream;

        (new InstallationRevoker('2.2.0', new FakeUninstalledRepository()))->revoke(7, 'gone');

        $warnings = $logStream->warnings();
        $this->assertCount(1, $warnings);
        $this->assertSame(7, $warnings[0]['context']['installationId']);
        $this->assertSame(7, $warnings[0]['context']['itemsRetired']);
        $this->assertSame('installations', $warnings[0]['category']);

    }//end testLogsTheRetirement()


}//end class


/**
 * Records the writes instead of running them.
 */
class FakeUninstalledRepository extends UninstalledInstallationRepository
{
    private const REPOSITORIES_REMOVED = 3;

    /**
     * The writes asked for, in order.
     *
     * @var array<string>
     */
    public array $calls = [];


    /**
     * No database access to build.
     */
    public function __construct()
    {

    }//end __construct()


    /**
     * Records the call.
     *
     * @param integer $installationId The installation.
     *
     * @return boolean Always true.
     */
    public function markInstallationUninstalled(int $installationId): bool
    {
        $this->calls[] = "markInstallationUninstalled:{$installationId}";
        return true;

    }//end markInstallationUninstalled()


    /**
     * Records the call.
     *
     * @param integer $installationId The installation.
     * @param string  $handlerVersion Stamped on the rows written.
     *
     * @return integer Three repositories.
     */
    public function markRepositoriesRemoved(int $installationId, string $handlerVersion): int
    {
        $this->calls[] = "markRepositoriesRemoved:{$installationId}:{$handlerVersion}";
        return self::REPOSITORIES_REMOVED;

    }//end markRepositoriesRemoved()


    /**
     * Records the call.
     *
     * @param integer $installationId The installation.
     *
     * @return array<string, integer> Five pull requests and two issues.
     */
    public function retireQueuedItems(int $installationId): array
    {
        $this->calls[] = "retireQueuedItems:{$installationId}";
        $retired = [];
        $retired['github_pull_requests'] = 5;
        $retired['github_issues'] = 2;

        return $retired;

    }//end retireQueuedItems()


    /**
     * Records the call.
     *
     * @param integer $installationId The installation.
     *
     * @return integer One confirmation.
     */
    public function cancelPendingConfirmations(int $installationId): int
    {
        $this->calls[] = "cancelPendingConfirmations:{$installationId}";
        return 1;

    }//end cancelPendingConfirmations()


}//end class
