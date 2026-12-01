<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\InstallationNotFoundException;
use GuiBranco\GStracciniBot\Library\InstallationTokenException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * How a failure is recognised as "the installation no longer exists".
 */
class InstallationNotFoundExceptionTest extends TestCase
{


    /**
     * The exception carries the installation and is still an InstallationTokenException.
     *
     * @return void
     */
    public function testCarriesTheInstallation(): void
    {
        $exception = new InstallationNotFoundException(184790140);

        $this->assertSame(184790140, $exception->installationId);
        $this->assertInstanceOf(InstallationTokenException::class, $exception);
        $this->assertStringContainsString("#184790140", $exception->getMessage());

    }//end testCarriesTheInstallation()


    /**
     * It is found when thrown directly, or wrapped by a handler.
     *
     * @return void
     */
    public function testIsFoundDirectlyOrWrapped(): void
    {
        $gone = new InstallationNotFoundException(42);

        $this->assertSame($gone, InstallationNotFoundException::findIn($gone));
        $this->assertSame($gone, InstallationNotFoundException::findIn(new RuntimeException("wrapped", 0, $gone)));

    }//end testIsFoundDirectlyOrWrapped()


    /**
     * Any other failure isn't taken for a gone installation.
     *
     * @return void
     */
    public function testOtherFailuresAreNotFound(): void
    {
        $this->assertNull(InstallationNotFoundException::findIn(new InstallationTokenException("GitHub is down")));
        $this->assertNull(InstallationNotFoundException::findIn(new RuntimeException("boom")));

    }//end testOtherFailuresAreNotFound()


}//end class
