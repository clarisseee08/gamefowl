<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PDO;
use PDOException;

/**
 * Opens PostgreSQL connections, and replaces a reused one that has died.
 *
 * THE OUTAGE (10 December 2026). Production keeps one connection open per
 * php-fpm worker and reuses it (DB_PERSISTENT - see config/database.php for
 * the ~700ms a request that buys back). Supabase's pooler dropped those
 * connections, and every page that touched the database then answered 500
 * with "could not send data to server: Connection aborted" until the service
 * was restarted by hand. Nothing in the stack recovers on its own:
 *
 *  - PHP checks a reused connection before handing it back, but that check only
 *    notices a connection that was closed cleanly. These were not, so the same
 *    dead connection went to every request that worker served.
 *  - Laravel reconnects after a lost connection, but that message is not on its
 *    list of lost-connection errors - and a reconnect asks PHP for a reused
 *    connection again, which returns the same dead one.
 *  - A worker is only replaced after 500 requests, and the uptime pinger's
 *    /up requests count towards that, so a worker could keep one for days.
 *
 * WHAT THIS DOES. The first statement on every request's connection is
 * Laravel's `set search_path` - so that statement is already a free health
 * check. When it fails because the connection is dead, the connection is opened
 * again under a different persistent id ("gfms-db-1", then "gfms-db-2"). PHP
 * keeps one reused connection per id, so the dead one is left where it is
 * instead of being handed back. Once every id has been tried, the request gets
 * a connection of its own, as if DB_PERSISTENT were off: slower, never down.
 *
 * Until the worker is replaced, each request it serves passes the dead
 * connection first. That costs no round trip - the failure is local and
 * immediate, as the 150ms 500s in the outage showed - and logs a warning, which
 * is how to confirm in Render's logs that this happened and recovered.
 *
 * WHAT THIS DOES NOT DO. A connection that cannot be opened at all - the
 * database down, a wrong password - is not retried here. Laravel already
 * retries once, and each extra attempt is another failed login against a
 * pooler that refuses everything for a while after a burst of them
 * (ECIRCUITBREAKER, handover 10.2).
 *
 * Not final: the unit test drives it with the network taken out, by overriding
 * createPdoConnection() the way Laravel's own connectors are built to be.
 */
class ReconnectingPostgresConnector extends PostgresConnector
{
    /** Reused connections one worker may open before it stops reusing them. */
    private const PERSISTENT_SLOTS = 3;

    /**
     * libpq's words for an established connection whose socket has gone, that
     * Laravel's own lost-connection list does not carry. The first is the one
     * the outage produced.
     */
    private const DEAD_CONNECTION_MESSAGES = [
        'could not send data to server',
        'could not receive data from server',
    ];

    /**
     * @param  array<string, mixed>  $config
     */
    public function connect(array $config): PDO
    {
        if (! ($config['options'][PDO::ATTR_PERSISTENT] ?? false)) {
            return parent::connect($config);
        }

        for ($slot = 0; $slot < self::PERSISTENT_SLOTS; $slot++) {
            $connection = $this->createConnection(
                $this->getDsn($config),
                $config,
                array_replace($this->getOptions($config), [PDO::ATTR_PERSISTENT => "gfms-db-{$slot}"]),
            );

            try {
                $this->configureSession($connection, $config);

                return $connection;
            } catch (PDOException $e) {
                if (! $this->isDeadConnection($e)) {
                    throw $e;
                }

                Log::warning('A reused database connection was dead; opening another.', [
                    'slot' => $slot,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $config['options'][PDO::ATTR_PERSISTENT] = false;

        return parent::connect($config);
    }

    /**
     * Everything PostgresConnector::connect() does once the connection exists,
     * in the same order. Kept separate so a failure here - and only here - can
     * be told apart from a failure to open the connection at all.
     *
     * @param  array<string, mixed>  $config
     */
    private function configureSession(PDO $connection, array $config): void
    {
        $this->configureIsolationLevel($connection, $config);
        $this->configureTimezone($connection, $config);
        $this->configureSearchPath($connection, $config);
        $this->configureSynchronousCommit($connection, $config);
    }

    private function isDeadConnection(PDOException $e): bool
    {
        return $this->causedByLostConnection($e)
            || Str::contains($e->getMessage(), self::DEAD_CONNECTION_MESSAGES);
    }
}
