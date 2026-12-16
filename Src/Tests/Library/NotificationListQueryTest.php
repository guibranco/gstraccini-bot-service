<?php

namespace GuiBranco\GStracciniBot\Tests\Library;

use GuiBranco\GStracciniBot\Library\NotificationListQuery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The SQL and parameters behind GET /v1/notifications and its read action.
 *
 * The behaviour tests run the queries against an in-memory SQLite copy of the two tables they
 * read. The "all" query is left out of those: MariaDB accepts parenthesised UNION members with
 * their own ORDER BY / LIMIT, SQLite doesn't, so its shape is checked as text instead.
 */
class NotificationListQueryTest extends TestCase
{
    /** The user whose notifications are listed. */
    private const USER = 7;

    /** Their installation. */
    private const INSTALLATION = 100;

    /**
     * In-memory SQLite copy of the tables the queries read.
     *
     * @var PDO
     */
    private PDO $pdo;

    /**
     * The query builder under test.
     *
     * @var NotificationListQuery
     */
    private NotificationListQuery $query;


    /**
     * Valid and invalid userId values.
     *
     * @return array<string, array{0: mixed, 1: int|null}>
     */
    public static function userIds(): array
    {
        return [
            'digits'        => ['42', 42],
            'zero'          => ['0', 0],
            'int'           => [42, 42],
            'missing'       => [null, null],
            'empty'         => ['', null],
            'negative'      => ['-1', null],
            'negative int'  => [-1, null],
            'decimal'       => ['4.2', null],
            'not a number'  => ['abc', null],
            'array'         => [['42'], null],
        ];

    }//end userIds()


    /**
     * The userId must be a whole, non-negative number.
     *
     * @param mixed    $raw      The raw parameter.
     * @param int|null $expected The parsed id, or null.
     *
     * @return void
     */
    #[DataProvider('userIds')]
    public function testParseUserId(mixed $raw, ?int $expected): void
    {
        $this->assertSame($expected, $this->query->parseUserId($raw));

    }//end testParseUserId()


    /**
     * Without a status the list is the unread one; an unknown status is rejected.
     *
     * @return void
     */
    public function testParseStatus(): void
    {
        $this->assertSame('unread', $this->query->parseStatus(null));
        $this->assertSame('unread', $this->query->parseStatus('unread'));
        $this->assertSame('read', $this->query->parseStatus('read'));
        $this->assertSame('all', $this->query->parseStatus('all'));
        $this->assertNull($this->query->parseStatus('READ'));
        $this->assertNull($this->query->parseStatus('archived'));
        $this->assertNull($this->query->parseStatus(['read']));

    }//end testParseStatus()


    /**
     * Each query takes the user id once per scope it applies.
     *
     * @return void
     */
    public function testBindTypesMatchThePlaceholders(): void
    {
        foreach (NotificationListQuery::STATUSES as $status) {
            [$sql, $types] = $this->query->listQuery($status);
            $this->assertSame(strlen($types), substr_count($sql, '?'), $status);
            $this->assertMatchesRegularExpression('/^i+$/', $types, $status);
        }

        $this->assertSame(3, substr_count($this->query->markReadQuery(), '?'));

    }//end testBindTypesMatchThePlaceholders()


    /**
     * "all" is the unread list plus the read history, newest first.
     *
     * @return void
     */
    public function testAllCombinesUnreadAndTheLimitedReadHistory(): void
    {
        [$sql] = $this->query->listQuery('all');

        $this->assertStringContainsString('UNION ALL', $sql);
        $this->assertStringContainsString('WHERE IsRead = FALSE', $sql);
        $this->assertStringContainsString(
            'WHERE IsRead = TRUE',
            $sql
        );
        $this->assertStringContainsString(
            'ORDER BY ReadAt DESC LIMIT ' . NotificationListQuery::READ_LIMIT,
            $sql
        );
        $this->assertStringEndsWith('ORDER BY CreatedAt DESC', $sql);

    }//end testAllCombinesUnreadAndTheLimitedReadHistory()


    /**
     * The unread list holds the user's unread notifications only, newest first.
     *
     * @return void
     */
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testUnreadListsOnlyTheUsersUnreadNewestFirst(): void
    {
        $this->insert(1, self::INSTALLATION, null, false, null, '2026-12-01 10:00:00');
        $this->insert(2, self::INSTALLATION, null, false, null, '2026-12-03 10:00:00');
        $this->insert(3, self::INSTALLATION, null, true, '2026-12-04 10:00:00', '2026-12-02 10:00:00');
        $this->insert(4, 999, null, false, null, '2026-12-05 10:00:00');
        $this->insert(5, null, self::USER, false, null, '2026-12-02 10:00:00');
        $this->insert(6, null, 8, false, null, '2026-12-06 10:00:00');

        $this->assertSame([2, 5, 1], $this->sequences('unread'));

    }//end testUnreadListsOnlyTheUsersUnreadNewestFirst()


    /**
     * The read history is sorted by when each was read, not when it was created.
     *
     * @return void
     */
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testReadIsOrderedByReadAtNotCreatedAt(): void
    {
        $this->insert(1, self::INSTALLATION, null, true, '2026-12-10 10:00:00', '2026-12-01 10:00:00');
        $this->insert(2, self::INSTALLATION, null, true, '2026-12-08 10:00:00', '2026-12-09 10:00:00');
        $this->insert(3, null, self::USER, true, '2026-12-09 10:00:00', '2026-12-05 10:00:00');
        $this->insert(4, self::INSTALLATION, null, false, null, '2026-12-11 10:00:00');
        $this->insert(5, 999, null, true, '2026-12-12 10:00:00', '2026-12-01 10:00:00');

        $this->assertSame([1, 3, 2], $this->sequences('read'));

    }//end testReadIsOrderedByReadAtNotCreatedAt()


    /**
     * Only the most recently read notifications are listed.
     *
     * @return void
     */
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testReadIsLimitedToTheMostRecentlyRead(): void
    {
        $total = (NotificationListQuery::READ_LIMIT + 5);
        for ($sequence = 1; $sequence <= $total; $sequence++) {
            $readAt = date('Y-m-d H:i:s', (strtotime('2026-01-01 00:00:00') + ($sequence * 60)));
            $this->insert($sequence, self::INSTALLATION, null, true, $readAt, '2026-01-01 00:00:00');
        }

        $listed = $this->sequences('read');

        $this->assertCount(NotificationListQuery::READ_LIMIT, $listed);
        $this->assertSame($total, $listed[0]);
        $this->assertSame(6, end($listed));

    }//end testReadIsLimitedToTheMostRecentlyRead()


    /**
     * A user can mark their own or their installation's notification as read, once.
     *
     * @return void
     */
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testMarkReadFlagsANotificationTheUserCanSee(): void
    {
        $this->insert(1, self::INSTALLATION, null, false, null, '2026-12-01 10:00:00');
        $this->insert(2, null, self::USER, false, null, '2026-12-01 10:00:00');

        $this->assertSame(1, $this->markRead(1, self::USER));
        $this->assertSame(1, $this->markRead(2, self::USER));
        $this->assertSame(0, $this->markRead(1, self::USER), 'already read');
        // Both were read at the same NOW(), so their order between them is not defined.
        $this->assertEqualsCanonicalizing([1, 2], $this->sequences('read'));

    }//end testMarkReadFlagsANotificationTheUserCanSee()


    /**
     * Another user's notification, or one of an installation the user has left, isn't touched.
     *
     * @return void
     */
    #[RequiresPhpExtension('pdo_sqlite')]
    public function testMarkReadIgnoresNotificationsOutsideTheUsersScope(): void
    {
        $this->insert(1, 999, null, false, null, '2026-12-01 10:00:00');
        $this->insert(2, null, 8, false, null, '2026-12-01 10:00:00');
        $this->insert(3, 200, null, false, null, '2026-12-01 10:00:00');
        $this->pdo->exec("INSERT INTO user_installations VALUES (" . self::USER . ", 200, '2026-11-01 00:00:00')");

        $this->assertSame(0, $this->markRead(1, self::USER));
        $this->assertSame(0, $this->markRead(2, self::USER));
        $this->assertSame(0, $this->markRead(3, self::USER));

        $unread = (int) $this->pdo->query("SELECT COUNT(*) FROM notifications WHERE IsRead = FALSE")->fetchColumn();
        $this->assertSame(3, $unread);

    }//end testMarkReadIgnoresNotificationsOutsideTheUsersScope()


    /**
     * Creates the two tables the queries read, with the user in one installation.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->query = new NotificationListQuery();

        if (extension_loaded('pdo_sqlite') === false) {
            return;
        }

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->sqliteCreateFunction('NOW', static fn (): string => '2026-12-16 12:00:00', 0);
        $this->pdo->exec(
            "CREATE TABLE notifications (Sequence INTEGER PRIMARY KEY, RepositoryOwner TEXT,
            RepositoryName TEXT, InstallationId INTEGER, UserId INTEGER, Type TEXT, Title TEXT,
            Message TEXT, Url TEXT, PullRequestId INTEGER, PullRequestNumber INTEGER,
            PullRequestNodeId TEXT, IsRead BOOLEAN NOT NULL, ReadAt TEXT, CreatedAt TEXT NOT NULL)"
        );
        $this->pdo->exec("CREATE TABLE user_installations (UserId INTEGER, InstallationId INTEGER, RemovedAt TEXT)");
        $this->pdo->exec(
            "INSERT INTO user_installations VALUES (" . self::USER . ", " . self::INSTALLATION . ", NULL)"
        );

    }//end setUp()


    /**
     * Adds a notification.
     *
     * @param int         $sequence       Its sequence.
     * @param int|null    $installationId Its installation, for a repository notification.
     * @param int|null    $userId         Its user, for a user notification.
     * @param bool        $isRead         Whether it was read.
     * @param string|null $readAt         When it was read.
     * @param string      $createdAt      When it was created.
     *
     * @return void
     */
    private function insert(
        int $sequence,
        ?int $installationId,
        ?int $userId,
        bool $isRead,
        ?string $readAt,
        string $createdAt
    ): void {
        $statement = $this->pdo->prepare(
            "INSERT INTO notifications (Sequence, InstallationId, UserId, Type, Title, IsRead, ReadAt, CreatedAt)
            VALUES (?, ?, ?, 'dependency_problem', 'Title', ?, ?, ?)"
        );
        $statement->execute([$sequence, $installationId, $userId, (int) $isRead, $readAt, $createdAt]);

    }//end insert()


    /**
     * Runs a list query for the user.
     *
     * @param string $status unread or read.
     *
     * @return int[] The sequences listed, in order.
     */
    private function sequences(string $status): array
    {
        [$sql, $types] = $this->query->listQuery($status);
        $statement     = $this->pdo->prepare($sql);
        $statement->execute(array_fill(0, strlen($types), self::USER));

        return array_map('intval', array_column($statement->fetchAll(PDO::FETCH_ASSOC), 'Sequence'));

    }//end sequences()


    /**
     * Runs the mark-as-read update.
     *
     * @param int $sequence The notification.
     * @param int $userId   The user.
     *
     * @return int The rows updated.
     */
    private function markRead(int $sequence, int $userId): int
    {
        $statement = $this->pdo->prepare($this->query->markReadQuery());
        $statement->execute([$sequence, $userId, $userId]);

        return $statement->rowCount();

    }//end markRead()


}//end class
