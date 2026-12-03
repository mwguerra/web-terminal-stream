<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\Security;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * What the application said about a terminal (its log identifier and
 * metadata), carried from the place a token is issued to the server that
 * opens the session — beside the connection config, under the same one-time
 * session id, and never through the browser.
 *
 * It is a separate cache entry on purpose: a server still running the previous
 * release reads the config exactly as before and simply never looks here.
 */
final class SessionContext
{
    private const PREFIX = 'terminal-stream-ctx:';

    /**
     * @param  array<string, mixed>  $metadata
     */
    public static function store(string $sessionId, ?string $identifier, array $metadata, int $ttl): void
    {
        if ($identifier === null && $metadata === []) {
            return;
        }

        Cache::put(self::PREFIX.$sessionId, encrypt([
            'identifier' => $identifier,
            'metadata' => $metadata,
        ]), $ttl);
    }

    /**
     * One-time read by the server. Anything unreadable is "no context": a
     * session must never fail to open because of what describes it.
     *
     * @return array{identifier: string|null, metadata: array<string, mixed>}
     */
    public static function pull(string $sessionId, Encrypter $encrypter): array
    {
        $empty = ['identifier' => null, 'metadata' => []];

        try {
            $raw = Cache::pull(self::PREFIX.$sessionId);

            if ($raw === null) {
                return $empty;
            }

            $context = is_array($raw) ? $raw : $encrypter->decrypt($raw);
        } catch (Throwable) {
            return $empty;
        }

        if (! is_array($context)) {
            return $empty;
        }

        return [
            'identifier' => is_string($context['identifier'] ?? null) ? $context['identifier'] : null,
            'metadata' => is_array($context['metadata'] ?? null) ? $context['metadata'] : [],
        ];
    }
}
