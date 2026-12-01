<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\UninstalledInstallationRepository;
use PHPUnit\Framework\TestCase;

/**
 * How readTable() leaves out the queued items of uninstalled installations.
 */
class UninstalledInstallationQueueFilterTest extends TestCase
{


    /**
     * Queues scoped by installation leave the uninstalled ones out, keeping rows without one.
     *
     * @return void
     */
    public function testScopedQueueLeavesUninstalledOut(): void
    {
        $this->assertSame(
            " AND (InstallationId IS NULL OR InstallationId NOT IN (184790140,7))",
            UninstalledInstallationRepository::buildQueueFilter("github_pull_requests", [184790140, "7"])
        );

    }//end testScopedQueueLeavesUninstalledOut()


    /**
     * Nothing to leave out, the installations queue itself, and unscoped queues get no condition.
     *
     * @return void
     */
    public function testNoConditionWhenNotApplicable(): void
    {
        $this->assertSame("", UninstalledInstallationRepository::buildQueueFilter("github_pull_requests", []));
        $this->assertSame("", UninstalledInstallationRepository::buildQueueFilter("github_installations", [42]));
        $this->assertSame("", UninstalledInstallationRepository::buildQueueFilter("github_users", [42]));

    }//end testNoConditionWhenNotApplicable()


}//end class
