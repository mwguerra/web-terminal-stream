<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\Events;

use Illuminate\Foundation\Events\Dispatchable;
use MWGuerra\WebTerminalStream\Enums\ConnectionType;

/**
 * A shell was opened: dispatched by the WebSocket SERVER, in its own process,
 * right after the PTY (or the SSH session) started.
 *
 * This is the event to audit on. {@see TerminalConnectedEvent} is fired by the
 * Livewire component when the BROWSER says its socket opened — a client that
 * asks for a token and opens the socket by hand never makes that call, and one
 * that repeats it announces sessions that do not exist. This one cannot be
 * skipped or invented by a client: no session starts without passing here.
 *
 * `terminalIdentifier` and `metadata` are what the application configured with
 * `->log(identifier:, metadata:)`; they travel server-side with the session and
 * never come from the request that opens the socket. They are empty for a
 * session whose token was issued for a client-supplied config.
 *
 * It runs inside the server's event loop: keep listeners short, and note that
 * there is no HTTP request and nobody signed in — the account is `userId`.
 */
final class TerminalSessionStartedEvent
{
    use Dispatchable;

    /**
     * @param  array<string, mixed>  $metadata
     * @param  string|null  $remoteAddress  the peer of the socket (a reverse proxy, when there is one)
     * @param  string|null  $forwardedFor  the handshake's X-Forwarded-For header, as received: trust it only behind your own proxy
     */
    public function __construct(
        public readonly string $sessionId,
        public readonly ConnectionType $connectionType,
        public readonly ?string $host = null,
        public readonly ?int $port = null,
        public readonly ?string $sshUsername = null,
        public readonly int|string|null $userId = null,
        public readonly ?string $terminalIdentifier = null,
        public readonly array $metadata = [],
        public readonly ?string $remoteAddress = null,
        public readonly ?string $forwardedFor = null,
    ) {}
}
