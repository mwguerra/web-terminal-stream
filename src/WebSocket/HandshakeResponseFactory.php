<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket;

use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * The responses the WebSocket handshake is built on.
 *
 * ratchet/rfc6455 sets `Sec-WebSocket-Version` to the INTEGER 13. PSR-7
 * accepts only strings there; guzzlehttp/psr7 2 cast it, and 3 throws — so on
 * any installation that resolved psr7 3 the handshake failed and no terminal
 * ever connected. These responses cast a scalar header value to the string it
 * was always sent as, under either version.
 */
final class HandshakeResponseFactory implements ResponseFactoryInterface
{
    public function createResponse(int $code = 200, string $reasonPhrase = ''): ResponseInterface
    {
        return new class($code, [], null, '1.1', $reasonPhrase) extends Response
        {
            public function withHeader($name, $value): MessageInterface
            {
                return parent::withHeader($name, self::asStrings($value));
            }

            public function withAddedHeader($name, $value): MessageInterface
            {
                return parent::withAddedHeader($name, self::asStrings($value));
            }

            private static function asStrings(mixed $value): mixed
            {
                if (is_array($value)) {
                    return array_map(static fn ($item) => is_scalar($item) ? (string) $item : $item, $value);
                }

                return is_scalar($value) ? (string) $value : $value;
            }
        };
    }
}
