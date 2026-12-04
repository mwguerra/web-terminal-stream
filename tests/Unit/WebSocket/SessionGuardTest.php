<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use MWGuerra\WebTerminalStream\Contracts\SessionGuard;
use MWGuerra\WebTerminalStream\Data\SessionDescriptor;
use MWGuerra\WebTerminalStream\Events\TerminalSessionStartedEvent;
use MWGuerra\WebTerminalStream\Metrics\ServerMetrics;
use MWGuerra\WebTerminalStream\Security\OpenSessionGuard;
use MWGuerra\WebTerminalStream\WebSocket\ReactPhpProvider;
use MWGuerra\WebTerminalStream\WebSocket\ReactPhpWebSocketServer;

/*
 * The application's say over sessions, asked by the server: limits the
 * package cannot know (per team, per machine) before a shell opens, and
 * whether an open shell may continue. Off until an application binds a guard
 * and sets the interval: an upgrade changes nothing by itself.
 */

function recordingGuard(?Closure $refusal = null, ?Closure $stillAllowed = null): SessionGuard
{
    return new class($refusal, $stillAllowed) implements SessionGuard
    {
        /** @var list<array{SessionDescriptor, list<SessionDescriptor>}> */
        public array $asked = [];

        public function __construct(private ?Closure $refusal, private ?Closure $stillAllowed) {}

        public function refusal(SessionDescriptor $session, array $open): ?string
        {
            $this->asked[] = [$session, $open];

            return $this->refusal ? ($this->refusal)($session, $open) : null;
        }

        public function stillAllowed(SessionDescriptor $session): bool
        {
            return $this->stillAllowed ? ($this->stillAllowed)($session) : true;
        }
    };
}

function openGuardedSession(ReactPhpWebSocketServer $server, int|string $userId, array $metadata): SessionStartedTestConnection
{
    [, $token] = issueSession(
        ['type' => 'ssh', 'host' => '203.0.113.10', 'username' => 'root', 'password' => 'x'],
        $userId,
        ['identifier' => 'terminal', 'metadata' => $metadata],
    );

    $conn = new SessionStartedTestConnection;
    $server->handleConnection($conn);
    $conn->emitData(upgradeRequestFor($token));

    return $conn;
}

function closeCodeOf(SessionStartedTestConnection $conn): ?int
{
    return $conn->ended === null || strlen($conn->ended) < 4 ? null : unpack('n', substr($conn->ended, 2, 2))[1];
}

it('ships a guard that allows everything, and asks nothing on a timer', function () {
    $config = require __DIR__.'/../../../config/web-terminal-stream.php';

    expect(app(SessionGuard::class))->toBeInstanceOf(OpenSessionGuard::class)
        ->and($config['stream']['reauthorize_interval_seconds'])->toBe(0);

    // A server nobody gave a guard to behaves as before.
    $server = sessionStartedServer();
    $conn = openGuardedSession($server, 7, ['team' => 'a']);
    $server->reauthorize();

    expect($conn->closed)->toBeFalse()->and($server->liveSessions())->toBe(1);
});

it('lets the application refuse a session before a shell exists, with its own sentence', function () {
    Event::fake([TerminalSessionStartedEvent::class]);

    // At most one session per team.
    $guard = recordingGuard(function (SessionDescriptor $session, array $open): ?string {
        foreach ($open as $other) {
            if (($other->metadata['team'] ?? null) === ($session->metadata['team'] ?? null)) {
                return 'Your team already has a terminal open on this machine.';
            }
        }

        return null;
    });

    $server = sessionStartedServer();
    $server->useGuard($guard);

    $first = openGuardedSession($server, 1, ['team' => 'a']);
    $second = openGuardedSession($server, 2, ['team' => 'a']);
    $other = openGuardedSession($server, 3, ['team' => 'b']);

    expect($first->closed)->toBeFalse()
        ->and($other->closed)->toBeFalse()
        ->and($second->closed)->toBeTrue()
        ->and(closeCodeOf($second))->toBe(ReactPhpWebSocketServer::CLOSE_REFUSED)
        ->and(substr($second->ended, 4))->toBe('Your team already has a terminal open on this machine.')
        ->and($server->liveSessions())->toBe(2);

    // The refused one never became a session: nothing was announced for it.
    Event::assertDispatchedTimes(TerminalSessionStartedEvent::class, 2);

    // The guard saw who asked, and only the sessions that were open.
    expect($guard->asked[1][0]->userId)->toBe(2)
        ->and($guard->asked[1][0]->host)->toBe('203.0.113.10')
        ->and($guard->asked[1][0]->sshUsername)->toBe('root')
        ->and(array_map(fn (SessionDescriptor $d) => $d->userId, $guard->asked[1][1]))->toBe([1]);
});

it('refuses the session when the guard itself fails at the door', function () {
    $server = sessionStartedServer();
    $server->useGuard(recordingGuard(fn () => throw new RuntimeException('database is down')));

    $conn = openGuardedSession($server, 1, []);

    expect($conn->closed)->toBeTrue()
        // Refused, not "failed to start": it was not the login that failed.
        ->and(closeCodeOf($conn))->toBe(ReactPhpWebSocketServer::CLOSE_REFUSED)
        ->and(substr($conn->ended, 4))->toBe('')
        ->and($server->liveSessions())->toBe(0);
});

it('ends an open session the application no longer allows, and only that one', function () {
    $blocked = [];
    $server = sessionStartedServer();
    $server->useGuard(recordingGuard(stillAllowed: function (SessionDescriptor $session) use (&$blocked): bool {
        return ! in_array($session->userId, $blocked, true);
    }));

    $kept = openGuardedSession($server, 1, []);
    $ended = openGuardedSession($server, 2, []);

    $server->reauthorize();
    expect($server->liveSessions())->toBe(2);

    $blocked = [2];
    $server->reauthorize();

    expect($kept->closed)->toBeFalse()
        ->and($ended->closed)->toBeTrue()
        ->and(closeCodeOf($ended))->toBe(ReactPhpWebSocketServer::CLOSE_REVOKED)
        ->and($server->liveSessions())->toBe(1)
        ->and(array_map(fn (SessionDescriptor $d) => $d->userId, $server->openSessions()))->toBe([1]);
});

it('keeps a session open when the guard fails while it is running', function () {
    $server = sessionStartedServer();
    $server->useGuard(recordingGuard(stillAllowed: fn () => throw new RuntimeException('database is down')));

    $conn = openGuardedSession($server, 1, []);
    $server->reauthorize();

    expect($conn->closed)->toBeFalse()->and($server->liveSessions())->toBe(1);
});

it('never hands the guard a credential', function () {
    $guard = recordingGuard();
    $server = sessionStartedServer();
    $server->useGuard($guard);

    openGuardedSession($server, 1, ['server_id' => '42']);

    expect(json_encode($guard->asked[0][0]))->not->toContain('"x"')->not->toContain('password')->not->toContain('private');
});

it('fits any sentence into a Close frame', function () {
    $long = str_repeat('ação ', 60);
    $reason = ReactPhpWebSocketServer::closeReason("  two\nlines\t".$long);

    expect(strlen($reason))->toBeLessThanOrEqual(120)
        ->and(mb_check_encoding($reason, 'UTF-8'))->toBeTrue()
        ->and($reason)->toStartWith('two lines ação');
});

it('removes control characters from the sentence: a name somebody chose cannot write into the terminal', function () {
    $reason = ReactPhpWebSocketServer::closeReason("Team \x1b]52;c;QQ==\x07\x00evil\u{202E} is full\r\n");

    expect($reason)->toBe('Team ]52;c;QQ== evil is full')
        ->and(preg_match('/[\p{Cc}\p{Cf}]/u', $reason))->toBe(0);

    // The page writes the sentence into the terminal: it strips them as well.
    expect(file_get_contents(__DIR__.'/../../../resources/views/stream-terminal.blade.php'))
        ->toContain("this.closeNotice.replace(/[\\x00-\\x1f\\x7f-\\x9f]/g, ' ')");
});

it('counts a refusal of the application apart from capacity that was denied', function () {
    $metrics = new ServerMetrics(sys_get_temp_dir().'/wts-guard-'.uniqid());
    $server = sessionStartedServer();
    $server->attachMetrics($metrics);
    $server->useGuard(recordingGuard(refusal: fn () => 'No.'));

    openGuardedSession($server, 7, []);

    $snapshot = $metrics->snapshot(0);

    // "Refused" means "add workers" to whoever reads the health widget.
    expect($snapshot['refused_by_application'])->toBe(1)
        ->and($snapshot['refused_total'])->toBe(0);
});

it('refuses with the generic sentence when the guard answers an empty one', function () {
    $server = sessionStartedServer();
    $server->useGuard(recordingGuard(refusal: fn () => " \n "));

    $conn = openGuardedSession($server, 7, []);

    expect(closeCodeOf($conn))->toBe(ReactPhpWebSocketServer::CLOSE_REFUSED)
        ->and(substr($conn->ended, 4))->toBe('')
        ->and($server->liveSessions())->toBe(0);
});

it('logs a guard that keeps failing once per session, and again after it answered', function () {
    $fails = true;
    $server = sessionStartedServer();
    $server->useGuard(recordingGuard(stillAllowed: function () use (&$fails) {
        return $fails ? throw new RuntimeException('database is gone') : true;
    }));
    openGuardedSession($server, 7, []);

    Log::spy();

    $server->reauthorize();
    $server->reauthorize();
    $server->reauthorize();
    Log::shouldHaveReceived('error')->once();

    $fails = false;
    $server->reauthorize();
    $fails = true;
    $server->reauthorize();
    Log::shouldHaveReceived('error')->twice();

    expect($server->liveSessions())->toBe(1);
});

describe('the provider', function () {
    it('asks nothing on a timer at interval 0, and on one timer when the application set it', function () {
        $provider = new ReactPhpProvider(app());
        $guard = recordingGuard(stillAllowed: fn () => false);
        app()->instance(SessionGuard::class, $guard);

        $off = recordingLoop();
        $provider->attachGuard(sessionStartedServer(), $off, ['reauthorize_interval_seconds' => 0]);
        expect($off->periodic)->toBe([]);

        $server = sessionStartedServer();
        $on = recordingLoop();
        $provider->attachGuard($server, $on, ['reauthorize_interval_seconds' => 0.2]);
        $conn = openGuardedSession($server, 7, []);

        // Never faster than once a second, whatever was configured.
        expect($on->periodic)->toHaveCount(1)->and($on->periodic[0][0])->toBe(1.0);

        ($on->periodic[0][1])();

        expect(closeCodeOf($conn))->toBe(ReactPhpWebSocketServer::CLOSE_REVOKED);
    });

    it('starts without a guard when the container has none', function () {
        app()->offsetUnset(SessionGuard::class);

        $server = sessionStartedServer();
        $loop = recordingLoop();
        (new ReactPhpProvider(app()))->attachGuard($server, $loop, ['reauthorize_interval_seconds' => 30]);

        expect($loop->periodic)->toBe([]);

        $conn = openGuardedSession($server, 7, []);
        expect($conn->closed)->toBeFalse();
    });
});
