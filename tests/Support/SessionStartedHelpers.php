<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use MWGuerra\WebTerminalStream\Data\ConnectionConfig;
use MWGuerra\WebTerminalStream\Security\SessionContext;
use MWGuerra\WebTerminalStream\WebSocket\PtySessionRegistry;
use MWGuerra\WebTerminalStream\WebSocket\ReactPhpWebSocketServer;
use MWGuerra\WebTerminalStream\WebSocket\TerminalPtyBridge;
use React\Socket\ConnectionInterface;
use React\Stream\WritableStreamInterface;

/*
 * A real terminal server with only the SSH session replaced, and what it
 * takes to open a session on it the way the page does. Shared by the tests of
 * the session announcement and of the session guard.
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

    public ?string $ended = null;

    public function end($data = null): void
    {
        $this->ended = $data === null ? '' : (string) $data;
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
