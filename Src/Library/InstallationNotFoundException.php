<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Thrown when GitHub answers 404 to `POST /app/installations/{id}/access_tokens`: the installation
 * no longer exists (the app was uninstalled, or the account was deleted), so no token can ever be
 * minted for it again and every queued item of that installation is unprocessable.
 */
class InstallationNotFoundException extends InstallationTokenException
{
    private const HTTP_NOT_FOUND = 404;

    /**
     * The installation GitHub no longer knows.
     *
     * @var integer
     */
    public readonly int $installationId;


    /**
     * Builds the exception for an installation.
     *
     * @param integer $installationId The installation GitHub no longer knows.
     */
    public function __construct(int $installationId)
    {
        $message = "Installation #{$installationId} no longer exists (its access token request answered 404).";
        parent::__construct($message, self::HTTP_NOT_FOUND);
        $this->installationId = $installationId;

    }//end __construct()


}//end class
