<?php

declare(strict_types=1);

use MWGuerra\WebTerminalStream\Contracts\SessionGuard;
use MWGuerra\WebTerminalStream\Data\SessionDescriptor;
use MWGuerra\WebTerminalStream\Enums\ConnectionType;
use MWGuerra\WebTerminalStream\Security\OpenSessionGuard;
use MWGuerra\WebTerminalStream\WebSocket\Isolation\AdmissionGuard;
use MWGuerra\WebTerminalStream\WebSocket\Isolation\SessionLedger;
use MWGuerra\WebTerminalStream\WebSocket\Isolation\Supervisor;
use MWGuerra\WebTerminalStream\WebSocket\Isolation\Wire;

/*
 * The pieces of `stream.isolation` = `process` that need no process: who
 * counts, what travels between a session process and its supervisor, and when
 * the mode refuses to start. The processes themselves are proven in
 * tests/Integration/WebSocket/IsolatedSessionsTest.php.
 */

function isolatedSession(int|string|null $userId, array $metadata = [], ?string $id = null): SessionDescriptor
{
    return new SessionDescriptor(
        sessionId: $id ?? uniqid('s', true),
        connectionType: ConnectionType::SSH,
        userId: $userId,
        host: '203.0.113.10',
        port: 22,
        sshUsername: 'root',
        terminalIdentifier: 'terminal',
        metadata: $metadata,
        startedAt: 1_700_000_000,
    );
}

it('ships off: an upgrade keeps every session where it was', function () {
    $config = require __DIR__.'/../../../config/web-terminal-stream.php';

    expect($config['stream']['isolation'])->toBe('shared');
});

it('says why it cannot start instead of quietly serving from one process', function () {
    expect(Supervisor::unmet([], true, true))->toBe([])
        ->and(Supervisor::unmet([], false, true))->toHaveCount(1)
        ->and(Supervisor::unmet([], true, false))->toHaveCount(1)
        ->and(Supervisor::unmet(['ssl_cert' => '/etc/cert.pem', 'ssl_key' => '/etc/key.pem'], true, true)[0])->toContain('TLS')
        ->and(Supervisor::unmet(['workers' => 4], true, true)[0])->toContain('workers')
        ->and(Supervisor::unmet(['workers' => 1, 'ssl_cert' => null], true, true))->toBe([])
        // One process and two descriptors per session: "no limit" is not offered here.
        ->and(Supervisor::unmet(['max_connections' => 0], true, true)[0])->toContain('max_connections')
        ->and(Supervisor::unmet(['max_connections' => 5000], true, true)[0])->toContain('max_connections')
        ->and(Supervisor::unmet(['max_connections' => 800], true, true))->toBe([]);
});

it('refuses a mode it does not know instead of running the one nobody asked for', function () {
    $this->artisan('terminal-stream:serve', ['--isolation' => 'proces'])
        ->expectsOutputToContain('Unknown isolation mode [proces]')
        ->assertFailed();
});

describe('the ledger', function () {
    it('counts an account\'s sessions over every process, and frees a place when a process ends', function () {
        $ledger = new SessionLedger(2);

        foreach ([11, 12, 13, 14] as $pid) {
            $ledger->register($pid);
        }

        expect($ledger->admit(11, isolatedSession(7))['limit'])->toBeNull()
            ->and($ledger->admit(12, isolatedSession(7))['limit'])->toBeNull()
            ->and($ledger->admit(13, isolatedSession(7))['limit'])->toBe(2)
            // Another account is not concerned, and neither is a session with no account.
            ->and($ledger->admit(14, isolatedSession(8))['limit'])->toBeNull()
            ->and($ledger->processes())->toBe(4)
            ->and($ledger->admitted())->toBe(3);

        $ledger->forget(11);

        expect($ledger->admit(13, isolatedSession(7))['limit'])->toBeNull()
            ->and($ledger->admit(13, isolatedSession(7))['full'])->toBeTrue()
            ->and($ledger->admitted())->toBe(3);
    });

    it('hands the guard every OTHER admitted session, never the asker or one still at the door', function () {
        $ledger = new SessionLedger(0);
        $ledger->register(1);
        $ledger->register(2);
        $ledger->register(3);

        $first = isolatedSession(1, ['team' => 'a'], 'one');
        $ledger->admit(1, $first);

        $open = $ledger->admit(2, isolatedSession(2, [], 'two'))['open'];

        expect($open)->toHaveCount(1)
            ->and($open[0]->sessionId)->toBe('one')
            ->and($open[0]->metadata)->toBe(['team' => 'a']);

        expect($ledger->admit(3, isolatedSession(3, [], 'three'))['open'])->toHaveCount(2);
    });

    it('admits a process once: what it was admitted as cannot be rewritten', function () {
        $ledger = new SessionLedger(0);
        $ledger->register(1);
        $ledger->register(2);
        $ledger->admit(1, isolatedSession(7, [], 'mine'));

        // Whoever got hold of the line of process 1 says it is somebody else's session.
        expect($ledger->admit(1, isolatedSession(99, [], 'forged')))->toBe(['limit' => null, 'full' => true, 'open' => []]);

        $open = $ledger->admit(2, isolatedSession(8))['open'];
        expect($open)->toHaveCount(1)->and($open[0]->userId)->toBe(7)->and($open[0]->sessionId)->toBe('mine');
    });

    it('counts sessions, not connections, against the size of the server', function () {
        $ledger = new SessionLedger(0, 2);

        foreach ([1, 2, 3, 4] as $pid) {
            $ledger->register($pid);
        }

        // Two processes still at the handshake take no session's place.
        expect($ledger->admit(1, isolatedSession(1))['full'])->toBeFalse()
            ->and($ledger->admit(2, isolatedSession(2))['full'])->toBeFalse()
            ->and($ledger->admit(3, isolatedSession(3))['full'])->toBeTrue()
            ->and($ledger->admitted())->toBe(2);

        $ledger->forget(1);
        expect($ledger->admit(3, isolatedSession(3))['full'])->toBeFalse();
    });

    it('does not admit a process it never registered', function () {
        $ledger = new SessionLedger(0);
        $ledger->admit(99, isolatedSession(1));

        expect($ledger->admitted())->toBe(0)->and($ledger->processes())->toBe(0);
    });

    it('treats 0 as no limit', function () {
        $ledger = new SessionLedger(0);

        foreach (range(1, 30) as $pid) {
            $ledger->register($pid);
            expect($ledger->admit($pid, isolatedSession(7))['limit'])->toBeNull();
        }
    });
});

describe('the wire', function () {
    it('carries a session whole, and no credential, because a descriptor has none', function () {
        $session = isolatedSession('01hxuser', ['server_id' => 'abc', 'nested' => ['a' => 1], 'name' => "ação \u{1F600}"]);
        $back = Wire::toDescriptor(Wire::read(Wire::line(Wire::descriptor($session))));

        expect($back)->toEqual($session)
            ->and(array_keys(Wire::descriptor($session)))->toBe(['sessionId', 'connectionType', 'userId', 'host', 'port', 'sshUsername', 'terminalIdentifier', 'metadata', 'startedAt']);
    });

    it('is one line whatever the text holds', function () {
        $line = Wire::line(['reason' => "two\nlines\r\n", 'bad' => "\xFF\xFE"]);

        expect(substr_count($line, "\n"))->toBe(1)->and(str_ends_with($line, "\n"))->toBeTrue()
            ->and(Wire::read($line)['reason'])->toBe("two\nlines\r\n");
    });

    it('reads nothing out of what is not a message', function () {
        expect(Wire::read('not json'))->toBeNull()
            ->and(Wire::read('"a string"'))->toBeNull()
            ->and(Wire::toDescriptor(null))->toBeNull()
            ->and(Wire::toDescriptor(['sessionId' => 5]))->toBeNull()
            ->and(Wire::toDescriptor(['sessionId' => 'x', 'connectionType' => 'telnet']))->toBeNull();
    });
});

describe('the guard of a session process', function () {
    /** A supervisor that answers one question with $answer (or not at all). */
    function supervisorAnswering(?array $answer): array
    {
        [$child, $parent] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);

        if ($answer !== null) {
            fwrite($parent, Wire::line($answer));
        }

        return [$child, $parent];
    }

    it('asks the supervisor, then the application with every session of the server', function () {
        $neighbour = isolatedSession(2, ['team' => 'a'], 'neighbour');
        [$child, $parent] = supervisorAnswering(['limit' => null, 'open' => [Wire::descriptor($neighbour)]]);

        $inner = new class implements SessionGuard
        {
            public array $open = [];

            public function refusal(SessionDescriptor $session, array $open): ?string
            {
                $this->open = $open;

                return count($open) >= 1 ? 'Team full.' : null;
            }

            public function stillAllowed(SessionDescriptor $session): bool
            {
                return false;
            }
        };

        $guard = new AdmissionGuard($inner, $child);
        $mine = isolatedSession(1, ['team' => 'a'], 'mine');

        expect($guard->refusal($mine, []))->toBe('Team full.')
            ->and($inner->open)->toEqual([$neighbour])
            // What it asked.
            ->and(Wire::read(fgets($parent)))->toBe(['t' => 'admit', 'session' => Wire::descriptor($mine)])
            // Whether an open session may continue is the application's alone.
            ->and($guard->stillAllowed($mine))->toBeFalse();
    });

    it('refuses with the account\'s limit when the supervisor says so, without asking the application', function () {
        [$child, $parent] = supervisorAnswering(['limit' => 10, 'open' => []]);

        $inner = new class implements SessionGuard
        {
            public bool $asked = false;

            public function refusal(SessionDescriptor $session, array $open): ?string
            {
                $this->asked = true;

                return null;
            }

            public function stillAllowed(SessionDescriptor $session): bool
            {
                return true;
            }
        };

        $refusal = (new AdmissionGuard($inner, $child))->refusal(isolatedSession(1), []);

        expect($refusal)->toContain('10 terminals open')
            ->and($inner->asked)->toBeFalse()
            ->and(strlen($refusal))->toBeLessThanOrEqual(120);
    });

    it('refuses with the generic sentence when the server is full, and does not count it as the application\'s', function () {
        [$child, $parent] = supervisorAnswering(['limit' => null, 'full' => true, 'open' => []]);
        $guard = new AdmissionGuard(new OpenSessionGuard, $child);

        expect($guard->refusal(isolatedSession(1), []))->toBe('')
            ->and($guard->refusedBySupervisor())->toBeTrue();

        [$child2, $parent2] = supervisorAnswering(['limit' => null, 'full' => false, 'open' => []]);
        $free = new AdmissionGuard(new OpenSessionGuard, $child2);

        expect($free->refusal(isolatedSession(1), []))->toBeNull()
            ->and($free->refusedBySupervisor())->toBeFalse();
    });

    it('closes its line for writing once the session is open, for whoever inherited it', function () {
        [$child, $parent] = supervisorAnswering(null);
        $guard = new AdmissionGuard(new OpenSessionGuard, $child);

        $guard->tell(['t' => 'opened', 'type' => 'ssh', 'ms' => 12.5]);
        $guard->fallSilent();

        expect(Wire::read(fgets($parent)))->toBe(['t' => 'opened', 'type' => 'ssh', 'ms' => 12.5])
            // Nothing more can be written into it…
            ->and(@fwrite($child, "forged\n"))->toBeIn([false, 0])
            ->and(fgets($parent))->toBeFalse()
            // …and the supervisor's end still tells the process when the supervisor goes.
            ->and(feof($child))->toBeFalse();

        fclose($parent);
        expect(fread($child, 1))->toBe('')->and(feof($child))->toBeTrue();
    });

    it('refuses when the supervisor does not answer or is gone: nobody would be counting', function () {
        [$silent, $keep] = supervisorAnswering(null);
        expect(fn () => (new AdmissionGuard(new OpenSessionGuard, $silent, 0.2))->refusal(isolatedSession(1), []))
            ->toThrow(RuntimeException::class);

        [$orphan, $parent] = supervisorAnswering(null);
        fclose($parent);
        expect(fn () => (new AdmissionGuard(new OpenSessionGuard, $orphan, 0.2))->refusal(isolatedSession(1), []))
            ->toThrow(RuntimeException::class);

        fclose($keep);
    });

    it('fits the limit sentence into a Close frame in every language shipped', function () {
        foreach (['en', 'pt_BR'] as $locale) {
            foreach ([1, 10, 1000] as $count) {
                expect(strlen(trans_choice('web-terminal-stream::terminal.closed.user_limit', $count, ['count' => $count], $locale)))->toBeLessThanOrEqual(120);
            }
        }
    });
});
