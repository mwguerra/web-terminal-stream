<?php

declare(strict_types=1);

use Evenement\EventEmitter;
use Illuminate\Contracts\Encryption\Encrypter;
use MWGuerra\WebTerminalStream\WebSocket\PtySessionRegistry;
use MWGuerra\WebTerminalStream\WebSocket\ReactPhpWebSocketServer;
use MWGuerra\WebTerminalStream\WebSocket\TerminalPtyBridge;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\LoopInterface;
use React\EventLoop\TimerInterface;
use React\Socket\ConnectionInterface;
use React\Stream\WritableStreamInterface;

/*
 * Doubles shared by the WebSocket server tests: a loop that records, a bridge
 * with scripted output, a connection that records, and a server built around
 * them. Loaded from tests/Pest.php so each test file runs on its own.
 */

/** A loop that records what was registered, without running anything. */
function recordingLoop(): LoopInterface
{
    return new class implements LoopInterface
    {
        /** @var list<mixed> */
        public array $added = [];

        /** @var list<mixed> */
        public array $removed = [];

        public function addReadStream($stream, $listener): void
        {
            $this->added[] = $stream;
        }

        public function removeReadStream($stream): void
        {
            $this->removed[] = $stream;
        }

        public function addWriteStream($stream, $listener): void {}

        public function removeWriteStream($stream): void {}

        public function addTimer($interval, $callback)
        {
            return new class implements TimerInterface
            {
                public function getInterval(): float
                {
                    return 0.0;
                }

                public function getCallback(): callable
                {
                    return static fn () => null;
                }

                public function isPeriodic(): bool
                {
                    return false;
                }
            };
        }

        /** @var list<array{float, callable}> */
        public array $periodic = [];

        public function addPeriodicTimer($interval, $callback)
        {
            $this->periodic[] = [(float) $interval, $callback];

            return $this->addTimer($interval, $callback);
        }

        public function cancelTimer(TimerInterface $timer): void {}

        public function futureTick($listener): void {}

        public function addSignal($signal, $listener): void {}

        public function removeSignal($signal, $listener): void {}

        public function run(): void {}

        public function stop(): void {}
    };
}

/**
 * A bridge that reports fixed streams and hands back a scripted output
 * sequence, one `read()` at a time — exactly how phpseclib behaves.
 */
function scriptedBridge(array $streams, array $outputs = []): TerminalPtyBridge
{
    return new class($streams, $outputs) extends TerminalPtyBridge
    {
        public int $reads = 0;

        public bool $switchedToEventReads = false;

        public function __construct(private array $streams, private array $outputs) {}

        public function readableStreams(): array
        {
            return $this->streams;
        }

        public function useEventDrivenReads(): void
        {
            $this->switchedToEventReads = true;
        }

        public function isRunning(): bool
        {
            return true;
        }

        public function read(): string
        {
            $this->reads++;

            return array_shift($this->outputs) ?? '';
        }

        public function write(string $data): void {}

        public function resize(int $cols, int $rows): void {}

        public function terminate(): void {}
    };
}

function serverWith(array $config, array $bridges = [], array $connections = []): ReactPhpWebSocketServer
{
    $server = new ReactPhpWebSocketServer(
        new PtySessionRegistry(sys_get_temp_dir().'/wts-'.uniqid()),
        Mockery::mock(Encrypter::class),
        $config,
    );

    $ref = new ReflectionClass($server);

    foreach (['bridges' => $bridges, 'connections' => $connections] as $name => $value) {
        $prop = $ref->getProperty($name);
        $prop->setAccessible(true);
        $prop->setValue($server, $value);
    }

    return $server;
}

function callPrivate(object $object, string $method, array $args = []): mixed
{
    $ref = new ReflectionMethod($object, $method);
    $ref->setAccessible(true);

    return $ref->invokeArgs($object, $args);
}

/** A pair of real stream resources to stand in for a transport. */
function streamPair(): array
{
    return stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0);
}

/** A connection that records what it is sent and can refuse to keep up. */
function recordingConnection(bool $accepts = true): ConnectionInterface
{
    return new class($accepts) extends EventEmitter implements ConnectionInterface
    {
        /** @var list<string> */
        public array $written = [];

        public ?string $ended = null;

        public bool $closed = false;

        public function __construct(public bool $accepts) {}

        public function write($data)
        {
            $this->written[] = $data;

            return $this->accepts;
        }

        public function end($data = null)
        {
            $this->ended = $data;
        }

        public function close()
        {
            $this->closed = true;
        }

        public function getRemoteAddress()
        {
            return 'tcp://127.0.0.1:1';
        }

        public function getLocalAddress()
        {
            return 'tcp://127.0.0.1:2';
        }

        public function isReadable()
        {
            return true;
        }

        public function isWritable()
        {
            return true;
        }

        public function pause() {}

        public function resume() {}

        public function pipe(WritableStreamInterface $dest, array $options = [])
        {
            return $dest;
        }
    };
}

/** The payload of every text frame a connection was sent, in order. */
function textPayloads(object $connection): array
{
    $payloads = [];

    foreach ($connection->written as $raw) {
        $first = ord($raw[0]);
        if (($first & 0x0F) !== Frame::OP_TEXT) {
            continue;
        }

        $length = ord($raw[1]) & 0x7F;
        $offset = 2;
        if ($length === 126) {
            $length = unpack('n', substr($raw, 2, 2))[1];
            $offset = 4;
        } elseif ($length === 127) {
            $length = unpack('J', substr($raw, 2, 8))[1];
            $offset = 10;
        }

        $payloads[] = substr($raw, $offset, $length);
    }

    return $payloads;
}

function setPrivate(object $object, string $name, mixed $value): void
{
    $prop = (new ReflectionClass($object))->getProperty($name);
    $prop->setAccessible(true);
    $prop->setValue($object, $value);
}
