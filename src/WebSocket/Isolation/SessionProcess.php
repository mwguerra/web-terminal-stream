<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket\Isolation;

use Illuminate\Contracts\Foundation\Application;
use MWGuerra\WebTerminalStream\Contracts\SessionGuard;
use MWGuerra\WebTerminalStream\Contracts\SessionRecorder;
use MWGuerra\WebTerminalStream\Security\OpenSessionGuard;
use MWGuerra\WebTerminalStream\Services\TerminalLogger;
use MWGuerra\WebTerminalStream\WebSocket\PtySessionRegistry;
use MWGuerra\WebTerminalStream\WebSocket\ReactPhpWebSocketServer;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;
use React\Socket\Connection;

/**
 * One terminal session, in a process of its own (`stream.isolation` =
 * `process`). It serves the one connection the supervisor accepted and exits
 * with it: whatever goes wrong here — a crash, a loop that spins, memory that
 * grows — ends this session and no other, and this process never holds another
 * session's credentials.
 *
 * It is the ordinary server with one connection: the same handshake, token,
 * origin check, guard, timers and close codes. Only the two limits that need
 * the whole picture (connections, sessions per account) are the supervisor's.
 *
 * @internal
 */
final class SessionProcess
{
    /** A connection that opened no session within this many seconds is dropped. */
    public const HANDSHAKE_SECONDS = 10;

    public function __construct(private readonly Application $app) {}

    /**
     * @param  resource  $socket  the accepted connection
     * @param  resource  $control  this process's end of the supervisor's socket pair
     */
    public function serve($socket, $control): void
    {
        $config = (array) $this->app['config']->get('web-terminal-stream.stream', []);

        // Short of memory, the kernel should take a session and never the
        // supervisor every session depends on (a process may always raise
        // its own score).
        if (is_writable('/proc/self/oom_score_adj')) {
            @file_put_contents('/proc/self/oom_score_adj', '500');
        }

        // A loop of its own: nothing of the supervisor's is watched here.
        $loop = new StreamSelectLoop;
        Loop::set($loop);

        $inner = $this->app->bound(SessionGuard::class) ? $this->app->make(SessionGuard::class) : new OpenSessionGuard;
        $guard = new AdmissionGuard($inner, $control);

        $server = new ReactPhpWebSocketServer(
            new PtySessionRegistry($this->app->storagePath('web-terminal-stream')),
            $this->app['encrypter'],
            // Counted by the supervisor, which sees every session.
            ['max_connections' => 0, 'max_sessions_per_user' => 0] + $config,
            $this->app->make(TerminalLogger::class),
        );

        $ioMode = ($config['io_mode'] ?? 'event') === 'poll' ? 'poll' : 'event';
        $server->attachLoop($loop, $ioMode);
        $server->attachMetrics(new RelayedMetrics($guard));
        $server->useGuard($guard);

        if ($this->app->bound(SessionRecorder::class)) {
            $server->useRecorder($this->app->make(SessionRecorder::class));
        }

        $loop->addPeriodicTimer($ioMode === 'event' ? (float) ($config['backstop_sweep_seconds'] ?? 0.25) : 0.01, static function () use ($server): void {
            $server->tick();
        });

        $maxLifetime = (int) ($config['max_session_lifetime'] ?? 3600);
        $stalledAfter = (int) ($config['slow_client_timeout_seconds'] ?? 0);

        $loop->addPeriodicTimer(60, static function () use ($server, $maxLifetime, $stalledAfter): void {
            $server->reapExpired($maxLifetime);
            $server->reapStalled($stalledAfter);
        });

        $reauthorizeEvery = (float) ($config['reauthorize_interval_seconds'] ?? 0);

        if ($reauthorizeEvery > 0) {
            $loop->addPeriodicTimer(max(1.0, $reauthorizeEvery), static function () use ($server): void {
                $server->reauthorize();
            });
        }

        $pingEvery = (float) ($config['ping_interval_seconds'] ?? 0);

        if ($pingEvery > 0) {
            $loop->addPeriodicTimer($pingEvery, static function () use ($server): void {
                $server->pingAll();
            });
        }

        // An idle shell holds no database connection: whatever a listener or
        // the guard opened is closed between questions and reopened on use.
        $app = $this->app;
        $loop->addPeriodicTimer(10, static function () use ($app): void {
            Inherited::closeDatabase($app);
        });

        $connection = new Connection($socket, $loop);

        // The server's own listeners first: by the time this one runs, the
        // session is already torn down.
        $server->handleConnection($connection);

        $connection->on('close', static function () use ($loop): void {
            $loop->stop();
        });

        $loop->addTimer(self::HANDSHAKE_SECONDS, static function () use ($server, $connection): void {
            if ($server->liveSessions() === 0) {
                $connection->close();
            }
        });

        // The supervisor is gone (killed, crashed): nobody counts this
        // session any more and nobody would stop it. End it.
        $loop->addReadStream($control, static function ($control) use ($loop, $server, $connection): void {
            if (@fread($control, 1) === '' && feof($control)) {
                $loop->removeReadStream($control);
                $server->shutdown();
                $loop->addTimer(0.3, static function () use ($connection): void {
                    $connection->close();
                });
            }
        });

        if (function_exists('pcntl_signal') && defined('SIGTERM')) {
            foreach ([SIGINT, SIGTERM] as $signal) {
                $loop->addSignal($signal, static function () use ($server, $loop, $connection): void {
                    // Close frames first, then a beat for them to leave.
                    $server->shutdown();
                    $loop->addTimer(0.3, static function () use ($connection, $loop): void {
                        $connection->close();
                        $loop->stop();
                    });
                });
            }
        }

        $loop->run();
    }
}
