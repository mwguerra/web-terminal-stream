<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use MWGuerra\WebTerminalStream\Data\ConnectionConfig;
use MWGuerra\WebTerminalStream\Enums\ConnectionType;
use MWGuerra\WebTerminalStream\Events\TerminalConnectedEvent;
use MWGuerra\WebTerminalStream\Events\TerminalSessionStartedEvent;
use MWGuerra\WebTerminalStream\Security\SessionContext;
use MWGuerra\WebTerminalStream\WebSocket\PtySessionRegistry;
use MWGuerra\WebTerminalStream\WebSocket\ReactPhpWebSocketServer;
use MWGuerra\WebTerminalStream\WebSocket\TerminalPtyBridge;
use React\Socket\ConnectionInterface;
use React\Stream\WritableStreamInterface;

/*
 * The server announces every shell it opens.
 *
 * TerminalConnectedEvent is fired by the Livewire component when the browser
 * reports its socket open: a client that takes a token and opens the socket by
 * hand never fires it. An application auditing "who opened a root shell" on
 * that event had a trail its own users could walk around. The server is the
 * one process no session can avoid, so it is the one that announces.
 */

class SessionStartedTestConnection implements ConnectionInterface
{
    /** @var array<int, string> */
    public array $writes = [];

    public bool $closed = false;

    /** @var array<string, array<int, callable>> */
    private array $listeners = [];

    public function __construct(private string $remote = 'tcp://127.0.0.1:53211') {}

    public function emitData(string $data): void
    {
        foreach ($this->listeners['data'] ?? [] as $listener) {
            $listener($data);
        }
    }

    public function getRemoteAddress(): ?string
    {
        return $this->remote;
    }

    public function getLocalAddress(): ?string
    {
        return 'tcp://127.0.0.1:8090';
    }

    public function isReadable(): bool
    {
        return ! $this->closed;
    }

    public function isWritable(): bool
    {
        return ! $this->closed;
    }

    public function pause(): void {}

    public function resume(): void {}

    public function pipe(WritableStreamInterface $dest, array $options = []): WritableStreamInterface
    {
        return $dest;
    }

    public function write($data): bool
    {
        $this->writes[] = (string) $data;

        return true;
    }

    public function end($data = null): void
    {
        $this->closed = true;
    }

    public function close(): void
    {
        $this->closed = true;
    }

    public function on($event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    public function once($event, callable $listener): void
    {
        $this->listeners[$event][] = $listener;
    }

    public function removeListener($event, callable $listener): void {}

    public function removeAllListeners($event = null): void {}

    public function listeners($event = null): array
    {
        return $this->listeners[$event] ?? [];
    }

    public function emit($event, array $arguments = []): void {}

    public function eventNames(): array
    {
        return array_keys($this->listeners);
    }
}

/**
 * The real server, with only the PTY replaced: the handshake, the token, the
 * one-time config and the capacity checks all run as in production.
 */
function sessionStartedServer(bool $startFails = false, array $config = []): ReactPhpWebSocketServer
{
    $registry = new PtySessionRegistry(sys_get_temp_dir().'/test-started-'.uniqid());

    return new class($registry, app('encrypter'), $config, $startFails) extends ReactPhpWebSocketServer
    {
        public function __construct(PtySessionRegistry $registry, $encrypter, array $config, private bool $startFails)
        {
            parent::__construct($registry, $encrypter, $config);
        }

        protected function makeBridge(ConnectionConfig $config, string $sessionId, int|string|null $userId): TerminalPtyBridge
        {
            return new class($this->startFails) extends TerminalPtyBridge
            {
                public function __construct(private bool $fails)
                {
                    // Test stand-in — no PTY, no SSH.
                }

                public function start(string $shell = '/bin/bash'): void
                {
                    if ($this->fails) {
                        throw new RuntimeException('Authentication failed');
                    }
                }

                public function isRunning(): bool
                {
                    return true;
                }

                public function read(): string
                {
                    return '';
                }

                public function terminate(): void {}
            };
        }
    };
}

/**
 * Issue a session exactly as the token issuers do: the config (and, when the
 * application described the terminal, its context) in the cache, the session
 * id in an encrypted token.
 *
 * @param  array<string, mixed>  $config
 * @param  array{identifier: string|null, metadata: array<string, mixed>}|null  $context
 */
function issueSession(array $config, int|string|null $userId, ?array $context = null): array
{
    $sessionId = Str::uuid()->toString();

    Cache::put("terminal-stream-pty:{$sessionId}", encrypt($config), 300);

    if ($context !== null) {
        SessionContext::store($sessionId, $context['identifier'], $context['metadata'], 300);
    }

    $token = app('encrypter')->encrypt(json_encode([
        'userId' => $userId,
        'sessionId' => $sessionId,
        'exp' => time() + 300,
    ]));

    return [$sessionId, $token];
}

function upgradeRequestFor(string $token, array $headers = []): string
{
    $request = 'GET /?token='.urlencode($token)." HTTP/1.1\r\n"
        ."Host: 127.0.0.1:8090\r\n"
        ."Upgrade: websocket\r\n"
        ."Connection: Upgrade\r\n"
        ."Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
        ."Sec-WebSocket-Version: 13\r\n";

    foreach ($headers as $name => $value) {
        $request .= "{$name}: {$value}\r\n";
    }

    return $request."\r\n";
}

it('announces the session it opened, with what the application said about the terminal', function () {
    Event::fake([TerminalSessionStartedEvent::class, TerminalConnectedEvent::class]);

    [$sessionId, $token] = issueSession(
        ['type' => 'ssh', 'host' => '203.0.113.10', 'username' => 'root', 'password' => 'x', 'port' => 2222],
        '01hzy3k9userulid0000000000',
        ['identifier' => 'server-terminal-42', 'metadata' => ['server_id' => '42', 'server_name' => 'db-01']],
    );

    $conn = new SessionStartedTestConnection;
    $server = sessionStartedServer();
    $server->handleConnection($conn);
    $conn->emitData(upgradeRequestFor($token, ['X-Forwarded-For' => '198.51.100.7, 10.0.0.1']));

    expect($conn->closed)->toBeFalse()
        ->and(implode('', $conn->writes))->toContain('101 Switching Protocols')
        ->and($server->liveSessions())->toBe(1);

    Event::assertDispatchedTimes(TerminalSessionStartedEvent::class, 1);
    Event::assertDispatched(TerminalSessionStartedEvent::class, function (TerminalSessionStartedEvent $event) use ($sessionId): bool {
        return $event->sessionId === $sessionId
            && $event->connectionType === ConnectionType::SSH
            && $event->host === '203.0.113.10'
            && $event->port === 2222
            && $event->sshUsername === 'root'
            // The id as the application keys it: a ULID is not cast to 0.
            && $event->userId === '01hzy3k9userulid0000000000'
            && $event->terminalIdentifier === 'server-terminal-42'
            && $event->metadata === ['server_id' => '42', 'server_name' => 'db-01']
            && $event->remoteAddress === '127.0.0.1'
            && $event->forwardedFor === '198.51.100.7, 10.0.0.1';
    });

    // The server never fires the component's event: that one is the browser's.
    Event::assertNotDispatched(TerminalConnectedEvent::class);
});

it('announces a session nobody described, with an empty context', function () {
    Event::fake([TerminalSessionStartedEvent::class]);

    // A token issued by a release that stored no context, or for a
    // client-supplied config: the session still opens and is still announced.
    [, $token] = issueSession(['type' => 'ssh', 'host' => '203.0.113.10', 'username' => 'deploy', 'password' => 'x'], 7);

    $conn = new SessionStartedTestConnection;
    sessionStartedServer()->handleConnection($conn);
    $conn->emitData(upgradeRequestFor($token));

    Event::assertDispatched(TerminalSessionStartedEvent::class, fn (TerminalSessionStartedEvent $event): bool => $event->terminalIdentifier === null
        && $event->metadata === []
        && $event->userId === 7
        && $event->port === 22
        && $event->forwardedFor === null);
});

it('uses the context once: a second session cannot borrow it', function () {
    Event::fake([TerminalSessionStartedEvent::class]);

    [$sessionId, $token] = issueSession(
        ['type' => 'ssh', 'host' => '203.0.113.10', 'username' => 'root', 'password' => 'x'],
        7,
        ['identifier' => 'server-terminal-42', 'metadata' => ['server_id' => '42']],
    );

    $conn = new SessionStartedTestConnection;
    sessionStartedServer()->handleConnection($conn);
    $conn->emitData(upgradeRequestFor($token));

    expect(SessionContext::pull($sessionId, app('encrypter')))->toBe(['identifier' => null, 'metadata' => []]);
});

it('announces nothing when the shell did not open', function () {
    Event::fake([TerminalSessionStartedEvent::class]);

    [, $token] = issueSession(
        ['type' => 'ssh', 'host' => '203.0.113.10', 'username' => 'root', 'password' => 'wrong'],
        7,
        ['identifier' => 'server-terminal-42', 'metadata' => ['server_id' => '42']],
    );

    $conn = new SessionStartedTestConnection;
    $server = sessionStartedServer(startFails: true);
    $server->handleConnection($conn);
    $conn->emitData(upgradeRequestFor($token));

    expect($conn->closed)->toBeTrue()
        ->and($server->liveSessions())->toBe(0);

    Event::assertNotDispatched(TerminalSessionStartedEvent::class);
});

it('announces nothing for a token whose session was already used', function () {
    Event::fake([TerminalSessionStartedEvent::class]);

    [, $token] = issueSession(['type' => 'ssh', 'host' => '203.0.113.10', 'username' => 'root', 'password' => 'x'], 7);

    $server = sessionStartedServer();

    $first = new SessionStartedTestConnection;
    $server->handleConnection($first);
    $first->emitData(upgradeRequestFor($token));

    $second = new SessionStartedTestConnection;
    $server->handleConnection($second);
    $second->emitData(upgradeRequestFor($token));

    expect($second->closed)->toBeTrue();

    Event::assertDispatchedTimes(TerminalSessionStartedEvent::class, 1);
});

it('keeps the session and the loop when a listener throws', function () {
    Event::listen(TerminalSessionStartedEvent::class, function (): void {
        throw new RuntimeException('audit store is down');
    });

    [, $token] = issueSession(['type' => 'ssh', 'host' => '203.0.113.10', 'username' => 'root', 'password' => 'x'], 7);

    $conn = new SessionStartedTestConnection;
    $server = sessionStartedServer();
    $server->handleConnection($conn);

    expect(fn () => $conn->emitData(upgradeRequestFor($token)))->not->toThrow(Throwable::class);

    expect($conn->closed)->toBeFalse()
        ->and($server->liveSessions())->toBe(1);
});
