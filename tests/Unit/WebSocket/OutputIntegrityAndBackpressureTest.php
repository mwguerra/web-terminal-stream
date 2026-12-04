<?php

declare(strict_types=1);

use MWGuerra\WebTerminalStream\WebSocket\ReactPhpWebSocketServer;
use MWGuerra\WebTerminalStream\WebSocket\TerminalPtyBridge;
use Ratchet\RFC6455\Messaging\Frame;
use React\EventLoop\Loop;
use React\EventLoop\StreamSelectLoop;

/*
 * What a session sends to its browser, and what happens when the browser, or
 * the server behind the session, misbehaves. Each case below was a session
 * (or a whole worker) lost in 1.3.0:
 *
 *  - output that is not valid UTF-8 at a read boundary closed the WebSocket
 *    (a text frame must be UTF-8; the browser fails the connection);
 *  - a chunk that is exactly "0" was dropped (`read() ?: ''`);
 *  - a transport closed by the SSH library stayed registered in the loop, and
 *    stream_select() then threw out of run(): every terminal of the worker died;
 *  - nothing held output back from a browser that had stopped reading.
 */

describe('text frames are always valid UTF-8', function () {
    it('holds back a character cut by the read boundary and sends it whole with the next read', function () {
        $euro = "\xE2\x82\xAC";

        [$text, $tail] = ReactPhpWebSocketServer::textFrameable('abc'.substr($euro, 0, 2));
        expect($text)->toBe('abc')->and($tail)->toBe(substr($euro, 0, 2));

        [$text, $tail] = ReactPhpWebSocketServer::textFrameable($tail.substr($euro, 2).'x');
        expect($text)->toBe($euro.'x')->and($tail)->toBe('');
    });

    it('keeps every byte of a long multi-byte stream however it is cut', function () {
        $stream = str_repeat("\xE2\x82\xAC\xC3\xA7\xF0\x9F\x98\x80a", 500);
        $out = '';
        $tail = '';

        foreach (str_split($stream, 7) as $chunk) {
            [$text, $tail] = ReactPhpWebSocketServer::textFrameable($tail.$chunk);
            expect(mb_check_encoding($text, 'UTF-8'))->toBeTrue();
            $out .= $text;
        }

        expect($out.$tail)->toBe($stream)->and($tail)->toBe('');
    });

    it('replaces bytes that are no character at all instead of sending them', function () {
        [$text, $tail] = ReactPhpWebSocketServer::textFrameable("ok\xFF\xFEok\x80");

        expect(mb_check_encoding($text, 'UTF-8'))->toBeTrue()
            ->and($text)->toStartWith('ok')->toContain("\u{FFFD}")
            ->and($tail)->toBe('');
    });

    it('passes plain ASCII and complete text through untouched', function () {
        expect(ReactPhpWebSocketServer::textFrameable('0'))->toBe(['0', ''])
            ->and(ReactPhpWebSocketServer::textFrameable("ls -la\r\n"))->toBe(["ls -la\r\n", ''])
            ->and(ReactPhpWebSocketServer::textFrameable('ação €'))->toBe(['ação €', ''])
            ->and(ReactPhpWebSocketServer::textFrameable(''))->toBe(['', '']);
    });

    it('sends a session only frames a browser accepts, and loses nothing across reads', function () {
        $euro = "\xE2\x82\xAC";
        $connection = recordingConnection();
        $bridge = scriptedBridge([], ['a'.substr($euro, 0, 1), substr($euro, 1).'b', '0']);

        $server = serverWith([], [3 => $bridge], [3 => $connection]);
        callPrivate($server, 'pumpSession', [3]);

        $payloads = textPayloads($connection);

        expect(implode('', $payloads))->toBe('a'.$euro.'b0');

        foreach ($payloads as $payload) {
            expect(mb_check_encoding($payload, 'UTF-8'))->toBeTrue();
        }
    });
});

describe('a chunk that is exactly "0"', function () {
    it('is terminal output like any other', function () {
        // The SSH read used `?: ''`, and "0" is falsy: the echo of a typed
        // zero never reached the screen.
        $source = file_get_contents(__DIR__.'/../../../src/WebSocket/TerminalPtyBridge.php');

        expect($source)->not->toContain("read('') ?: ''");

        $connection = recordingConnection();
        $server = serverWith([], [4 => scriptedBridge([], ['0'])], [4 => $connection]);
        callPrivate($server, 'pumpSession', [4]);

        expect(textPayloads($connection))->toBe(['0']);
    });
});

describe('a transport its own library closed', function () {
    it('leaves the loop, so one dropped session cannot take the worker down', function () {
        [$dead, $deadPeer] = streamPair();
        [$alive, $alivePeer] = streamPair();

        $loop = new StreamSelectLoop;
        $bridge = new class($dead) extends TerminalPtyBridge
        {
            public function __construct(private mixed $stream) {}

            public function readableStreams(): array
            {
                return [$this->stream];
            }

            public function useEventDrivenReads(): void {}

            public function isRunning(): bool
            {
                return true;
            }

            public function read(): string
            {
                // What phpseclib does when the server hangs up mid-read.
                fclose($this->stream);

                throw new RuntimeException('Connection closed by server');
            }

            public function write(string $data): void {}

            public function resize(int $cols, int $rows): void {}

            public function terminate(): void {}
        };

        $connection = recordingConnection();
        $server = serverWith([], [5 => $bridge], [5 => $connection]);
        $server->attachLoop($loop, 'event');
        callPrivate($server, 'watchBridge', [5]);

        // Another session's transport, to prove the loop still serves it.
        $woke = false;
        $loop->addReadStream($alive, function () use (&$woke, $loop, $alive): void {
            $woke = true;
            fread($alive, 8);
            $loop->stop();
        });

        fwrite($deadPeer, 'x');
        fwrite($alivePeer, 'y');

        $loop->addTimer(2, fn () => $loop->stop());
        $loop->run(); // threw "supplied resource is not a valid stream resource" in 1.3.0

        expect($woke)->toBeTrue()
            ->and($server->activeConnectionCount())->toBe(0)
            ->and($connection->ended)->not->toBeNull();

        fclose($alive);
        fclose($alivePeer);
        fclose($deadPeer);
    });
});

describe('a browser that stops reading', function () {
    it('stops the reads of that session, and only that one', function () {
        [$a] = streamPair();
        [$b] = streamPair();
        $loop = recordingLoop();

        $slow = recordingConnection(accepts: false);
        $fast = recordingConnection();
        $slowBridge = scriptedBridge([$a], ['one', 'two', 'three']);
        $fastBridge = scriptedBridge([$b], ['x', 'y']);

        $server = serverWith([], [1 => $slowBridge, 2 => $fastBridge], [1 => $slow, 2 => $fast]);
        $server->attachLoop($loop, 'event');
        setPrivate($server, 'watched', [1 => [$a], 2 => [$b]]);

        $server->tick();

        // The slow one took a single chunk and was parked; its transport left the loop.
        expect(textPayloads($slow))->toBe(['one'])
            ->and($slowBridge->reads)->toBe(1)
            ->and($server->pausedSessions())->toBe(1)
            ->and($loop->removed)->toBe([$a])
            ->and(textPayloads($fast))->toBe(['x', 'y']);

        // Sweeps do not read it while it is parked.
        $server->tick();
        expect($slowBridge->reads)->toBe(1);

        // The browser caught up: reads resume where they stopped, nothing lost.
        $slow->accepts = true;
        $slow->emit('drain');

        expect($server->pausedSessions())->toBe(0)
            ->and(textPayloads($slow))->toBe(['one', 'two', 'three'])
            ->and($loop->added)->toContain($a);
    });

    it('is closed after the configured time, and never before', function () {
        $connection = recordingConnection(accepts: false);
        $server = serverWith([], [9 => scriptedBridge([], ['data'])], [9 => $connection]);
        $server->tick();

        $server->reapStalled(120);
        expect($server->activeConnectionCount())->toBe(1);

        setPrivate($server, 'paused', [9 => time() - 121]);
        $server->reapStalled(0); // 0 = never
        expect($server->activeConnectionCount())->toBe(1);

        $server->reapStalled(120);
        expect($server->activeConnectionCount())->toBe(0)
            ->and($connection->closed)->toBeTrue()
            ->and($server->pausedSessions())->toBe(0);
    });
});

describe('keepalive and close reasons', function () {
    it('pings every open terminal that is not parked', function () {
        $open = recordingConnection();
        $parked = recordingConnection(accepts: false);

        $server = serverWith([], [1 => scriptedBridge([]), 2 => scriptedBridge([], ['x'])], [1 => $open, 2 => $parked]);
        $server->tick();
        $before = count($parked->written);

        $server->pingAll();

        expect(ord(end($open->written)[0]) & 0x0F)->toBe(Frame::OP_PING)
            ->and(count($parked->written))->toBe($before);
    });

    it('ships both off, so an upgrade changes no timing by itself', function () {
        $config = require __DIR__.'/../../../config/web-terminal-stream.php';

        expect($config['stream']['ping_interval_seconds'])->toBe(0)
            ->and($config['stream']['slow_client_timeout_seconds'])->toBe(0);
    });

    it('tells the browser why a session ended', function () {
        $connection = recordingConnection();
        $server = serverWith([], [6 => scriptedBridge([])], [6 => $connection]);
        setPrivate($server, 'startedAt', [6 => time() - 4000]);

        $server->reapExpired(3600);

        $frame = $connection->ended;

        expect(ord($frame[0]) & 0x0F)->toBe(Frame::OP_CLOSE)
            ->and(unpack('n', substr($frame, 2, 2))[1])->toBe(ReactPhpWebSocketServer::CLOSE_LIFETIME)
            ->and($server->activeConnectionCount())->toBe(0);
    });

    it('ends a session whose remote shell hung up as ended, not as an error', function () {
        $bridge = fn (bool $running) => new class($running) extends TerminalPtyBridge
        {
            public function __construct(private bool $running) {}

            public function isRunning(): bool
            {
                return $this->running;
            }

            public function read(): string
            {
                throw new RuntimeException('Connection closed by server');
            }

            public function terminate(): void {}
        };

        $code = function (bool $running) use ($bridge): int {
            $connection = recordingConnection();
            $server = serverWith([], [7 => $bridge($running)], [7 => $connection]);
            callPrivate($server, 'pumpSession', [7]);

            return unpack('n', substr($connection->ended, 2, 2))[1];
        };

        // `exit`: the transport is gone when the read throws.
        expect($code(false))->toBe(ReactPhpWebSocketServer::CLOSE_ENDED)
            // Still connected and the read threw: that one is an error.
            ->and($code(true))->toBe(ReactPhpWebSocketServer::CLOSE_ERROR);
    });

    it('treats only a well-formed resize as a control message', function () {
        $bridge = new class extends TerminalPtyBridge
        {
            /** @var list<string> */
            public array $written = [];

            /** @var list<array{int, int}> */
            public array $resized = [];

            public function __construct() {}

            public function write(string $data): void
            {
                $this->written[] = $data;
            }

            public function resize(int $cols, int $rows): void
            {
                $this->resized[] = [$cols, $rows];
            }

            public function terminate(): void {}
        };

        $server = serverWith([], [8 => $bridge], [8 => recordingConnection()]);

        foreach (['0', '{"type":"resize"}', '{"type":"resize","cols":"x","rows":2}', '[1]', 'null', '{"type":"resize","cols":120,"rows":40}', '{"type":"resize","cols":999999,"rows":0}'] as $payload) {
            callPrivate($server, 'handleMessage', [8, $payload]);
        }

        expect($bridge->written)->toBe(['0', '{"type":"resize"}', '{"type":"resize","cols":"x","rows":2}', '[1]', 'null'])
            ->and($bridge->resized)->toBe([[120, 40], [1000, 1]])
            ->and($server->activeConnectionCount())->toBe(1);
    });
});
