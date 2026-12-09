<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ReconnectingPostgresConnector;
use Illuminate\Support\Facades\Log;
use Mockery;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/**
 * A reused database connection that has died is replaced, not reused forever.
 *
 * THE OUTAGE THIS PINS (10 December 2026). Production reuses one connection per
 * php-fpm worker (DB_PERSISTENT=true). Supabase's pooler dropped them, PHP kept
 * handing the dead ones back, and every page that touched the database
 * answered 500 with "could not send data to server: Connection aborted" until
 * the service was restarted by hand.
 *
 * The suite runs on SQLite, so the PostgreSQL connector is driven with PDO
 * doubles: each attempt to open a connection takes the next one off a script.
 */
final class ReconnectingPostgresConnectorTest extends TestCase
{
    private const OUTAGE_MESSAGE = 'SQLSTATE[HY000]: General error: 7 could not send data to server: Connection aborted';

    protected function setUp(): void
    {
        parent::setUp();

        // Skipping a dead connection logs a warning; keep the suite's out of
        // storage/logs/laravel.log.
        Log::spy();
    }

    public function test_the_pgsql_driver_uses_the_reconnecting_connector(): void
    {
        $this->assertInstanceOf(
            ReconnectingPostgresConnector::class,
            $this->app->make('db.factory')->createConnector(['driver' => 'pgsql']),
        );
    }

    /** @return array<string, array{string}> */
    public static function deadConnectionMessages(): array
    {
        return [
            'the outage itself' => [self::OUTAGE_MESSAGE],
            'pooler closed it' => ['SQLSTATE[HY000]: General error: 7 server closed the connection unexpectedly'],
            'TLS saw the close' => ['SQLSTATE[HY000]: General error: 7 SSL SYSCALL error: EOF detected'],
            'nothing to read' => ['SQLSTATE[HY000]: General error: 7 could not receive data from server: Connection timed out'],
        ];
    }

    #[DataProvider('deadConnectionMessages')]
    public function test_a_dead_reused_connection_is_replaced_by_another(string $message): void
    {
        $live = $this->liveConnection();
        $connector = new ScriptedConnector([$this->deadConnection($message), $live]);

        $this->assertSame($live, $connector->connect($this->config(persistent: true)));
        $this->assertSame(['gfms-db-0', 'gfms-db-1'], $connector->persistenceRequested());
    }

    public function test_when_every_reused_slot_is_dead_it_opens_a_connection_of_its_own(): void
    {
        $live = $this->liveConnection();
        $connector = new ScriptedConnector([
            $this->deadConnection(),
            $this->deadConnection(),
            $this->deadConnection(),
            $live,
        ]);

        $this->assertSame($live, $connector->connect($this->config(persistent: true)));
        $this->assertSame(['gfms-db-0', 'gfms-db-1', 'gfms-db-2', false], $connector->persistenceRequested());
    }

    public function test_skipping_a_dead_connection_is_logged(): void
    {
        (new ScriptedConnector([$this->deadConnection(), $this->liveConnection()]))
            ->connect($this->config(persistent: true));

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(fn (string $message, array $context): bool => $context['slot'] === 0
                && str_contains($context['error'], 'could not send data to server'));
    }

    /**
     * A query that fails for any other reason is the application's problem,
     * and opening more connections would only hide it.
     */
    public function test_any_other_failure_is_thrown_without_opening_another_connection(): void
    {
        $connector = new ScriptedConnector([
            $this->deadConnection('SQLSTATE[3F000]: Invalid schema name: 7 ERROR: schema "public" does not exist'),
        ]);

        try {
            $connector->connect($this->config(persistent: true));
            $this->fail('A schema error must reach the caller.');
        } catch (PDOException $e) {
            $this->assertStringContainsString('schema "public" does not exist', $e->getMessage());
        }

        $this->assertSame(['gfms-db-0'], $connector->persistenceRequested());
    }

    /**
     * A failure to open a connection at all is not a stale handle, so there is
     * nothing to skip past. Retrying it in every slot would multiply failed
     * logins against the pooler, which answers a burst of them by refusing
     * every connection for a while (ECIRCUITBREAKER, handover 10.2).
     */
    public function test_a_connection_that_cannot_be_opened_is_not_retried_in_other_slots(): void
    {
        $refused = new PDOException('SQLSTATE[08006] [7] connection to server failed: server closed the connection unexpectedly');
        $connector = new ScriptedConnector([$refused, $refused]);

        try {
            $connector->connect($this->config(persistent: true));
            $this->fail('A refused connection must reach the caller.');
        } catch (PDOException $e) {
            $this->assertSame($refused, $e);
        }

        // Two attempts in the first slot: Laravel's own single retry, no more.
        $this->assertSame(['gfms-db-0', 'gfms-db-0'], $connector->persistenceRequested());
    }

    /** Locally, and in the suite, connections are not reused and nothing changes. */
    public function test_a_connection_that_is_not_reused_is_opened_once_as_before(): void
    {
        $connector = new ScriptedConnector([$this->deadConnection()]);

        try {
            $connector->connect($this->config(persistent: false));
            $this->fail('A fresh connection that fails must reach the caller.');
        } catch (PDOException $e) {
            $this->assertSame(self::OUTAGE_MESSAGE, $e->getMessage());
        }

        $this->assertSame([false], $connector->persistenceRequested());
    }

    /** @return array<string, mixed> */
    private function config(bool $persistent): array
    {
        return [
            'driver' => 'pgsql',
            'host' => 'pooler.test',
            'port' => '5432',
            'database' => 'postgres',
            'username' => 'gfms',
            'password' => 'secret',
            'search_path' => 'public',
            'options' => [PDO::ATTR_PERSISTENT => $persistent],
        ];
    }

    /** A connection whose first statement fails, the way the dead ones did. */
    private function deadConnection(string $message = self::OUTAGE_MESSAGE): PDO
    {
        $statement = Mockery::mock(PDOStatement::class);
        $statement->shouldReceive('execute')->andThrow(new PDOException($message));

        $connection = Mockery::mock(PDO::class);
        $connection->shouldReceive('prepare')->with('set search_path to "public"')->andReturn($statement);

        return $connection;
    }

    private function liveConnection(): PDO
    {
        $statement = Mockery::mock(PDOStatement::class);
        $statement->shouldReceive('execute')->andReturnTrue();

        $connection = Mockery::mock(PDO::class);
        $connection->shouldReceive('prepare')->with('set search_path to "public"')->andReturn($statement);

        return $connection;
    }
}

/**
 * The connector with the network taken out: each attempt to open a connection
 * records the options it asked for and is answered by the next scripted result.
 */
final class ScriptedConnector extends ReconnectingPostgresConnector
{
    /** @var list<array<int, mixed>> */
    private array $attempts = [];

    /** @param  list<PDO|Throwable>  $script */
    public function __construct(private array $script) {}

    /** @return list<mixed> The PDO::ATTR_PERSISTENT value each attempt asked for. */
    public function persistenceRequested(): array
    {
        return array_map(fn (array $options): mixed => $options[PDO::ATTR_PERSISTENT] ?? null, $this->attempts);
    }

    /** @param  array<int, mixed>  $options */
    protected function createPdoConnection($dsn, $username, #[\SensitiveParameter] $password, $options): PDO
    {
        $this->attempts[] = $options;

        $next = array_shift($this->script) ?? throw new \LogicException('The connector asked for more connections than were scripted.');

        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }
}
