<?php

namespace GuiBranco\GStracciniBot\Library;

use Throwable;

/**
 * Logs an "integration error" notification for the user whose stored integration
 * (a GitHub token, an AppVeyor key, …) was refused or can't be used, for the
 * website/portal to show. One unread notification per provider: a key that keeps
 * failing updates it. A database failure is logged, never thrown: the error is
 * already recorded on the integration itself.
 */
class IntegrationErrorNotifier
{
    use LogsToStream;

    private const LOG_CHANNEL = 'integrations';

    /**
     * Where the notifications are kept.
     *
     * @var NotificationStore
     */
    private NotificationStore $store;


    /**
     * Sets up the notifier.
     *
     * @param NotificationStore|null $store Where the notifications are kept (default: the database).
     */
    public function __construct(?NotificationStore $store = null)
    {
        $this->store = ($store ?? new NotificationStore());

    }//end __construct()


    /**
     * The notification's title; one per provider.
     *
     * @param string $provider The provider, e.g. "GitHub".
     *
     * @return string
     */
    public function title(string $provider): string
    {
        return "🔑 {$provider} integration error";

    }//end title()


    /**
     * The notification's message, in Markdown.
     *
     * @param string $provider The provider, e.g. "GitHub".
     * @param string $login    The login of the user who stored the key.
     * @param string $error    Why the key failed.
     * @param bool   $disabled Whether the key is no longer used.
     *
     * @return string
     */
    public function message(string $provider, string $login, string $error, bool $disabled): string
    {
        $login = $this->escape($login);
        $error = $this->escape($error);

        if ($disabled === false) {
            return "{$provider} refused a request made with the key stored by **{$login}**:\n{$error}\n\n"
                ."The key is still used. Check that it has the permissions the bot needs, or replace it in Integrations.";
        }

        return "The {$provider} key stored by **{$login}** can't be used:\n{$error}\n\n"
            ."The bot no longer uses it. Save a new one in Integrations to use it again.";

    }//end message()


    /**
     * Logs the notification.
     *
     * @param int    $userId   The user whose integration failed.
     * @param string $provider The provider, e.g. "GitHub".
     * @param string $login    The login of the user who stored the key.
     * @param string $error    Why the key failed.
     * @param bool   $disabled Whether the key is no longer used.
     *
     * @return bool Whether it was logged.
     */
    public function notify(int $userId, string $provider, string $login, string $error, bool $disabled): bool
    {
        try {
            $this->store->upsertUnreadForUser(
                new UserNotification(
                    $userId,
                    UserNotification::TYPE_INTEGRATION_ERROR,
                    $this->title($provider),
                    $this->message($provider, $login, $error, $disabled)
                )
            );

            return true;
        } catch (Throwable $e) {
            $context             = [];
            $context['provider'] = $provider;
            $context['login']    = $login;
            $context['error']    = $e->getMessage();
            $this->logToStream('warning', 'Could not log the {provider} integration error notification of {login}: {error}', $context);

            return false;
        }

    }//end notify()


    /**
     * Text from elsewhere (a provider's error, a login), safe inside the Markdown message:
     * on one line, without the characters that would open a link, an emphasis, code or HTML.
     *
     * @param string $value The text.
     *
     * @return string
     */
    private function escape(string $value): string
    {
        $value = preg_replace('/\s+/', ' ', trim($value));

        return str_replace(["\\", "[", "]", "*", "_", "`", "<", ">"], ["\\\\", "\\[", "\\]", "\\*", "\\_", "\\`", "&lt;", "&gt;"], $value);

    }//end escape()


}//end class
