<?php

namespace GuiBranco\GStracciniBot\Library;

/**
 * Thrown when GitHub refuses a write the bot needs to keep a pull request up
 * to date: adding or removing a label, posting or editing a comment.
 */
class GitHubRequestException extends \RuntimeException
{
}//end class
