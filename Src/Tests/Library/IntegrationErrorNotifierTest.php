<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\IntegrationErrorNotifier;
use GuiBranco\GStracciniBot\Library\UserNotification;
use PHPUnit\Framework\TestCase;

/**
 * How IntegrationErrorNotifier tells a user that their stored integration failed.
 */
class IntegrationErrorNotifierTest extends TestCase
{
    private const USER_ID = 42;

    /**
     * Where the notifications go.
     *
     * @var InMemoryNotificationStore
     */
    private ?InMemoryNotificationStore $store = null;

    /**
     * The notifier under test.
     *
     * @var IntegrationErrorNotifier
     */
    private ?IntegrationErrorNotifier $notifier = null;


    /**
     * Sets up the notifier on an in-memory store.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->store    = new InMemoryNotificationStore();
        $this->notifier = new IntegrationErrorNotifier($this->store);

    }//end setUp()


    /**
     * A rejected key notifies its user that it is no longer used.
     *
     * @return void
     */
    public function testNotifiesADisabledKey(): void
    {
        $logged = $this->notifier->notify(self::USER_ID, "GitHub", "guibranco", "HTTP 401: Bad credentials", true);

        $this->assertTrue($logged);
        $notification = array_values($this->store->unreadForUsers)[0];
        $this->assertSame(self::USER_ID, $notification->userId);
        $this->assertSame(UserNotification::TYPE_INTEGRATION_ERROR, $notification->type);
        $this->assertSame("🔑 GitHub integration error", $notification->title);
        $this->assertNull($notification->url);
        $this->assertStringContainsString("The GitHub key stored by **guibranco** can't be used:\nHTTP 401: Bad credentials", $notification->message);
        $this->assertStringContainsString("The bot no longer uses it.", $notification->message);

    }//end testNotifiesADisabledKey()


    /**
     * A key refused for one request is still used, and the message says so.
     *
     * @return void
     */
    public function testNotifiesAKeptKey(): void
    {
        $this->notifier->notify(self::USER_ID, "GitHub", "guibranco", "HTTP 403: Resource not accessible", false);

        $message = array_values($this->store->unreadForUsers)[0]->message;
        $this->assertStringStartsWith("GitHub refused a request made with the key stored by **guibranco**:", $message);
        $this->assertStringContainsString("The key is still used.", $message);

    }//end testNotifiesAKeptKey()


    /**
     * A key that keeps failing updates its unread notification.
     *
     * @return void
     */
    public function testRepeatedErrorUpdatesNotification(): void
    {
        $this->notifier->notify(self::USER_ID, "GitHub", "guibranco", "HTTP 403: first", false);
        $this->notifier->notify(self::USER_ID, "GitHub", "guibranco", "HTTP 401: second", true);

        $this->assertCount(1, $this->store->unreadForUsers);
        $this->assertSame(1, $this->store->updates);
        $this->assertStringContainsString("second", array_values($this->store->unreadForUsers)[0]->message);

    }//end testRepeatedErrorUpdatesNotification()


    /**
     * The provider's error can't open a link, an emphasis, code or HTML in the message.
     *
     * @return void
     */
    public function testEscapesTheError(): void
    {
        $this->notifier->notify(self::USER_ID, "GitHub", "a_b", "[x](javascript:1) `c` <b>\n*d*", true);

        $message = array_values($this->store->unreadForUsers)[0]->message;
        $this->assertStringContainsString("**a\\_b**", $message);
        $this->assertStringContainsString("\\[x\\](javascript:1) \\`c\\` &lt;b&gt; \\*d\\*", $message);

    }//end testEscapesTheError()


    /**
     * A database failure is reported as not logged, not thrown.
     *
     * @return void
     */
    public function testDatabaseFailureIsNotThrown(): void
    {
        $this->store->databaseDown = true;

        $this->assertFalse($this->notifier->notify(self::USER_ID, "AppVeyor", "guibranco", "HTTP 401", true));

    }//end testDatabaseFailureIsNotThrown()


}//end class
