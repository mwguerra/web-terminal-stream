<?php

declare(strict_types=1);

use MWGuerra\WebTerminalStream\Contracts\SessionRecorder;
use MWGuerra\WebTerminalStream\Data\SessionDescriptor;
use MWGuerra\WebTerminalStream\Enums\ConnectionType;
use MWGuerra\WebTerminalStream\WebSocket\ReactPhpProvider;

/*
 * Recording is the application's: nothing is bound, nothing is kept. With a
 * recorder, it receives exactly what the browser received, never what was
 * typed, and a recorder that fails never costs anybody their session.
 */

function recordedSession(string $id = 'rec-1'): SessionDescriptor
{
    return new SessionDescriptor(
        sessionId: $id,
        connectionType: ConnectionType::SSH,
        userId: 7,
        host: '203.0.113.10',
        port: 22,
        sshUsername: 'root',
        terminalIdentifier: 'terminal',
        metadata: [],
        startedAt: 1_700_000_000,
    );
}

function tapeRecorder(bool $records = true, ?string $failOn = null): SessionRecorder
{
    return new class($records, $failOn) implements SessionRecorder
    {
        /** @var list<string> */
        public array $tape = [];

        public int $asked = 0;

        public int $ended = 0;

        public function __construct(private bool $records, private ?string $failOn) {}

        public function records(SessionDescriptor $session): bool
        {
            $this->asked++;

            if ($this->failOn === 'records') {
                throw new RuntimeException('no disk');
            }

            return $this->records;
        }

        public function output(SessionDescriptor $session, string $text): void
        {
            if ($this->failOn === 'output') {
                throw new RuntimeException('no disk');
            }

            $this->tape[] = $text;
        }

        public function ended(SessionDescriptor $session): void
        {
            $this->ended++;

            if ($this->failOn === 'ended') {
                throw new RuntimeException('no disk');
            }
        }
    };
}

/** A server with one open session (id 3), recorded or not as the recorder says. */
function serverRecording(SessionRecorder $recorder, array $outputs, $connection = null): array
{
    $connection ??= recordingConnection();
    $bridge = scriptedBridge([], $outputs);
    $server = serverWith([], [3 => $bridge], [3 => $connection]);
    $server->useRecorder($recorder);
    setPrivate($server, 'descriptors', [3 => recordedSession()]);
    callPrivate($server, 'startRecording', [3, recordedSession()]);

    return [$server, $connection, $bridge];
}

it('keeps nothing unless the application binds a recorder', function () {
    expect(app()->bound(SessionRecorder::class))->toBeFalse();

    $source = file_get_contents(__DIR__.'/../../../src/WebTerminalStreamServiceProvider.php');
    expect($source)->not->toContain('SessionRecorder');

    // And a server nobody gave a recorder to pumps as always.
    $connection = recordingConnection();
    $server = serverWith([], [3 => scriptedBridge([], ['plain'])], [3 => $connection]);
    callPrivate($server, 'pumpSession', [3]);

    expect(textPayloads($connection))->toBe(['plain']);
});

it('hands the recorder exactly what the browser received, in order', function () {
    $euro = "\xE2\x82\xAC";
    $recorder = tapeRecorder();
    [$server, $connection] = serverRecording($recorder, ['a'.substr($euro, 0, 1), substr($euro, 1).'b', '0']);

    callPrivate($server, 'pumpSession', [3]);

    expect($recorder->asked)->toBe(1)
        ->and($recorder->tape)->toBe(textPayloads($connection))
        ->and(implode('', $recorder->tape))->toBe('a'.$euro.'b0');

    foreach ($recorder->tape as $piece) {
        expect(mb_check_encoding($piece, 'UTF-8'))->toBeTrue();
    }
});

it('never gives the recorder what the person typed', function () {
    $recorder = tapeRecorder();
    [$server] = serverRecording($recorder, []);

    callPrivate($server, 'handleMessage', [3, 'my-secret-password']);
    callPrivate($server, 'pumpSession', [3]);

    expect($recorder->tape)->toBe([]);
});

it('records only the sessions the recorder asks for', function () {
    $recorder = tapeRecorder(records: false);
    [$server, $connection] = serverRecording($recorder, ['shown']);

    callPrivate($server, 'pumpSession', [3]);
    callPrivate($server, 'handleClose', [3]);

    expect(textPayloads($connection))->toBe(['shown'])
        ->and($recorder->tape)->toBe([])
        ->and($recorder->ended)->toBe(0);
});

it('tells the recorder once when the session is over', function () {
    $recorder = tapeRecorder();
    [$server] = serverRecording($recorder, ['x']);

    callPrivate($server, 'pumpSession', [3]);
    callPrivate($server, 'handleClose', [3]);
    callPrivate($server, 'handleClose', [3]);

    expect($recorder->ended)->toBe(1)->and($server->activeConnectionCount())->toBe(0);
});

it('keeps the session when the recorder fails, wherever it fails', function (string $failOn, array $expectedTape, int $ended) {
    $recorder = tapeRecorder(failOn: $failOn);
    [$server, $connection] = serverRecording($recorder, ['one', 'two']);

    callPrivate($server, 'pumpSession', [3]);

    // The person saw everything and is still connected.
    expect(textPayloads($connection))->toBe(['one', 'two'])
        ->and($server->activeConnectionCount())->toBe(1)
        ->and($recorder->tape)->toBe($expectedTape);

    callPrivate($server, 'handleClose', [3]);
    expect($server->activeConnectionCount())->toBe(0)
        // A recorder that took the session is told it ended, whatever failed in between.
        ->and($recorder->ended)->toBe($ended);
})->with([
    'when asked' => ['records', [], 0],
    'on a piece of output' => ['output', [], 1],
    'when told it ended' => ['ended', ['one', 'two'], 1],
]);

it('tells the recorder the session ended on the ways a server ends one', function (string $how) {
    $recorder = tapeRecorder();
    [$server] = serverRecording($recorder, ['x']);
    callPrivate($server, 'pumpSession', [3]);

    match ($how) {
        'lifetime' => (function () use ($server) {
            setPrivate($server, 'startedAt', [3 => time() - 4000]);
            $server->reapExpired(3600);
        })(),
        'shutdown' => $server->shutdown(),
    };

    expect($recorder->ended)->toBe(1)->and($server->activeConnectionCount())->toBe(0);
})->with(['lifetime', 'shutdown']);

it('gives the server the recorder the application bound, in both modes', function () {
    app()->bind(SessionRecorder::class, fn () => tapeRecorder());

    $server = serverWith([]);
    (new ReactPhpProvider(app()))->attachGuard($server, recordingLoop(), []);

    $recorder = (new ReflectionProperty($server, 'recorder'))->getValue($server);
    expect($recorder)->toBeInstanceOf(SessionRecorder::class);

    // The process of an isolated session wires it too.
    expect(file_get_contents(__DIR__.'/../../../src/WebSocket/Isolation/SessionProcess.php'))
        ->toContain('useRecorder($this->app->make(SessionRecorder::class))');
});
