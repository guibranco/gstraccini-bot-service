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
     * The installation is marked uninstalled, its repositories removed, then its queued items
     * retired (after the removed rows were appended, so those leave the queue too) and its
     * pending confirmations cancelled.
     *
     * @return void
     */
    public function testRetiresEverythingOfTheInstallation(): void
    {
        $repository = new RecordingUninstalledInstallationRepository();
        $revoker    = new InstallationRevoker("2.2.0", $repository);

        $report = $revoker->revoke(184790140, "token request answered 404");

        $this->assertSame(
            [
                "markInstallationUninstalled:184790140",
                "markRepositoriesRemoved:184790140:installation_revoker:2.2.0",
                "retireQueuedItems:184790140",
                "cancelPendingConfirmations:184790140",
            ],
            $repository->calls
        );
        $this->assertTrue($report["installationMarked"]);
        $this->assertSame(3, $report["repositoriesRemoved"]);
        $this->assertSame(["github_pull_requests" => 5, "github_issues" => 2], $report["queuedItemsRetired"]);
        $this->assertSame(1, $report["pendingConfirmationsCancelled"]);

    }//end testRetiresEverythingOfTheInstallation()


    /**
     * The retirement is logged as a warning naming the installation and what was retired.
     *
     * @return void
     */
    public function testLogsTheRetirement(): void
    {
        global $logStream;

        (new InstallationRevoker("2.2.0", new RecordingUninstalledInstallationRepository()))->revoke(7, "gone");

        $entries = $logStream->warnings();
        $this->assertCount(1, $entries);
        $this->assertSame(7, $entries[0]["context"]["installationId"]);
        $this->assertSame(7, $entries[0]["context"]["itemsRetired"]);
        $this->assertSame("installations", $entries[0]["category"]);

    }//end testLogsTheRetirement()


}//end class


/**
 * Records the writes instead of running them.
 */
class RecordingUninstalledInstallationRepository extends UninstalledInstallationRepository
{

    /** @var string[] */
    public array $calls = [];


    /**
     * No database access to build.
     */
    public function __construct()
    {

    }//end __construct()


    public function markInstallationUninstalled(int $installationId): bool
    {
        $this->calls[] = "markInstallationUninstalled:{$installationId}";
        return true;

    }//end markInstallationUninstalled()


    public function markRepositoriesRemoved(int $installationId, string $webhooksHandlerVersion): int
    {
        $this->calls[] = "markRepositoriesRemoved:{$installationId}:{$webhooksHandlerVersion}";
        return 3;

    }//end markRepositoriesRemoved()


    public function retireQueuedItems(int $installationId): array
    {
        $this->calls[] = "retireQueuedItems:{$installationId}";
        return ["github_pull_requests" => 5, "github_issues" => 2];

    }//end retireQueuedItems()


    public function cancelPendingConfirmations(int $installationId): int
    {
        $this->calls[] = "cancelPendingConfirmations:{$installationId}";
        return 1;

    }//end cancelPendingConfirmations()


}//end class
