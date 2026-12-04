<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket\Isolation;

use MWGuerra\WebTerminalStream\Data\SessionDescriptor;
use MWGuerra\WebTerminalStream\Enums\ConnectionType;

/**
 * What a session process and its supervisor say to each other: one JSON
 * object per line, over a socket pair nobody else holds.
 *
 * @internal
 */
final class Wire
{
    /**
     * @param  array<string, mixed>  $message
     */
    public static function line(array $message): string
    {
        $json = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        return ($json === false ? '{}' : $json)."\n";
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function read(string $line): ?array
    {
        $message = json_decode(trim($line), true);

        return is_array($message) ? $message : null;
    }

    /**
     * @return array<string, mixed>
     */
    public static function descriptor(SessionDescriptor $session): array
    {
        return [
            'sessionId' => $session->sessionId,
            'connectionType' => $session->connectionType->value,
            'userId' => $session->userId,
            'host' => $session->host,
            'port' => $session->port,
            'sshUsername' => $session->sshUsername,
            'terminalIdentifier' => $session->terminalIdentifier,
            'metadata' => $session->metadata,
            'startedAt' => $session->startedAt,
        ];
    }

    /**
     * @param  mixed  $data
     */
    public static function toDescriptor($data): ?SessionDescriptor
    {
        if (! is_array($data) || ! is_string($data['sessionId'] ?? null)) {
            return null;
        }

        $type = ConnectionType::tryFrom((string) ($data['connectionType'] ?? ''));

        if ($type === null) {
            return null;
        }

        $userId = $data['userId'] ?? null;

        return new SessionDescriptor(
            sessionId: $data['sessionId'],
            connectionType: $type,
            userId: is_int($userId) || is_string($userId) ? $userId : null,
            host: is_string($data['host'] ?? null) ? $data['host'] : null,
            port: is_int($data['port'] ?? null) ? $data['port'] : null,
            sshUsername: is_string($data['sshUsername'] ?? null) ? $data['sshUsername'] : null,
            terminalIdentifier: is_string($data['terminalIdentifier'] ?? null) ? $data['terminalIdentifier'] : null,
            metadata: is_array($data['metadata'] ?? null) ? $data['metadata'] : [],
            startedAt: is_int($data['startedAt'] ?? null) ? $data['startedAt'] : 0,
        );
    }
}
