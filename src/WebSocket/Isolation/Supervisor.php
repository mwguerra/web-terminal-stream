<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket\Isolation;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Log;
use MWGuerra\WebTerminalStream\Metrics\ServerMetrics;
use MWGuerra\WebTerminalStream\WebSocket\PtySessionRegistry;
use RuntimeException;
use Throwable;

/**
 * The listener of `stream.isolation` = `process`: it accepts a connection,
 * forks, and the child serves that one session and exits with it.
 *
 * What stays here is what needs the whole picture and nothing else: the
 * listening socket, the count of connections, the count of sessions per
 * account, the list of open sessions the application's guard is asked with,
 * and the metrics. It never parses a byte a client sent, never decrypts a
 * token, never holds a credential and never opens a session — so nothing a
 * client can send reaches the process whose failure would end every session.
 *
 * It uses no event loop and, after start, no database and no cache: only
 * sockets and signals.
 *
 * @internal
 */
final class Supervisor
{
    /** A control line longer than this is not one of ours. */
    private const MAX_LINE = 262144;

    /**
     * Connections still at the handshake that may exist beyond the number of
     * sessions: a connection costs a process before it has proven anything,
     * so the ones that have proven nothing are few, whatever the limit is.
     */
    public const HANDSHAKE_ALLOWANCE = 32;

    /** stream_select() cannot watch a descriptor numbered 1024 or above. */
    public const MAX_SESSIONS = 800;

    /** Seconds a session process gets to say goodbye at shutdown. */
    private const SHUTDOWN_GRACE = 5.0;

    /** @var array<int, resource> pid => our end of its socket pair */
    private array $controls = [];

    /** @var array<int, resource> pid => a line that is kept open and no longer listened to */
    private array $silent = [];

    /** @var array<int, true> pid => it asked to be admitted */
    private array $asked = [];

    /** @var array<int, true> pid => it reported a refusal */
    private array $refused = [];

    /** @var array<int, string> pid => bytes of an unfinished line */
    private array $pending = [];

    /** @var array<int, string> pid => the type of its open session */
    private array $types = [];

    private bool $stopping = false;

    private SessionLedger $ledger;

    private ServerMetrics $metrics;

    private int $maxConnections;

    /** @var (callable(string): void)|null */
    private $say;

    public function __construct(private readonly Application $app, ?callable $say = null)
    {
        $config = (array) $app['config']->get('web-terminal-stream.stream', []);

        $this->maxConnections = (int) ($config['max_connections'] ?? 100);
        $this->ledger = new SessionLedger((int) ($config['max_sessions_per_user'] ?? 10), $this->maxConnections);
        $this->metrics = new ServerMetrics($app->storagePath('web-terminal-stream'));
        $this->say = $say;
    }

    /**
     * What this mode needs that the ordinary one does not; empty = it can run.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public static function unmet(array $config, bool $hasPcntl, bool $hasPosix): array
    {
        $unmet = [];

        if (! $hasPcntl || ! $hasPosix) {
            $unmet[] = 'ext-pcntl and ext-posix are required (a process per session is forked).';
        }

        if (! empty($config['ssl_cert']) || ! empty($config['ssl_key'])) {
            $unmet[] = 'ssl_cert/ssl_key are not supported here: end TLS in your reverse proxy.';
        }

        $sessions = (int) ($config['max_connections'] ?? 100);

        if ($sessions < 1 || $sessions > self::MAX_SESSIONS) {
            $unmet[] = 'max_connections must be between 1 and '.self::MAX_SESSIONS.' here (one process and two descriptors per session).';
        }

        if ((int) ($config['workers'] ?? 1) > 1) {
            $unmet[] = 'workers > 1 has no meaning here: every session already has its own process.';
        }

        return $unmet;
    }

    public function run(string $host, int $port): int
    {
        $listener = @stream_socket_server("tcp://{$host}:{$port}", $errno, $error, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['socket' => ['backlog' => 511]]));

        if ($listener === false) {
            throw new RuntimeException("Could not listen on {$host}:{$port}: {$error}");
        }

        stream_set_blocking($listener, false);

        // Sessions a previous run left behind (local shells only).
        $this->reapRegistry();

        // Nothing opened by the application's boot may be shared with a child.
        Inherited::closeAll($this->app);

        pcntl_async_signals(true);

        foreach ([SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, function (): void {
                $this->stopping = true;
            });
        }

        // Only to interrupt the wait below; the reaping is done in the loop.
        pcntl_signal(SIGCHLD, static function (): void {});

        $this->metrics->publish(0);
        $published = microtime(true);
        $reaped = microtime(true);
        $every = (float) ($this->app['config']->get('web-terminal-stream.stream.metrics_interval_seconds', 5));

        while (! $this->stopping) {
            $read = [$listener, ...array_values($this->controls)];
            $write = $except = null;

            // Interrupted by a signal is not an error.
            $ready = @stream_select($read, $write, $except, 1);

            // Whatever one connection or one session process does, this
            // loop goes on: it is the one thing every session depends on.
            try {
                $this->reapExited();

                if ($ready) {
                    foreach ($read as $stream) {
                        if ($stream === $listener) {
                            $this->accept($listener);
                        } else {
                            $this->hear($stream);
                        }
                    }
                }

                $now = microtime(true);

                if ($now - $published >= $every) {
                    $this->metrics->publish(count($this->types));
                    $published = $now;
                }

                if ($now - $reaped >= 60) {
                    $this->reapRegistry();
                    $reaped = $now;
                }
            } catch (Throwable $e) {
                $this->report("the supervisor loop went on after an error: {$e->getMessage()}");
            }
        }

        fclose($listener);
        $this->stopChildren();
        $this->metrics->retire();

        return 0;
    }

    /**
     * @param  resource  $listener
     */
    private function accept($listener): void
    {
        $socket = @stream_socket_accept($listener, 0);

        if ($socket === false) {
            return;
        }

        // Sessions are counted when they are admitted (below, in answer());
        // here it is the processes that have shown no token yet: few,
        // however many sessions the server has room for.
        if ($this->ledger->processes() - $this->ledger->admitted() >= self::HANDSHAKE_ALLOWANCE) {
            $this->metrics->refusedConnection("server at capacity ({$this->maxConnections} connections)");
            $this->report('refused a connection: the server is at capacity');
            @fwrite($socket, "HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
            @fclose($socket);

            return;
        }

        // Both warn when the machine is out of processes or descriptors,
        // which is the moment not to fall over.
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($pair === false) {
            $this->report('could not open a line to a new session process; the connection was refused');
            @fclose($socket);

            return;
        }

        $pid = @pcntl_fork();

        if ($pid === -1) {
            $this->report('could not fork a session process; the connection was refused');
            fclose($socket);
            fclose($pair[0]);
            fclose($pair[1]);

            return;
        }

        if ($pid === 0) {
            $this->becomeSession($listener, $socket, $pair);
        }

        fclose($socket);
        fclose($pair[1]);
        stream_set_blocking($pair[0], false);

        $this->controls[$pid] = $pair[0];
        $this->pending[$pid] = '';
        $this->ledger->register($pid);
    }

    /**
     * The child: drop everything of the supervisor's and serve one session.
     *
     * @param  resource  $listener
     * @param  resource  $socket
     * @param  array{resource, resource}  $pair
     */
    private function becomeSession($listener, $socket, array $pair): never
    {
        $status = 0;

        try {
            foreach ([SIGINT, SIGTERM, SIGCHLD] as $signal) {
                pcntl_signal($signal, SIG_DFL);
            }

            // Neither the door nor a line to another session's process.
            fclose($listener);
            fclose($pair[0]);

            foreach ([...$this->controls, ...$this->silent] as $control) {
                @fclose($control);
            }

            (new SessionProcess($this->app))->serve($socket, $pair[1]);
        } catch (Throwable $e) {
            $status = 1;

            try {
                Log::error("[web-terminal-stream] a session process failed: {$e->getMessage()}");
            } catch (Throwable) {
                // Nothing left to say it with.
            }
        }

        exit($status);
    }

    /**
     * A session process said something.
     *
     * @param  resource  $control
     */
    private function hear($control): void
    {
        $pid = array_search($control, $this->controls, true);

        if ($pid === false) {
            return;
        }

        $chunk = @fread($control, 65536);

        if ($chunk === false || $chunk === '') {
            // It has nothing more to say (a session that opened closes its
            // side, and so does a process on its way out). The line stays
            // open from here — its closing is how the process learns the
            // supervisor is gone — and is no longer listened to.
            if (feof($control)) {
                unset($this->controls[$pid]);
                $this->silent[$pid] = $control;
            }

            return;
        }

        $this->take($pid, $control, $chunk, answering: true);
    }

    /**
     * @param  resource  $control
     */
    private function take(int $pid, $control, string $chunk, bool $answering): void
    {
        $this->pending[$pid] = ($this->pending[$pid] ?? '').$chunk;

        if (strlen($this->pending[$pid]) > self::MAX_LINE) {
            $this->endProcess($pid);

            return;
        }

        // answer() may end the process, and its entry with it.
        while (isset($this->pending[$pid]) && ($end = strpos($this->pending[$pid], "\n")) !== false) {
            $line = substr($this->pending[$pid], 0, $end);
            $this->pending[$pid] = substr($this->pending[$pid], $end + 1);
            $message = Wire::read($line);

            if ($message !== null) {
                $this->answer($pid, $control, $message, $answering);
            }
        }
    }

    /**
     * @param  resource  $control
     * @param  array<string, mixed>  $message
     */
    private function answer(int $pid, $control, array $message, bool $answering = true): void
    {
        switch ($message['t'] ?? null) {
            case 'admit':
                // The process is gone: nobody is waiting for the answer.
                if (! $answering) {
                    return;
                }

                $session = Wire::toDescriptor($message['session'] ?? null);

                if ($session === null) {
                    $this->endProcess($pid);

                    return;
                }

                // Asked once. A second one is not the session process's (a
                // local shell holds the same line until the session opens).
                if (isset($this->asked[$pid])) {
                    return;
                }

                $this->asked[$pid] = true;
                $verdict = $this->ledger->admit($pid, $session);

                if ($verdict['limit'] !== null) {
                    $this->metrics->refusedConnection("user {$session->userId} at session limit ({$verdict['limit']})");
                } elseif ($verdict['full']) {
                    $this->metrics->refusedConnection("server at capacity ({$this->maxConnections} connections)");
                }

                $this->write($control, Wire::line([
                    'limit' => $verdict['limit'],
                    'full' => $verdict['full'],
                    'open' => $verdict['limit'] === null && ! $verdict['full'] ? array_map(Wire::descriptor(...), $verdict['open']) : [],
                ]));

                return;

            case 'opened':
                // Once: a second one is not ours.
                if (isset($this->types[$pid])) {
                    return;
                }

                $type = in_array($message['type'] ?? null, ['ssh', 'local'], true) ? $message['type'] : 'unknown';
                $this->types[$pid] = $type;
                $this->metrics->sessionOpened($type, max(0.0, min(600_000.0, (float) ($message['ms'] ?? 0))));

                return;

            case 'refused':
            case 'refused_by_application':
                // A session is refused once, and never after it opened.
                if (isset($this->refused[$pid]) || isset($this->types[$pid])) {
                    return;
                }

                $this->refused[$pid] = true;

                if ($message['t'] === 'refused') {
                    $reason = is_string($message['reason'] ?? null) ? $message['reason'] : 'refused';
                    $this->metrics->refusedConnection(substr((string) preg_replace('/[^\x20-\x7E]/', '', $reason), 0, 120));
                } else {
                    $this->metrics->refusedByApplication();
                }

                return;
        }
    }

    private function reapExited(): void
    {
        while (($pid = pcntl_waitpid(-1, $status, WNOHANG)) > 0) {
            if (pcntl_wifsignaled($status) || (pcntl_wifexited($status) && pcntl_wexitstatus($status) !== 0)) {
                $how = pcntl_wifsignaled($status) ? 'signal '.pcntl_wtermsig($status) : 'status '.pcntl_wexitstatus($status);
                $this->report("session process {$pid} ended abnormally ({$how}); no other session was affected");
            }

            // What it said right before it went (a refusal, an opening).
            if (isset($this->controls[$pid])) {
                $last = @stream_get_contents($this->controls[$pid]);

                if (is_string($last) && $last !== '') {
                    $this->take($pid, $this->controls[$pid], $last, answering: false);
                }
            }

            $this->drop($pid);
            $session = $this->ledger->forget($pid);

            // A process that ends by itself ends its shell; one that was
            // killed could not.
            if ($session !== null) {
                $this->endShellOf($session->sessionId);
            }
        }
    }

    /** The local shell a session process left behind, if any. */
    private function endShellOf(string $sessionId): void
    {
        try {
            $registry = new PtySessionRegistry($this->app->storagePath('web-terminal-stream'));
            $left = $registry->find($sessionId);

            if ($left === null) {
                return;
            }

            if (PtySessionRegistry::pidIsReapable($left)) {
                posix_kill((int) $left['pid'], SIGKILL);
            }

            $registry->unregister($sessionId);
        } catch (Throwable $e) {
            $this->report("could not look for the shell of an ended session: {$e->getMessage()}");
        }
    }

    private function drop(int $pid): void
    {
        foreach ([$this->controls[$pid] ?? null, $this->silent[$pid] ?? null] as $control) {
            if (is_resource($control)) {
                @fclose($control);
            }
        }

        if (isset($this->types[$pid])) {
            $this->metrics->sessionClosed($this->types[$pid]);
        }

        unset($this->controls[$pid], $this->silent[$pid], $this->pending[$pid], $this->types[$pid], $this->asked[$pid], $this->refused[$pid]);
    }

    private function endProcess(int $pid): void
    {
        $this->report("session process {$pid} sent something that is not ours; it was ended");
        posix_kill($pid, SIGKILL);
        // Its entry goes when it is reaped; until then it says nothing more.
        if (isset($this->controls[$pid])) {
            $this->silent[$pid] = $this->controls[$pid];
            unset($this->controls[$pid], $this->pending[$pid]);
        }
    }

    private function stopChildren(): void
    {
        $this->say('[supervisor] shutting down; ending '.$this->ledger->processes().' session process(es).');

        // Each one sends its Close frame and tears its shell down.
        $this->signalAll(SIGTERM);

        $deadline = microtime(true) + self::SHUTDOWN_GRACE;

        while ($this->ledger->processes() > 0 && microtime(true) < $deadline) {
            $this->reapExited();
            usleep(50_000);
        }

        if ($this->ledger->processes() > 0) {
            $this->signalAll(SIGKILL);
            usleep(100_000);
            $this->reapExited();
        }
    }

    private function signalAll(int $signal): void
    {
        foreach ($this->ledger->pids() as $pid) {
            posix_kill($pid, $signal);
        }
    }

    private function reapRegistry(): void
    {
        $registry = new PtySessionRegistry($this->app->storagePath('web-terminal-stream'));
        $maxLifetime = (int) $this->app['config']->get('web-terminal-stream.stream.max_session_lifetime', 3600);

        // No lifetime, nothing expires.
        if ($maxLifetime <= 0) {
            return;
        }

        // Later than the session's own process, which ends an expired
        // session with the close that says why: this is for what no process
        // is left to end.
        foreach ($registry->cleanupStale($maxLifetime + 180) as $session) {
            if (PtySessionRegistry::pidIsReapable($session)) {
                posix_kill((int) $session['pid'], SIGKILL);
            }
        }
    }

    /**
     * The whole answer, to a process that is waiting for it: one write on a
     * non-blocking socket would cut a long list short.
     *
     * @param  resource  $control
     */
    private function write($control, string $line): void
    {
        stream_set_blocking($control, true);
        stream_set_timeout($control, 2);

        for ($sent = 0, $length = strlen($line); $sent < $length;) {
            $written = @fwrite($control, substr($line, $sent));

            if ($written === false || $written === 0) {
                break;
            }

            $sent += $written;
        }

        stream_set_blocking($control, false);
    }

    /** To the log and the console, and never an exception out of either. */
    private function report(string $what): void
    {
        try {
            Log::warning("[web-terminal-stream] {$what}");
        } catch (Throwable) {
            // A log that cannot be written must not end every session.
        }

        $this->say("[supervisor] {$what}");
    }

    private function say(string $line): void
    {
        if ($this->say !== null) {
            ($this->say)($line);
        }
    }
}
