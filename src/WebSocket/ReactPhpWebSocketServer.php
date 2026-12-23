<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket;

use GuzzleHttp\Psr7\Message;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use MWGuerra\WebTerminalStream\Contracts\SessionGuard;
use MWGuerra\WebTerminalStream\Contracts\SessionRecorder;
use MWGuerra\WebTerminalStream\Data\ConnectionConfig;
use MWGuerra\WebTerminalStream\Data\SessionDescriptor;
use MWGuerra\WebTerminalStream\Events\TerminalSessionStartedEvent;
use MWGuerra\WebTerminalStream\Metrics\ServerMetrics;
use MWGuerra\WebTerminalStream\Security\ConnectionPolicy;
use MWGuerra\WebTerminalStream\Security\SessionContext;
use MWGuerra\WebTerminalStream\Services\TerminalLogger;
use Psr\Http\Message\RequestInterface;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;
use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use React\EventLoop\LoopInterface;
use React\Socket\ConnectionInterface;

class ReactPhpWebSocketServer
{
    /** @var array<int, TerminalPtyBridge> Maps connection object ID to PTY bridge */
    private array $bridges = [];

    /** @var array<int, ConnectionInterface> Maps connection object ID to connection */
    private array $connections = [];

    /** @var array<int, MessageBuffer> Maps connection object ID to message buffer */
    private array $buffers = [];

    /** @var array<int, int|string|null> Maps connection object ID to the owning user id (as the application keys it) */
    private array $userIds = [];

    /** @var array<int, int> Maps connection object ID to its start timestamp */
    private array $startedAt = [];

    /** @var array<int, string> Maps connection object ID to its terminal session id */
    private array $sessionIds = [];

    /** @var array<int, string> Maps connection object ID to its connection type */
    private array $connectionTypes = [];

    private int $maxConnections;

    private int $maxSessionsPerUser;

    private int $maxHandshakeBytes;

    private PtySessionRegistry $registry;

    private Encrypter $encrypter;

    private array $config;

    private ServerNegotiator $negotiator;

    private OriginValidator $originValidator;

    private ?TerminalLogger $logger;

    private ?LoopInterface $loop = null;

    private ?ServerMetrics $metrics = null;

    /** 'event' = the loop wakes us on readable transports; 'poll' = the legacy timer sweep. */
    private string $ioMode = 'poll';

    /** @var array<int, list<resource>> connection id => streams registered with the loop */
    private array $watched = [];

    /** @var array<int, string> connection id => bytes of a character the last chunk ended in the middle of */
    private array $utf8Tails = [];

    /** @var array<int, int> connection id => when its browser stopped keeping up (output is held meanwhile) */
    private array $paused = [];

    /** Close codes the browser can tell apart (4000–4999 are the application's, RFC 6455 §7.4.2). */
    public const CLOSE_ENDED = 1000;

    public const CLOSE_START_FAILED = 4000;

    public const CLOSE_LIFETIME = 4001;

    public const CLOSE_SLOW_CLIENT = 4002;

    public const CLOSE_ERROR = 4003;

    public const CLOSE_SHUTDOWN = 1001;

    /** The application's guard ended a session that was open. */
    public const CLOSE_REVOKED = 4004;

    /** The application's guard refused a session before it opened. */
    public const CLOSE_REFUSED = 4005;

    private ?SessionGuard $guard = null;

    private ?SessionRecorder $recorder = null;

    /** @var array<int, bool> sessions the recorder took: true while output still goes to it */
    private array $recorded = [];

    /** @var array<int, SessionDescriptor> */
    private array $descriptors = [];

    /** @var array<int, true> sessions whose last guard question threw */
    private array $guardFailing = [];

    public function __construct(
        PtySessionRegistry $registry,
        Encrypter $encrypter,
        array $config,
        ?TerminalLogger $logger = null,
    ) {
        $this->registry = $registry;
        $this->encrypter = $encrypter;
        $this->config = $config;
        $this->logger = $logger;
        $this->maxConnections = (int) ($config['max_connections'] ?? 100);
        $this->maxSessionsPerUser = (int) ($config['max_sessions_per_user'] ?? 10);
        $this->maxHandshakeBytes = (int) ($config['max_handshake_bytes'] ?? 16384);
        $this->negotiator = new ServerNegotiator(
            new RequestVerifier,
            new HandshakeResponseFactory,
        );
        $this->originValidator = new OriginValidator($config['allowed_origins'] ?? []);
    }

    /**
     * Hand the server the event loop so PTY output can be event-driven.
     *
     * Without this the server falls back to polling every session on a timer —
     * the historical behaviour, kept reachable through `stream.io_mode=poll`
     * so a host that hits trouble can revert without downgrading the package.
     */
    public function attachLoop(LoopInterface $loop, string $ioMode = 'event'): void
    {
        $this->loop = $loop;
        $this->ioMode = $ioMode === 'poll' ? 'poll' : 'event';
    }

    /**
     * The application's say over sessions (see SessionGuard). Without one,
     * nothing is asked.
     */
    public function useGuard(SessionGuard $guard): void
    {
        $this->guard = $guard;
    }

    /**
     * Keeps what the terminals show (see SessionRecorder). Without one,
     * nothing is kept.
     */
    public function useRecorder(SessionRecorder $recorder): void
    {
        $this->recorder = $recorder;
    }

    private function startRecording(int $id, SessionDescriptor $session): void
    {
        if ($this->recorder === null) {
            return;
        }

        try {
            if ($this->recorder->records($session)) {
                $this->recorded[$id] = true;
            }
        } catch (\Throwable $e) {
            Log::warning("[web-terminal-stream] session {$session->sessionId} is not being recorded: {$e->getMessage()}");
        }
    }

    private function record(int $id, string $text): void
    {
        if (($this->recorded[$id] ?? false) !== true || $this->recorder === null || ! isset($this->descriptors[$id])) {
            return;
        }

        try {
            $this->recorder->output($this->descriptors[$id], $text);
        } catch (\Throwable $e) {
            // The session goes on; its recording stops here (the recorder is
            // still told when the session ends, to let go of what it holds).
            $this->recorded[$id] = false;
            Log::warning("[web-terminal-stream] the recording of session {$this->descriptors[$id]->sessionId} stopped: {$e->getMessage()}");
        }
    }

    private function stopRecording(int $id): void
    {
        if (! isset($this->recorded[$id])) {
            return;
        }

        unset($this->recorded[$id]);

        try {
            if ($this->recorder !== null && isset($this->descriptors[$id])) {
                $this->recorder->ended($this->descriptors[$id]);
            }
        } catch (\Throwable $e) {
            Log::warning("[web-terminal-stream] a recording could not be closed: {$e->getMessage()}");
        }
    }

    public function isEventDriven(): bool
    {
        return $this->ioMode === 'event' && $this->loop !== null;
    }

    public function attachMetrics(ServerMetrics $metrics): void
    {
        $this->metrics = $metrics;
    }

    /** Live PTY count for this worker — what the published snapshot reports. */
    public function liveSessions(): int
    {
        return count($this->bridges);
    }

    /**
     * Ask the loop to wake us when this session's transport has bytes, instead
     * of asking the session every few milliseconds whether it does.
     */
    private function watchBridge(int $id): void
    {
        if (! $this->isEventDriven()) {
            return;
        }

        $bridge = $this->bridges[$id] ?? null;

        if ($bridge === null) {
            return;
        }

        $streams = $bridge->readableStreams();

        if ($streams === []) {
            // Nothing watchable (shouldn't happen) — the backstop sweep still
            // covers this session, so it degrades to slow rather than silent.
            return;
        }

        $bridge->useEventDrivenReads();

        foreach ($streams as $stream) {
            $this->loop->addReadStream($stream, function () use ($id): void {
                $this->pumpSession($id);
            });
        }

        $this->watched[$id] = $streams;
    }

    private function unwatchBridge(int $id): void
    {
        // Also when the stream is already closed: an SSH library closes its
        // own socket when the server hangs up, and a closed stream left in the
        // loop makes stream_select() throw out of run() — one dropped session
        // then took the whole worker, and every other terminal, with it. The
        // loop keys its streams by resource id, which a closed resource keeps.
        foreach ($this->watched[$id] ?? [] as $stream) {
            try {
                $this->loop?->removeReadStream($stream);
            } catch (\Throwable) {
                // A loop that refuses a closed resource has nothing left to forget.
            }
        }

        unset($this->watched[$id]);
    }

    public function handleConnection(ConnectionInterface $conn): void
    {
        $id = spl_object_id($conn);
        $httpBuffer = '';

        $conn->on('data', function (string $data) use ($conn, $id, &$httpBuffer) {
            // If we haven't completed the handshake yet
            if (! isset($this->buffers[$id])) {
                $httpBuffer .= $data;

                // Bound the pre-handshake buffer: a client that opens a socket
                // and never sends the terminating CRLF must not grow memory
                // without limit (a trivial DoS otherwise).
                if ($this->maxHandshakeBytes > 0 && strlen($httpBuffer) > $this->maxHandshakeBytes) {
                    Log::warning('[web-terminal-stream] Rejected handshake: request exceeded max_handshake_bytes');
                    $conn->close();

                    return;
                }

                $this->handleHandshake($conn, $id, $httpBuffer);

                return;
            }

            $this->buffers[$id]->onData($data);
        });

        $conn->on('close', function () use ($id) {
            $this->handleClose($id);
        });

        $conn->on('error', function (\Exception $e) use ($conn, $id) {
            $conn->close();
            $this->handleClose($id);
        });
    }

    private function handleHandshake(ConnectionInterface $conn, int $id, string $httpBuffer): void
    {
        // Only try to parse once we have a full HTTP request (ends with double CRLF)
        if (strpos($httpBuffer, "\r\n\r\n") === false) {
            return;
        }

        try {
            $request = Message::parseRequest($httpBuffer);
        } catch (\Throwable $e) {
            $conn->close();

            return;
        }

        // Negotiate WebSocket upgrade
        $response = $this->negotiator->handshake($request);

        if ($response->getStatusCode() !== 101) {
            $conn->write(Message::toString($response));
            $conn->close();

            return;
        }

        // Enforce the Origin allow-list before the single-use token is
        // consumed — a rejected page must not burn the token it stole.
        // Browsers always send Origin on WebSocket upgrades; requests
        // without one (non-browser clients) pass through to token auth.
        $origin = $request->getHeaderLine('Origin');

        if (! $this->originValidator->allows($origin !== '' ? $origin : null)) {
            Log::warning('[web-terminal-stream] Rejected WebSocket handshake: Origin is not in stream.allowed_origins', [
                'origin' => $origin,
            ]);

            $conn->write("HTTP/1.1 403 Forbidden\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
            $conn->close();

            return;
        }

        // Extract and validate token
        $query = $request->getUri()->getQuery();
        parse_str($query, $params);
        $token = $params['token'] ?? null;

        if (! $token) {
            $conn->close();

            return;
        }

        try {
            $payload = json_decode($this->encrypter->decrypt($token), true);
        } catch (\Exception $e) {
            $conn->close();

            return;
        }

        if (! $payload || ($payload['exp'] ?? 0) < time()) {
            $conn->close();

            return;
        }

        $sessionId = $payload['sessionId'] ?? null;
        $userId = $payload['userId'] ?? null;

        if (! is_string($sessionId) || $sessionId === '') {
            $conn->close();

            return;
        }

        // Retrieve connection config from cache (one-time use). Stored
        // encrypted by the issuer; decrypt with the shared APP_KEY.
        $raw = Cache::pull("terminal-stream-pty:{$sessionId}");
        if ($raw === null) {
            $conn->close();

            return;
        }

        try {
            $configData = is_array($raw) ? $raw : $this->encrypter->decrypt($raw);
        } catch (\Throwable $e) {
            $conn->close();

            return;
        }

        if (! is_array($configData)) {
            $conn->close();

            return;
        }

        // Defense in depth: re-check the connection policy on the server, so a
        // token minted for a disallowed target (e.g. an off-allow-list SSH
        // host) is refused even if issuance was somehow bypassed.
        if (! (new ConnectionPolicy)->allows($configData)) {
            Log::warning("[web-terminal-stream] connection policy rejected session {$sessionId}");
            $conn->close();

            return;
        }

        // Enforce resource caps before committing a PTY to this connection.
        // The token is already consumed (Cache::pull); a rejected connection
        // just closes — the client can retry once capacity frees up.
        $userId = self::normalizeUserId($userId);
        $reason = $this->capacityReason($userId);
        if ($reason !== null) {
            // Capacity actually denied to a user — the number an operator has
            // to see before customers start reporting it.
            $this->metrics?->refusedConnection($reason);
            Log::warning("[web-terminal-stream] refused session {$sessionId}: {$reason}");
            $conn->write("HTTP/1.1 503 Service Unavailable\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
            $conn->close();

            return;
        }

        // Send the upgrade response
        $conn->write(Message::toString($response));

        // Create PTY bridge. A failed SSH login, a proc_open failure, or bad
        // config must NOT escape this callback — an uncaught throwable would
        // propagate out of the event loop and kill the whole server, dropping
        // every other live session.
        try {
            $connectionConfig = ConnectionConfig::fromArray($configData);
            $shell = $this->config['shell'] ?? '/bin/bash';

            $context = SessionContext::pull($sessionId, $this->encrypter);
            $descriptor = new SessionDescriptor(
                sessionId: $sessionId,
                connectionType: $connectionConfig->type,
                userId: $userId,
                host: $connectionConfig->host,
                port: $connectionConfig->effectivePort(),
                sshUsername: $connectionConfig->username,
                terminalIdentifier: $context['identifier'],
                metadata: $context['metadata'],
                startedAt: time(),
            );

            // The application's own limits, before a shell exists. A guard
            // that throws refuses: the catch below ends the connection.
            try {
                $refusal = $this->guard?->refusal($descriptor, array_values($this->descriptors));
            } catch (\Throwable $e) {
                // Not a failed login: say which of the two it was.
                Log::error("[web-terminal-stream] the session guard failed at the door for session {$sessionId}; the session is refused: {$e->getMessage()}");
                $refusal = '';
            }

            if ($refusal !== null) {
                $reason = self::closeReason($refusal);
                // Counted apart from capacity refusals: adding workers does
                // not lift a limit the application chose.
                $this->metrics?->refusedByApplication();
                Log::warning("[web-terminal-stream] the application refused session {$sessionId}: {$reason}");
                $this->endConnection($conn, self::CLOSE_REFUSED, $reason);

                return;
            }

            $bridge = $this->makeBridge($connectionConfig, $sessionId, $userId);

            // Timed because this is the blocking one: SSH connect + auth runs
            // synchronously on the loop, so every OTHER session on this worker
            // is frozen for exactly this long.
            $connectStartedAt = microtime(true);
            $bridge->start($shell);
            $connectMs = (microtime(true) - $connectStartedAt) * 1000;
        } catch (\Throwable $e) {
            Log::warning("[web-terminal-stream] failed to start terminal for session {$sessionId}: {$e->getMessage()}");
            // The upgrade was already answered, so say why in a Close frame:
            // a bare TCP close reads as a network failure in the browser.
            $this->endConnection($conn, self::CLOSE_START_FAILED, 'start failed');

            return;
        }

        $this->bridges[$id] = $bridge;
        $this->connections[$id] = $conn;
        $this->userIds[$id] = $userId;
        $this->startedAt[$id] = time();
        $this->sessionIds[$id] = $sessionId;
        $this->descriptors[$id] = $descriptor;
        $this->connectionTypes[$id] = is_string($configData['type'] ?? null) ? $configData['type'] : 'local';

        $this->startRecording($id, $descriptor);

        // From here the loop owns the wakeups for this session.
        $this->watchBridge($id);

        $this->metrics?->sessionOpened($this->connectionTypes[$id], $connectMs);

        $this->announceSessionStarted($descriptor, $request, $conn);

        // Set up WebSocket message buffer for this connection.
        // expectMask = true because browser clients always mask frames.
        $this->buffers[$id] = new MessageBuffer(
            new CloseFrameChecker,
            function ($msg) use ($id) {
                $this->handleMessage($id, $msg->getPayload());
            },
            function ($frame) use ($conn, $id) {
                if ($frame->getOpcode() === Frame::OP_CLOSE) {
                    $conn->close();
                    $this->handleClose($id);
                }
            },
            true, // expectMask: browser clients always send masked frames
        );
    }

    /**
     * The bridge for a session. A seam for tests, which cannot open a PTY.
     */
    protected function makeBridge(ConnectionConfig $config, string $sessionId, int|string|null $userId): TerminalPtyBridge
    {
        return new TerminalPtyBridge($config, $sessionId, $userId, $this->registry);
    }

    /**
     * Tell the application a shell is open — the one announcement no client
     * can skip, because it is made by the process that opened it. A listener
     * that throws must not take the loop (and every other session) with it,
     * and must not close a session that is already running.
     */
    private function announceSessionStarted(
        SessionDescriptor $session,
        RequestInterface $request,
        ConnectionInterface $conn,
    ): void {
        try {
            $forwardedFor = trim($request->getHeaderLine('X-Forwarded-For'));
            $remote = $conn->getRemoteAddress();

            event(new TerminalSessionStartedEvent(
                sessionId: $session->sessionId,
                connectionType: $session->connectionType,
                host: $session->host,
                port: $session->port,
                sshUsername: $session->sshUsername,
                userId: $session->userId,
                terminalIdentifier: $session->terminalIdentifier,
                metadata: $session->metadata,
                remoteAddress: is_string($remote) && $remote !== '' ? (parse_url($remote, PHP_URL_HOST) ?: $remote) : null,
                forwardedFor: $forwardedFor !== '' ? $forwardedFor : null,
            ));
        } catch (\Throwable $e) {
            Log::error("[web-terminal-stream] a listener of the session-started event failed for session {$session->sessionId}: {$e->getMessage()}");
        }
    }

    private function handleMessage(int $id, string $payload): void
    {
        $bridge = $this->bridges[$id] ?? null;
        if ($bridge === null) {
            return;
        }

        try {
            // Only a well-formed resize is a control message. Anything else —
            // including pasted text that happens to be JSON — is terminal input.
            $decoded = ($payload[0] ?? '') === '{' ? @json_decode($payload, true) : null;
            if (is_array($decoded) && ($decoded['type'] ?? null) === 'resize'
                && is_numeric($decoded['cols'] ?? null) && is_numeric($decoded['rows'] ?? null)) {
                $bridge->resize(max(1, min(1000, (int) $decoded['cols'])), max(1, min(1000, (int) $decoded['rows'])));

                return;
            }

            $bridge->write($payload);
        } catch (\Throwable) {
            // Typed into a shell that has just ended: an end, not an error.
            $this->closeAfterFailure($id, $bridge);
        }
    }

    private function handleClose(int $id): void
    {
        // Deregister BEFORE terminating: the loop must stop watching a stream
        // while that stream is still a live resource, or it keeps a handle to
        // a closed descriptor and wakes up forever on it.
        $this->unwatchBridge($id);
        $this->stopRecording($id);

        if (isset($this->bridges[$id])) {
            $this->metrics?->sessionClosed($this->connectionTypes[$id] ?? 'local');
        }

        $bridge = $this->bridges[$id] ?? null;
        if ($bridge !== null) {
            try {
                $bridge->terminate();
            } catch (\Throwable) {
                // Best-effort close: the loop must stay healthy even if the
                // bridge's terminate path errors.
            }
        }

        // Record the end of the session. The server is the only place that
        // reliably observes every disconnect (a killed browser tab never runs
        // the client-side teardown). De-duplicated in the logger.
        $sessionId = $this->sessionIds[$id] ?? null;
        if ($this->logger !== null && $sessionId !== null) {
            try {
                $this->logger->logServerDisconnection(
                    $sessionId,
                    $this->userIds[$id] ?? null,
                    $this->connectionTypes[$id] ?? null,
                );
            } catch (\Throwable) {
                // Logging must never destabilise the event loop.
            }
        }

        unset(
            $this->bridges[$id],
            $this->connections[$id],
            $this->buffers[$id],
            $this->userIds[$id],
            $this->startedAt[$id],
            $this->sessionIds[$id],
            $this->connectionTypes[$id],
            $this->utf8Tails[$id],
            $this->descriptors[$id],
            $this->guardFailing[$id],
            $this->paused[$id],
        );
    }

    /**
     * Called periodically to stream PTY output to WebSocket clients.
     */
    public function tick(): void
    {
        if ($this->bridges === []) {
            return;
        }

        // Timed because this is the loop's own heartbeat: a sweep that grows is
        // a worker running out of headroom, visible before users feel it.
        $startedAt = microtime(true);

        foreach (array_keys($this->bridges) as $id) {
            $this->pumpSession($id);
        }

        $this->metrics?->sweepTook((microtime(true) - $startedAt) * 1000);
    }

    /**
     * Terminate and unregister a single session from the event loop.
     *
     * Used both from explicit close events and from the loop's safety net
     * (tick / handleMessage) when a bridge throws unexpectedly.
     */
    /**
     * Drain one session's PTY and forward whatever it produced.
     *
     * Called by the loop the moment a transport becomes readable (event mode)
     * and by the periodic sweep (both modes). Draining in a loop matters: one
     * readable notification can cover many buffered packets, and phpseclib
     * hands them over a `read()` at a time, so returning after the first would
     * leave output stranded until the next wakeup.
     */
    private function pumpSession(int $id): void
    {
        $bridge = $this->bridges[$id] ?? null;

        if ($bridge === null) {
            return;
        }

        // Its browser is behind: nothing more is read until it catches up, so
        // the output waits on the server it comes from instead of piling up in
        // this process (resumeSession() picks it up again).
        if (isset($this->paused[$id])) {
            return;
        }

        try {
            if (! $bridge->isRunning()) {
                // The shell exited (e.g. the user typed `exit`) or the SSH
                // transport dropped. Close the socket and evict the bridge —
                // otherwise a finished session leaks here forever and the
                // client is never told the terminal is gone.
                $this->closeSession($id);

                return;
            }

            $conn = $this->connections[$id] ?? null;

            // Bounded so a firehose (`yes`, a huge `cat`) cannot starve the
            // other sessions sharing this loop: we take a big bite, then yield
            // and let the loop come back to us.
            for ($chunk = 0; $chunk < 64; $chunk++) {
                $output = $bridge->read();

                if ($output === '') {
                    break;
                }

                if ($conn === null) {
                    continue;
                }

                // A text frame must be valid UTF-8 or the browser fails the
                // connection, and a read can end in the middle of a character.
                [$text, $this->utf8Tails[$id]] = self::textFrameable(($this->utf8Tails[$id] ?? '').$output);

                if ($text === '') {
                    continue;
                }

                $this->record($id, $text);

                // Server-to-client frames are not masked per RFC6455.
                $frame = new Frame($text, true, Frame::OP_TEXT);

                if ($conn->write($frame->getContents()) === false) {
                    $this->pauseSession($id);

                    break;
                }
            }
        } catch (\Throwable) {
            // One bad session must not crash the shared event loop or poison
            // any of the other active sessions. Close it cleanly and move on.
            $this->closeAfterFailure($id, $bridge);
        }
    }

    /**
     * A read that throws because the far end hung up is how a remote shell
     * ends — `exit`, logout, the SSH server closing — not an error to show.
     */
    private function closeAfterFailure(int $id, TerminalPtyBridge $bridge): void
    {
        $ended = false;

        try {
            $ended = ! $bridge->isRunning();
        } catch (\Throwable) {
            // Cannot tell: report it as the error it may be.
        }

        if ($ended) {
            $this->closeSession($id);

            return;
        }

        $this->closeSession($id, self::CLOSE_ERROR, 'session error');
    }

    /**
     * What of these bytes can go in a text frame now, and what has to wait
     * for the next read: [text, tail]. The tail is the start of a character
     * whose remaining bytes have not arrived (at most 3 bytes); anything else
     * that is not UTF-8 — a binary file sent to the screen — is replaced, as a
     * terminal would print it.
     *
     * @return array{0: string, 1: string}
     */
    public static function textFrameable(string $bytes): array
    {
        $length = strlen($bytes);
        $tail = '';

        // Walk back over at most 3 continuation bytes to the last lead byte.
        for ($back = 1; $back <= min(4, $length); $back++) {
            $byte = ord($bytes[$length - $back]);

            if (($byte & 0xC0) === 0x80) {
                continue; // continuation byte: keep looking for its lead
            }

            $needs = match (true) {
                ($byte & 0xE0) === 0xC0 => 2,
                ($byte & 0xF0) === 0xE0 => 3,
                ($byte & 0xF8) === 0xF0 => 4,
                default => 1,
            };

            if ($needs > $back) {
                $tail = substr($bytes, $length - $back);
                $bytes = substr($bytes, 0, $length - $back);
            }

            break;
        }

        if ($bytes !== '' && ! mb_check_encoding($bytes, 'UTF-8')) {
            $previous = mb_substitute_character();
            mb_substitute_character(0xFFFD);
            $bytes = mb_scrub($bytes, 'UTF-8');
            mb_substitute_character($previous);
        }

        return [$bytes, $tail];
    }

    /**
     * Stop reading a session whose browser is not taking what it is sent.
     * The transport leaves the loop too: left registered and unread, it would
     * wake the loop without pause.
     */
    private function pauseSession(int $id): void
    {
        if (isset($this->paused[$id])) {
            return;
        }

        $this->paused[$id] = time();

        foreach ($this->watched[$id] ?? [] as $stream) {
            try {
                $this->loop?->removeReadStream($stream);
            } catch (\Throwable) {
                // Already gone.
            }
        }

        $conn = $this->connections[$id] ?? null;
        $conn?->once('drain', function () use ($id): void {
            $this->resumeSession($id);
        });
    }

    private function resumeSession(int $id): void
    {
        if (! isset($this->paused[$id])) {
            return;
        }

        unset($this->paused[$id]);

        if (! isset($this->bridges[$id])) {
            return;
        }

        foreach ($this->watched[$id] ?? [] as $stream) {
            if (is_resource($stream)) {
                $this->loop?->addReadStream($stream, function () use ($id): void {
                    $this->pumpSession($id);
                });
            }
        }

        $this->pumpSession($id);
    }

    /** Sessions whose output is being held because the browser is behind. */
    public function pausedSessions(): int
    {
        return count($this->paused);
    }

    /**
     * Close the sessions whose browser has taken nothing for this long: the
     * tab is gone or frozen, and the shell behind it is being held for nobody.
     */
    public function reapStalled(int $seconds): void
    {
        // A shell that ended while its browser was behind: nothing will ever
        // drain it, so it is closed here whatever the timeout says.
        foreach (array_keys($this->paused) as $id) {
            $bridge = $this->bridges[$id] ?? null;

            try {
                $ended = $bridge === null || ! $bridge->isRunning();
            } catch (\Throwable) {
                $ended = true;
            }

            if ($ended) {
                $this->closeSession($id);
            }
        }

        if ($seconds <= 0) {
            return;
        }

        $cutoff = time() - $seconds;

        foreach ($this->paused as $id => $since) {
            if ($since <= $cutoff) {
                Log::info("[web-terminal-stream] closing a session whose client stopped reading (conn {$id})");
                $this->closeSession($id, self::CLOSE_SLOW_CLIENT, 'client not reading');
            }
        }
    }

    /**
     * A ping to every open terminal. A proxy in front of the server cuts a
     * connection that carries nothing for its read timeout, and a shell that
     * is waiting on a long silent command carries nothing; the browser answers
     * a ping by itself. Also how a vanished client is noticed on a quiet session.
     */
    public function pingAll(): void
    {
        foreach ($this->connections as $id => $conn) {
            if (isset($this->paused[$id])) {
                continue; // nothing more into a buffer that is already full
            }

            try {
                $conn->write((new Frame('', true, Frame::OP_PING))->getContents());
            } catch (\Throwable) {
                // The close event of a broken connection does the cleanup.
            }
        }
    }

    /** Say why in a Close frame, then close once it is flushed. */
    private function endConnection(ConnectionInterface $conn, int $code, string $reason): void
    {
        // Nothing more is read from it: its session is already forgotten, and
        // bytes arriving now must not be taken for a new handshake.
        $conn->removeAllListeners('data');

        // A client that is not reading would never flush the frame either.
        if ($code === self::CLOSE_SLOW_CLIENT) {
            $conn->close();

            return;
        }

        try {
            $conn->end((new Frame(pack('n', $code).$reason, true, Frame::OP_CLOSE))->getContents());
        } catch (\Throwable) {
            $conn->close();

            return;
        }

        // end() waits for the frame to leave; a peer that vanished never takes it.
        $this->loop?->addTimer(5, static function () use ($conn): void {
            $conn->close();
        });
    }

    private function closeSession(int $id, int $code = self::CLOSE_ENDED, string $reason = 'session ended'): void
    {
        $conn = $this->connections[$id] ?? null;

        // The session is forgotten first: the connection's own close event
        // then finds nothing left to do.
        $this->handleClose($id);

        if ($conn !== null) {
            $this->endConnection($conn, $code, $reason);
        }
    }

    /**
     * Why a new connection cannot be admitted, or null if it can.
     *
     * Enforces the total live-PTY cap and the per-user session cap. A limit of
     * 0 means unlimited. Kept as a small pure-ish method so it is unit-testable
     * without a real socket or token.
     */
    /**
     * The user id exactly as the application keys its users — int for
     * auto-increment tables, string for ULID/UUID keys, null when unknown.
     * Casting to int turned every ULID into 0, so the server-side disconnect
     * audit row was written with user_id = 0 and rejected by the foreign key
     * (seen on a ULID-keyed app 2026-09-07).
     */
    public static function normalizeUserId(mixed $userId): int|string|null
    {
        if (is_int($userId)) {
            return $userId > 0 ? $userId : null;
        }

        if (is_string($userId)) {
            $userId = trim($userId);

            if ($userId === '' || $userId === '0') {
                return null;
            }

            return ctype_digit($userId) ? (int) $userId : $userId;
        }

        return null;
    }

    public function capacityReason(int|string|null $userId): ?string
    {
        if ($this->maxConnections > 0 && count($this->bridges) >= $this->maxConnections) {
            return "server at capacity ({$this->maxConnections} connections)";
        }

        if ($this->maxSessionsPerUser > 0 && $userId !== null) {
            $forUser = 0;
            foreach ($this->userIds as $owner) {
                if ($owner === $userId) {
                    $forUser++;
                }
            }

            if ($forUser >= $this->maxSessionsPerUser) {
                return "user {$userId} at session limit ({$this->maxSessionsPerUser})";
            }
        }

        return null;
    }

    /**
     * Close any session whose PTY has outlived max_session_lifetime.
     *
     * The registry-level reap in ReactPhpProvider kills the orphaned OS
     * process; this closes the matching WebSocket so the browser is not left
     * staring at a dead terminal. Called from the provider's periodic timer.
     */
    public function reapExpired(int $maxLifetimeSeconds): void
    {
        if ($maxLifetimeSeconds <= 0) {
            return;
        }

        $cutoff = time() - $maxLifetimeSeconds;

        foreach ($this->startedAt as $id => $startedAt) {
            if ($startedAt < $cutoff) {
                Log::info("[web-terminal-stream] reaping session over max lifetime (conn {$id})");
                $this->closeSession($id, self::CLOSE_LIFETIME, 'session lifetime reached');
            }
        }
    }

    /**
     * Ask the application's guard whether each open session may continue, and
     * end the ones it no longer allows. A guard that throws keeps the session.
     */
    public function reauthorize(): void
    {
        if ($this->guard === null) {
            return;
        }

        foreach ($this->descriptors as $id => $session) {
            try {
                $allowed = $this->guard->stillAllowed($session);
            } catch (\Throwable $e) {
                // Once per session until the guard answers again: a guard
                // that is down must not write a line per shell per interval.
                if (! isset($this->guardFailing[$id])) {
                    $this->guardFailing[$id] = true;
                    Log::error("[web-terminal-stream] the session guard failed for session {$session->sessionId}; the session stays open until it answers: {$e->getMessage()}");
                }

                continue;
            }

            unset($this->guardFailing[$id]);

            if (! $allowed) {
                Log::info("[web-terminal-stream] ending session {$session->sessionId}: no longer allowed by the application");
                $this->closeSession($id, self::CLOSE_REVOKED, 'access revoked');
            }
        }
    }

    /**
     * The sessions open on this process, as the guard sees them.
     *
     * @return list<SessionDescriptor>
     */
    public function openSessions(): array
    {
        return array_values($this->descriptors);
    }

    /**
     * A Close frame's reason is at most 123 bytes of valid UTF-8.
     */
    public static function closeReason(string $reason): string
    {
        // No control or format characters: the sentence may be written into
        // a terminal, and it may carry a name somebody else chose.
        $reason = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', mb_scrub($reason, 'UTF-8')) ?? '';
        $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');

        return mb_strcut($reason, 0, 120, 'UTF-8');
    }

    /**
     * Terminate every live session and clear all state.
     *
     * Wired to SIGINT/SIGTERM by the provider so Ctrl-C on `terminal-stream:serve`
     * tears down PTYs and SSH channels instead of orphaning them.
     */
    public function shutdown(): void
    {
        foreach (array_keys($this->bridges) as $id) {
            $this->closeSession($id, self::CLOSE_SHUTDOWN, 'server shutting down');
        }
    }

    /**
     * Number of live sessions — exposed for health checks and tests.
     */
    public function activeConnectionCount(): int
    {
        return count($this->bridges);
    }
}
