<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use MWGuerra\WebTerminalStream\Tests\IntegrationTestCase;
use MWGuerra\WebTerminalStream\WebSocket\ReactPhpWebSocketServer;
use WebSocket\Client as WsClient;
use WebSocket\Exception\ExceptionInterface as WsException;
use WebSocket\Message\Close as WsClose;
use WebSocket\Message\Text as WsText;

/*
 * `stream.isolation` = `process`: the real command, real processes, real
 * local shells. What is proven here is what the mode is for — one session's
 * death is nobody else's — and what must not change with it: the limits and
 * the count are still those of the whole server.
 */

const WTS_ISOLATED_PORT = 8097;

/**
 * @param  array<string, string>  $env
 * @return resource
 */
function bootIsolatedServer(array $env = []): mixed
{
    $repoRoot = dirname(__DIR__, 3);

    $process = proc_open(
        [PHP_BINARY, $repoRoot.'/vendor/bin/testbench', 'terminal-stream:serve', '--host=127.0.0.1', '--port='.WTS_ISOLATED_PORT, '--isolation=process'],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        $repoRoot,
        array_merge(getenv() ?: [], ['APP_KEY' => IntegrationTestCase::APP_KEY, 'CACHE_STORE' => 'file', 'WEB_TERMINAL_STREAM_METRICS_INTERVAL' => '1'], $env),
    );

    $deadline = microtime(true) + 15.0;

    while (microtime(true) < $deadline) {
        $probe = @fsockopen('127.0.0.1', WTS_ISOLATED_PORT, $errno, $error, 0.5);

        if ($probe !== false) {
            fclose($probe);

            return $process;
        }

        usleep(100_000);
    }

    proc_terminate($process, SIGKILL);
    test()->fail('the isolated server did not start listening');
}

function isolatedClient(int $userId = 1): WsClient
{
    $sessionId = Str::uuid()->toString();

    Cache::put("terminal-stream-pty:{$sessionId}", app('encrypter')->encrypt(['type' => 'local']), 300);

    $token = app('encrypter')->encrypt(json_encode(['userId' => $userId, 'sessionId' => $sessionId, 'exp' => time() + 300]));

    $client = new WsClient('ws://127.0.0.1:'.WTS_ISOLATED_PORT.'/?token='.urlencode($token));
    $client->setTimeout(10);
    $client->connect();

    return $client;
}

/** Type a command and read until the marker it prints (or a Close) arrives. */
function isolatedEcho(WsClient $client, string $marker, float $seconds = 10.0): string|WsClose
{
    // $((…)) expands in the shell: only executed output matches.
    $client->text("echo {$marker}-\$((40+2))\n");

    $received = '';
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline && ! str_contains($received, "{$marker}-42")) {
        try {
            $message = $client->receive();
        } catch (WsException) {
            break;
        }

        if ($message instanceof WsClose) {
            return $message;
        }

        if ($message instanceof WsText) {
            $received .= $message->getContent();
        }
    }

    return $received;
}

function isolatedClose(WsClient $client, float $seconds = 10.0): ?WsClose
{
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline) {
        try {
            $message = $client->receive();
        } catch (WsException) {
            return null;
        }

        if ($message instanceof WsClose) {
            return $message;
        }
    }

    return null;
}

/**
 * The session processes of a supervisor (its children that are PHP).
 *
 * @return list<int>
 */
function sessionProcessesOf(int $supervisor): array
{
    $pids = [];

    foreach (glob('/proc/[0-9]*/stat') ?: [] as $stat) {
        $fields = @file_get_contents($stat);

        if ($fields === false) {
            continue;
        }

        // pid (comm) state ppid …
        $after = substr($fields, strrpos($fields, ')') + 2);
        $parts = explode(' ', $after);

        if ((int) ($parts[1] ?? 0) === $supervisor) {
            $pids[] = (int) basename(dirname($stat));
        }
    }

    sort($pids);

    return $pids;
}

function waitUntil(callable $condition, float $seconds = 8.0): bool
{
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline) {
        if ($condition()) {
            return true;
        }

        usleep(100_000);
    }

    return false;
}

beforeEach(function () {
    if (! function_exists('pcntl_fork') || ! function_exists('posix_kill') || PHP_OS_FAMILY !== 'Linux') {
        $this->markTestSkipped('process isolation needs pcntl, posix and /proc');
    }
});

afterEach(function () {
    // Reparented when their supervisor was killed: not found by parent any more.
    foreach ($this->orphans ?? [] as $orphan) {
        @posix_kill($orphan, SIGKILL);
    }

    if (isset($this->server) && is_resource($this->server)) {
        $pid = proc_get_status($this->server)['pid'] ?? 0;

        $children = $pid > 0 ? sessionProcessesOf($pid) : [];

        // The way a deploy stops it: every session process ends its own shell.
        proc_terminate($this->server, SIGTERM);
        $gone = waitUntil(fn () => ! proc_get_status($this->server)['running'], 8.0);

        if (! $gone) {
            foreach ($children as $child) {
                @posix_kill($child, SIGKILL);
            }

            proc_terminate($this->server, SIGKILL);
        }

        proc_close($this->server);
    }

    // No shell outlives its session, however the session ended.
    expect(waitUntil(fn () => leftoverShells() === [], 6.0))->toBeTrue('shells left behind: '.implode(',', leftoverShells()));
});

/** @return list<int> local shells started from this repository that nobody is attached to */
function leftoverShells(): array
{
    $left = [];
    $root = dirname(__DIR__, 3);

    foreach (glob('/proc/[0-9]*', GLOB_ONLYDIR) ?: [] as $dir) {
        $command = str_replace("\0", ' ', (string) @file_get_contents($dir.'/cmdline'));

        if (str_contains($command, 'sh -il') && ! str_contains($command, 'pest') && @readlink($dir.'/cwd') === $root) {
            $left[] = (int) basename($dir);
        }
    }

    return $left;
}

it('gives every session a process of its own, and the death of one is nobody else\'s', function () {
    $this->server = bootIsolatedServer();
    $supervisor = proc_get_status($this->server)['pid'];

    // The probe that waited for the port was a connection too: let it go.
    expect(waitUntil(fn () => sessionProcessesOf($supervisor) === []))->toBeTrue();

    $a = isolatedClient(1);
    $b = isolatedClient(2);

    // Short of memory the kernel takes a session, never the supervisor.
    $scores = fn () => array_map(fn (int $pid): int => (int) @file_get_contents("/proc/{$pid}/oom_score_adj"), sessionProcessesOf($supervisor));
    expect($scores())->each->toBe(500)
        ->and((int) file_get_contents("/proc/{$supervisor}/oom_score_adj"))->toBeLessThan(500);

    expect(isolatedEcho($a, 'first'))->toContain('first-42')
        ->and(isolatedEcho($b, 'second'))->toContain('second-42');

    $processes = sessionProcessesOf($supervisor);
    expect($processes)->toHaveCount(2);

    // The shell of each session descends from ITS process, not from the other's.
    $a->text("echo pid-\$\$-end\n");
    $seen = '';
    waitUntil(function () use ($a, &$seen) {
        $message = $a->receive();
        $seen .= $message instanceof WsText ? $message->getContent() : '';

        return preg_match('/pid-(\d+)-end/', $seen) === 1;
    });
    preg_match('/pid-(\d+)-end/', $seen, $match);

    $owner = (int) $match[1];

    while ($owner > 1 && ! in_array($owner, $processes, true)) {
        $stat = (string) @file_get_contents("/proc/{$owner}/stat");
        $owner = (int) (explode(' ', substr($stat, strrpos($stat, ')') + 2))[1] ?? 0);
    }

    expect($processes)->toContain($owner);

    // One session process is killed outright — the worst a session can do to itself.
    posix_kill($owner, SIGKILL);

    expect(waitUntil(fn () => count(sessionProcessesOf($supervisor)) === 1))->toBeTrue()
        // The other session never noticed.
        ->and(isolatedEcho($b, 'still'))->toContain('still-42')
        // The supervisor is alive and takes a new session.
        ->and(proc_get_status($this->server)['running'])->toBeTrue();

    $c = isolatedClient(3);
    expect(isolatedEcho($c, 'third'))->toContain('third-42')
        ->and(sessionProcessesOf($supervisor))->toHaveCount(2);

    // A session that ends takes its process with it.
    $c->close();
    expect(waitUntil(fn () => count(sessionProcessesOf($supervisor)) === 1))->toBeTrue();

    $b->close();
    expect(waitUntil(fn () => sessionProcessesOf($supervisor) === []))->toBeTrue();
});

it('still counts an account\'s sessions over the whole server, and says so', function () {
    $this->server = bootIsolatedServer(['WEB_TERMINAL_STREAM_MAX_SESSIONS_PER_USER' => '2']);

    $first = isolatedClient(7);
    $second = isolatedClient(7);
    expect(isolatedEcho($first, 'one'))->toContain('one-42')
        ->and(isolatedEcho($second, 'two'))->toContain('two-42');

    // The third process sees only itself: the supervisor is what refuses it.
    $third = isolatedClient(7);
    $close = isolatedClose($third);

    expect($close)->not->toBeNull()
        ->and($close->getCloseStatus())->toBe(4005)
        ->and($close->getContent())->toContain('2 terminals open');

    // Another account is not concerned.
    $other = isolatedClient(8);
    expect(isolatedEcho($other, 'other'))->toContain('other-42');

    // A place freed is a place given.
    $first->close();
    $supervisor = proc_get_status($this->server)['pid'];
    expect(waitUntil(fn () => count(sessionProcessesOf($supervisor)) === 2))->toBeTrue();

    $again = isolatedClient(7);
    expect(isolatedEcho($again, 'again'))->toContain('again-42');
});

it('keeps the size of the server for sessions, and refuses one more with a close the browser can read', function () {
    $this->server = bootIsolatedServer(['WEB_TERMINAL_STREAM_MAX_CONNECTIONS' => '1']);

    $only = isolatedClient(1);
    expect(isolatedEcho($only, 'only'))->toContain('only-42');

    $close = isolatedClose(isolatedClient(2));

    expect($close?->getCloseStatus())->toBe(4005)
        ->and(isolatedEcho($only, 'kept'))->toContain('kept-42');
});

it('is not moved by what a shell writes into the descriptors it inherited', function () {
    $this->server = bootIsolatedServer(['WEB_TERMINAL_STREAM_MAX_SESSIONS_PER_USER' => '1']);
    $supervisor = proc_get_status($this->server)['pid'];

    $mine = isolatedClient(7);
    $other = isolatedClient(8);
    expect(isolatedEcho($mine, 'mine'))->toContain('mine-42')
        ->and(isolatedEcho($other, 'other'))->toContain('other-42');

    // The line to the supervisor IS among what the shell holds: the test is
    // not passing because there was nothing to write into.
    $mine->text('echo "held=$(ls -l /proc/$$/fd | grep -c socket)="'."\n");
    expect(isolatedEcho($mine, 'sync'))->toMatch('/held=[1-9]\d*=/');

    // A local shell holds its session process's descriptors. It says it is
    // account 99's session, sends something that is not a message at all, and
    // a line with no end.
    $forged = '{"t":"admit","session":{"sessionId":"x","connectionType":"local","userId":99}}';
    $mine->text('for n in $(ls /proc/$$/fd); do (echo \''.$forged.'\' >&$n; echo \'{"t":"admit","session":null}\' >&$n; head -c 300000 /dev/zero | tr "\\0" a >&$n) 2>/dev/null; done; echo forged-done'."\n");
    usleep(1_500_000);

    // The supervisor is there, the neighbour's session too…
    expect(proc_get_status($this->server)['running'])->toBeTrue()
        ->and(isolatedEcho($other, 'after'))->toContain('after-42');

    // …and account 7 still holds its one place: the forged admission moved nothing.
    expect(isolatedClose(isolatedClient(7))?->getCloseStatus())->toBe(4005);

    $third = isolatedClient(99);
    expect(isolatedEcho($third, 'free'))->toContain('free-42')
        ->and(count(sessionProcessesOf($supervisor)))->toBeGreaterThanOrEqual(2);
});

it('publishes one snapshot for the whole server', function () {
    $directory = dirname(__DIR__, 3).'/vendor/orchestra/testbench-core/laravel/storage/web-terminal-stream';
    array_map('unlink', glob($directory.'/metrics-*.json') ?: []);

    $this->server = bootIsolatedServer();
    $supervisor = proc_get_status($this->server)['pid'];

    $a = isolatedClient(1);
    $b = isolatedClient(2);
    isolatedEcho($a, 'a');
    isolatedEcho($b, 'b');

    $snapshot = null;
    waitUntil(function () use ($directory, $supervisor, &$snapshot) {
        $snapshot = json_decode((string) @file_get_contents("{$directory}/metrics-{$supervisor}.json"), true);

        return ($snapshot['live'] ?? 0) === 2;
    }, 6.0);

    expect($snapshot['live'] ?? null)->toBe(2)
        ->and($snapshot['opened_total'])->toBe(2)
        ->and($snapshot['live_by_type'])->toBe(['local' => 2])
        // A file per session process would read as a fleet of one-session workers.
        ->and(glob($directory.'/metrics-*.json'))->toHaveCount(1);
});

it('ends every session, telling each why, when the server is asked to stop', function () {
    $this->server = bootIsolatedServer();
    $supervisor = proc_get_status($this->server)['pid'];

    $a = isolatedClient(1);
    $b = isolatedClient(2);
    isolatedEcho($a, 'a');
    isolatedEcho($b, 'b');
    $children = sessionProcessesOf($supervisor);

    posix_kill($supervisor, SIGTERM);

    expect(isolatedClose($a)?->getCloseStatus())->toBe(ReactPhpWebSocketServer::CLOSE_SHUTDOWN)
        ->and(isolatedClose($b)?->getCloseStatus())->toBe(ReactPhpWebSocketServer::CLOSE_SHUTDOWN)
        ->and(waitUntil(fn () => ! proc_get_status($this->server)['running'], 10.0))->toBeTrue();

    foreach ($children as $child) {
        expect(file_exists("/proc/{$child}"))->toBeFalse();
    }
});

it('does not outlive a supervisor that was killed', function () {
    $this->server = bootIsolatedServer();
    $supervisor = proc_get_status($this->server)['pid'];

    $a = isolatedClient(1);
    isolatedEcho($a, 'a');
    $children = sessionProcessesOf($supervisor);
    $this->orphans = $children;

    posix_kill($supervisor, SIGKILL);

    expect(waitUntil(fn () => ! file_exists("/proc/{$children[0]}"), 8.0))->toBeTrue();
});
