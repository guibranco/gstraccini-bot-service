<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\UninstalledInstallationRepository;
use PHPUnit\Framework\TestCase;

/**
 * How readTable() leaves out the queued items of uninstalled installations.
 */
class UninstalledQueueFilterTest extends TestCase
{
    private const PULL_REQUESTS = 'github_pull_requests';


    /**
     * Queues scoped by installation leave the uninstalled ones out, keeping rows without one.
     *
     * @return void
     */
    public function testScopedQueueLeavesUninstalledOut(): void
    {
        $repository = new UninstalledInstallationRepository();
        $ids        = [];
        $ids[]      = 184790140;
        $ids[]      = '7';

        $this->assertTrue($repository->isInstallationScopedQueue(self::PULL_REQUESTS));
        $this->assertSame(
            ' AND (InstallationId IS NULL OR InstallationId NOT IN (184790140,7))',
            $repository->buildQueueFilter(self::PULL_REQUESTS, $ids)
        );

    }//end testScopedQueueLeavesUninstalledOut()


    /**
     * Nothing to leave out, the installations queue itself, and unscoped queues get no condition.
     *
     * @return void
     */
    public function testNoConditionWhenNotApplicable(): void
    {
        $repository = new UninstalledInstallationRepository();
        $ids        = [];
        $ids[]      = 42;

        $this->assertSame('', $repository->buildQueueFilter(self::PULL_REQUESTS, []));
        $this->assertSame('', $repository->buildQueueFilter('github_installations', $ids));
        $this->assertSame('', $repository->buildQueueFilter('github_users', $ids));
        $this->assertFalse($repository->isInstallationScopedQueue('github_users'));

    }//end testNoConditionWhenNotApplicable()


}//end class
