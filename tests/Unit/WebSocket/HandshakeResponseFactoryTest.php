<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Message;
use GuzzleHttp\Psr7\ServerRequest;
use MWGuerra\WebTerminalStream\WebSocket\HandshakeResponseFactory;
use Ratchet\RFC6455\Handshake\RequestVerifier;
use Ratchet\RFC6455\Handshake\ServerNegotiator;

/*
 * ratchet/rfc6455 hands PSR-7 an integer header value. guzzlehttp/psr7 3
 * refuses it, and the handshake of every terminal failed on installations
 * that resolved that version.
 */

it('answers the upgrade whatever psr7 version is installed', function () {
    $request = new ServerRequest('GET', 'http://127.0.0.1/', [
        'Host' => '127.0.0.1',
        'Upgrade' => 'websocket',
        'Connection' => 'Upgrade',
        'Sec-WebSocket-Key' => base64_encode(random_bytes(16)),
        'Sec-WebSocket-Version' => '13',
    ]);

    $response = (new ServerNegotiator(new RequestVerifier, new HandshakeResponseFactory))->handshake($request);

    expect($response->getStatusCode())->toBe(101)
        ->and($response->getHeaderLine('Upgrade'))->toBe('websocket')
        ->and(Message::toString($response))->toContain('Sec-WebSocket-Accept:');
});

it('casts scalar header values and leaves strings alone', function () {
    $response = (new HandshakeResponseFactory)->createResponse(426, 'Upgrade Required')
        ->withHeader('X-Number', 13)
        ->withAddedHeader('X-List', [1, 'two'])
        ->withHeader('X-Text', 'plain');

    expect($response->getStatusCode())->toBe(426)
        ->and($response->getReasonPhrase())->toBe('Upgrade Required')
        ->and($response->getHeaderLine('X-Number'))->toBe('13')
        ->and($response->getHeader('X-List'))->toBe(['1', 'two'])
        ->and($response->getHeaderLine('X-Text'))->toBe('plain');
});

it('is what the server negotiates with', function () {
    $source = file_get_contents(__DIR__.'/../../../src/WebSocket/ReactPhpWebSocketServer.php');

    expect($source)->toContain('new HandshakeResponseFactory')
        ->and($source)->not->toContain('new HttpFactory');
});
