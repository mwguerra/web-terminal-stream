<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\Data;

use MWGuerra\WebTerminalStream\Enums\ConnectionType;

/**
 * What the server knows about one terminal session: who opened it, where it
 * goes, and how the application described it (`->log(identifier:)` and
 * `->logMetadata()`, which travel server-side and never through the browser).
 *
 * It carries no credential: neither the password nor the private key.
 */
final readonly class SessionDescriptor
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $sessionId,
        public ConnectionType $connectionType,
        public int|string|null $userId = null,
        public ?string $host = null,
        public ?int $port = null,
        public ?string $sshUsername = null,
        public ?string $terminalIdentifier = null,
        public array $metadata = [],
        public int $startedAt = 0,
    ) {}
}
