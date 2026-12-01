<?php

namespace GuiBranco\GStracciniBot\Library;

use Throwable;

/**
 * Thrown when GitHub answers 404 to `POST /app/installations/{id}/access_tokens`: the installation
 * no longer exists (the app was uninstalled, or the account was deleted), so no token can ever be
 * minted for it again and every queued item of that installation is unprocessable.
 */
class InstallationNotFoundException extends InstallationTokenException
{
    /**
     * @param integer        $installationId The installation GitHub no longer knows.
     * @param Throwable|null $previous       The cause, if any.
     */
    public function __construct(public readonly int $installationId, ?Throwable $previous = null)
    {
        parent::__construct("Installation #{$installationId} no longer exists (GitHub answered 404 to the access token request).", 404, $previous);

    }//end __construct()


    /**
     * Finds an InstallationNotFoundException in a failure or the failures that caused it, so a handler
     * that wraps the exception it got still lets the caller see the installation is gone.
     *
     * @param Throwable $failure The failure.
     *
     * @return self|null The exception, or null when the installation isn't what failed.
     */
    public static function findIn(Throwable $failure): ?self
    {
        for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof self) {
                return $current;
            }
        }

        return null;

    }//end findIn()


}//end class
