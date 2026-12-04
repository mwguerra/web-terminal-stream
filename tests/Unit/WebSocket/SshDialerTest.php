<?php

declare(strict_types=1);

use MWGuerra\WebTerminalStream\Contracts\SshDialer;
use MWGuerra\WebTerminalStream\Data\ConnectionConfig;
use MWGuerra\WebTerminalStream\WebSocket\DirectSshDialer;
use MWGuerra\WebTerminalStream\WebSocket\PtySessionRegistry;
use MWGuerra\WebTerminalStream\WebSocket\TerminalPtyBridge;

function sshConfig(array $extra = []): ConnectionConfig
{
    return ConnectionConfig::fromArray($extra + [
        'type' => 'ssh', 'host' => '10.10.30.2', 'port' => 6985, 'username' => 'root', 'password' => 'x', 'timeout' => 1,
    ]);
}

it('dials the configured host and port unless the application says otherwise', function () {
    expect(app(SshDialer::class))->toBeInstanceOf(DirectSshDialer::class)
        ->and(app(SshDialer::class)->dial(sshConfig()))->toBe(['10.10.30.2', 6985])
        ->and(app(SshDialer::class)->dial(sshConfig(['port' => null])))->toBe(['10.10.30.2', 22]);
});

it('carries the route with the transport config and keeps it out of the displayable one', function () {
    $config = sshConfig(['route' => 'server-1']);

    expect($config->route)->toBe('server-1')
        ->and($config->toTransportArray()['route'])->toBe('server-1')
        ->and(ConnectionConfig::fromArray($config->toTransportArray())->route)->toBe('server-1')
        ->and($config->toArray())->not->toHaveKey('route')
        ->and(sshConfig()->toTransportArray())->not->toHaveKey('route')
        ->and(sshConfig(['route' => ['x']])->route)->toBeNull();
});

it('connects where the bound dialer points, not at the configured host', function () {
    $dialer = new class implements SshDialer
    {
        public ?string $dialed = null;

        public function dial(ConnectionConfig $config): array
        {
            $this->dialed = $config->route;

            // Nothing listens here: the session fails at once, having dialed it.
            return ['unix://'.sys_get_temp_dir().'/wts-no-such-'.uniqid().'.sock', 0];
        }
    };
    app()->instance(SshDialer::class, $dialer);

    $bridge = new TerminalPtyBridge(sshConfig(['route' => 'server-1']), 's', 1, new PtySessionRegistry(sys_get_temp_dir().'/test-'.uniqid()));

    $error = null;
    try {
        $bridge->start();
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }

    expect($dialer->dialed)->toBe('server-1')
        ->and($error)->toContain('wts-no-such-')
        ->and($error)->not->toContain('10.10.30.2');
});
