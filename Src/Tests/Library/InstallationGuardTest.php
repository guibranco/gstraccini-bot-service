<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\InstallationGuard;
use GuiBranco\GStracciniBot\Library\InstallationNotFoundException;
use GuiBranco\GStracciniBot\Library\InstallationRevoker;
use GuiBranco\GStracciniBot\Tests\Handlers\LogStreamSpy;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

/**
 * How a batch's handler is guarded against installations GitHub no longer knows.
 */
class InstallationGuardTest extends TestCase
{
    private const GONE_ID = 184790140;

    private const OTHER_ID = 31337;

    /**
     * The guard under test, with a recording revoker.
     *
     * @var InstallationGuard
     */
    private InstallationGuard $guard;

    /**
     * The revoker the guard uses.
     *
     * @var FakeRevoker
     */
    private FakeRevoker $revoker;

    /**
     * The installations the handler was called for, in order.
     *
     * @var array<integer>
     */
    private array $handled = [];


    /**
     * Builds the guard with a recording revoker and a log stream.
     *
     * @return void
     */
    protected function setUp(): void
    {
        global $logStream;

        $logStream     = new LogStreamSpy();
        $this->handled = [];
        $this->revoker = new FakeRevoker();
        $this->guard   = new InstallationGuard();
        $this->guard->setRevoker($this->revoker);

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
     * A gone installation is retired once, its item counts as handled, and its other items of the
     * batch are skipped while the other installations' items are still handled.
     *
     * @return void
     */
    public function testRetiresGoneAndSkipsItsItems(): void
    {
        $guarded = $this->guard->guard($this->handler(null));

        $guarded($this->item(self::GONE_ID));
        $guarded($this->item(self::GONE_ID));
        $guarded($this->item(7));

        $this->assertSame([self::GONE_ID], $this->revoker->revoked);
        $this->assertSame([self::GONE_ID, 7], $this->handled);

    }//end testRetiresGoneAndSkipsItsItems()


    /**
     * The exception is recognised when a handler wrapped it.
     *
     * @return void
     */
    public function testRecognisesWrappedException(): void
    {
        $guarded = $this->guard->guard($this->handler('wrap'));

        $guarded($this->item(self::GONE_ID));

        $this->assertSame([self::GONE_ID], $this->revoker->revoked);

    }//end testRecognisesWrappedException()


    /**
     * Any other failure still fails the item, and nothing is retired.
     *
     * @return void
     */
    public function testOtherFailuresAreRethrown(): void
    {
        $guarded = $this->guard->guard($this->handler('other'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('GitHub is down');

        try {
            $guarded($this->item(self::GONE_ID));
        } finally {
            $this->assertSame([], $this->revoker->revoked);
        }

    }//end testOtherFailuresAreRethrown()


    /**
     * A token 404 for another installation than the item's still fails the item, and nothing is
     * retired.
     *
     * @return void
     */
    public function testOtherInstallationGoneFailsTheItem(): void
    {
        $guarded = $this->guard->guard($this->handler(null));

        $this->expectException(InstallationNotFoundException::class);

        try {
            $guarded($this->item(self::OTHER_ID));
        } finally {
            $this->assertSame([], $this->revoker->revoked);
        }

    }//end testOtherInstallationGoneFailsTheItem()


    /**
     * A new batch handles the installation again (readTable() leaves it out from then on).
     *
     * @return void
     */
    public function testNewBatchStartsOver(): void
    {
        $first = $this->guard->guard($this->handler(null));
        $first($this->item(self::GONE_ID));

        $second = $this->guard->guard($this->handler(null));
        $second($this->item(self::GONE_ID));

        $this->assertSame([self::GONE_ID, self::GONE_ID], $this->revoker->revoked);

    }//end testNewBatchStartsOver()


    /**
     * A handler that records the installations it is called for. For the gone installation it fails
     * with InstallationNotFoundException (null), the same wrapped ('wrap'), or another failure
     * ('other'); for OTHER_ID it fails because the gone installation's token was refused.
     *
     * @param string|null $failure How it fails for the gone installation.
     *
     * @return callable The handler.
     */
    private function handler(?string $failure): callable
    {
        return function (object $item) use ($failure): void {
            $this->handled[] = $item->InstallationId;
            if ($item->InstallationId === self::OTHER_ID) {
                throw new InstallationNotFoundException(self::GONE_ID);
            }

            if ($item->InstallationId !== self::GONE_ID) {
                return;
            }

            $gone = new InstallationNotFoundException(self::GONE_ID);
            if ($failure === 'other') {
                throw new RuntimeException('GitHub is down');
            }

            if ($failure === 'wrap') {
                throw new RuntimeException('Batch failed', 0, $gone);
            }

            throw $gone;
        };

    }//end handler()


    /**
     * A queued item of an installation.
     *
     * @param integer $installationId The installation.
     *
     * @return object The item.
     */
    private function item(int $installationId): object
    {
        $item = new stdClass();
        $item->InstallationId = $installationId;

        return $item;

    }//end item()


}//end class


/**
 * Records the installations it is asked to retire instead of writing to the database.
 */
class FakeRevoker extends InstallationRevoker
{
    private const REASON_KEY = 'reason';

    /**
     * The installations retired, in order.
     *
     * @var array<integer>
     */
    public array $revoked = [];


    /**
     * No database access to build.
     */
    public function __construct()
    {

    }//end __construct()


    /**
     * Records the installation.
     *
     * @param integer $installationId The installation.
     * @param string  $reason         Why.
     *
     * @return array An empty report.
     */
    public function revoke(int $installationId, string $reason): array
    {
        $this->revoked[] = $installationId;
        $report = [];
        $report[self::REASON_KEY] = $reason;

        return $report;

    }//end revoke()


}//end class
