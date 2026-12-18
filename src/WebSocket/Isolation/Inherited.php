<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket\Isolation;

use Illuminate\Contracts\Foundation\Application;
use Throwable;

/**
 * Connections a process must not share with the processes it forks.
 *
 * A database or Redis socket opened before a fork exists in both processes,
 * and two processes writing one protocol stream corrupt it. The supervisor
 * closes what the application's boot opened before it forks anything and
 * opens nothing afterwards; a session process closes its own database handle
 * between questions, so a hundred idle shells do not hold a hundred database
 * connections.
 *
 * @internal
 */
final class Inherited
{
    public static function closeAll(Application $app): void
    {
        self::closeDatabase($app);

        try {
            if ($app->resolved('redis')) {
                /** @var \Illuminate\Redis\RedisManager $redis */
                $redis = $app->make('redis');

                foreach ((array) $redis->connections() as $name => $connection) {
                    try {
                        // Forgetting the connection does not close its socket.
                        $connection->disconnect();
                    } catch (Throwable) {
                        // A client with no such method: forgotten below.
                    }

                    $redis->purge($name);
                }
            }
        } catch (Throwable) {
            // Nothing to close, or a client that cannot be purged: the child
            // opens its own connection on first use either way.
        }
    }

    public static function closeDatabase(Application $app): void
    {
        try {
            if ($app->resolved('db')) {
                $database = $app->make('db');

                foreach (array_keys($database->getConnections()) as $name) {
                    $database->disconnect($name);
                }
            }
        } catch (Throwable) {
            // As above.
        }
    }
}
