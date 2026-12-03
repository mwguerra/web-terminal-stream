<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use MWGuerra\WebTerminalStream\Security\SessionContext;

describe('SessionContext', function () {
    it('carries the identifier and the metadata to one reader', function () {
        SessionContext::store('sess-1', 'server-terminal-42', ['server_id' => '42'], 300);

        expect(SessionContext::pull('sess-1', app('encrypter')))->toBe([
            'identifier' => 'server-terminal-42',
            'metadata' => ['server_id' => '42'],
        ])->and(SessionContext::pull('sess-1', app('encrypter')))->toBe(['identifier' => null, 'metadata' => []]);
    });

    it('stores it encrypted', function () {
        SessionContext::store('sess-2', 'billing-console', ['customer' => 'ACME-SECRET-NAME'], 300);

        $raw = Cache::get('terminal-stream-ctx:sess-2');

        expect($raw)->toBeString()
            ->and($raw)->not->toContain('ACME-SECRET-NAME')
            ->and($raw)->not->toContain('billing-console');
    });

    it('stores nothing when the application said nothing', function () {
        SessionContext::store('sess-3', null, [], 300);

        expect(Cache::has('terminal-stream-ctx:sess-3'))->toBeFalse();
    });

    it('reads anything it cannot understand as no context', function (mixed $stored) {
        Cache::put('terminal-stream-ctx:sess-4', $stored, 300);

        expect(SessionContext::pull('sess-4', app('encrypter')))->toBe(['identifier' => null, 'metadata' => []]);
    })->with([
        'not encrypted by this application' => ['garbage'],
        'a scalar' => [fn () => encrypt('just a string')],
        'wrong shapes inside' => [fn () => encrypt(['identifier' => ['x'], 'metadata' => 'y'])],
    ]);
});
