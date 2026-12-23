<?php

declare(strict_types=1);

use MWGuerra\WebTerminalStream\Data\ConnectionConfig;
use MWGuerra\WebTerminalStream\WebSocket\PtySessionRegistry;
use MWGuerra\WebTerminalStream\WebSocket\TerminalPtyBridge;

beforeEach(function () {
    requireSshTarget();
});

afterEach(function () {
    if (isset($this->bridge)) {
        try {
            $this->bridge->terminate();
        } catch (Throwable) {
            // Already terminated / never started.
        }
    }
});

function makeSshBridge(ConnectionConfig $config): TerminalPtyBridge
{
    $registry = new PtySessionRegistry(sys_get_temp_dir().'/wts-integration-'.uniqid());

    return new TerminalPtyBridge($config, 'integration-session-'.uniqid(), 1, $registry);
}

describe('SSH PTY bridge against the docker sshd container', function () {
    it('authenticates with a password and round-trips an echo', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::sshWithPassword(
            host: $ssh['host'],
            username: $ssh['username'],
            password: $ssh['password'],
            port: $ssh['port'],
            timeout: 10,
        );

        $this->bridge = makeSshBridge($config);
        $this->bridge->start();

        expect($this->bridge->isRunning())->toBeTrue();

        // $((...)) expands remotely, so the typed line never contains the
        // expected marker — only real command output can match.
        $this->bridge->write("echo wts-pw-$((1000+337))\n");

        expect(pollPtyOutput($this->bridge, 'wts-pw-1337'))->toContain('wts-pw-1337');
    });

    it('opens in the working directory', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::sshWithKey(
            host: $ssh['host'],
            username: $ssh['username'],
            privateKey: file_get_contents($ssh['key_path']),
            port: $ssh['port'],
            workingDirectory: '/tmp',
        );

        $this->bridge = makeSshBridge($config);
        $this->bridge->start();
        $this->bridge->write("echo wts-cwd-$((4000+1))-\$(pwd)\n");

        expect(pollPtyOutput($this->bridge, 'wts-cwd-4001-/tmp'))->toContain('wts-cwd-4001-/tmp');
    });

    it('becomes the runAs account in its directory, runs the startup command, and exit ends the session', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::fromArray([
            'type' => 'ssh',
            'host' => $ssh['host'],
            'port' => $ssh['port'],
            'username' => 'root',
            'private_key' => file_get_contents($ssh['key_path']),
            'working_directory' => '/srv/app',
            'run_as' => 'wts-app',
            'startup_command' => 'export WTS_FIRST=$((5000+5))',
        ]);

        $this->bridge = makeSshBridge($config);
        $this->bridge->start();
        $this->bridge->write("echo wts-as-\$(whoami)-\$(pwd)-\$HOME-\$WTS_FIRST\n");

        expect(pollPtyOutput($this->bridge, 'wts-as-wts-app-/srv/app-/home/wts-app-5005'))
            ->toContain('wts-as-wts-app-/srv/app-/home/wts-app-5005');

        // exec: leaving the account's shell ends the shell, never back to root.
        $after = '';

        try {
            $this->bridge->write("exit\n");
            usleep(800_000);
            $this->bridge->write("echo wts-after-\$(whoami)\n");
            $deadline = microtime(true) + 3;
            while (microtime(true) < $deadline) {
                $after .= $this->bridge->read();
                usleep(100_000);
            }
        } catch (Throwable) {
            // The channel is gone: that is the expected end.
        }

        expect($after)->not->toContain('wts-after-root');
    });

    it('never opens a second shell once the first one ended, whatever is typed after exit', function () {
        $ssh = sshTestConfig();
        $this->bridge = makeSshBridge(ConnectionConfig::fromArray([
            'type' => 'ssh',
            'host' => $ssh['host'],
            'port' => $ssh['port'],
            'username' => 'root',
            'private_key' => file_get_contents($ssh['key_path']),
            'run_as' => 'wts-app',
        ]));
        $this->bridge->start();
        $this->bridge->write("echo wts-up-$((7000+7))\n");
        pollPtyOutput($this->bridge, 'wts-up-7007');
        $this->bridge->write("exit\n");

        // Reading the end of the shell and typing on: phpseclib answers either
        // with a new shell of the login account, which is root here.
        $after = '';
        $deadline = microtime(true) + 3;
        while (microtime(true) < $deadline) {
            try {
                $after .= $this->bridge->read();
                $this->bridge->write("echo wts-after-\$(whoami)\n");
            } catch (Throwable) {
                // Refused: what must happen.
            }
            usleep(50_000);
        }

        expect($after)->not->toContain('wts-after-root')
            ->and($this->bridge->isRunning())->toBeFalse();
    });

    it('has no login shell to fall into: an early Ctrl-C ends the session or changes nothing', function (int $waitUs) {
        $ssh = sshTestConfig();
        $this->bridge = makeSshBridge(ConnectionConfig::fromArray([
            'type' => 'ssh',
            'host' => $ssh['host'],
            'port' => $ssh['port'],
            'username' => 'root',
            'private_key' => file_get_contents($ssh['key_path']),
            'run_as' => 'wts-app',
        ]));
        $this->bridge->start();
        usleep($waitUs);

        $said = '';
        $deadline = microtime(true) + 2.5;
        $this->bridge->write("\x03\x03");
        while (microtime(true) < $deadline) {
            try {
                $this->bridge->write("echo wts-early-\$(whoami)\n");
                $said .= $this->bridge->read();
            } catch (Throwable) {
                break;
            }
            usleep(50_000);
        }

        expect($said)->not->toContain('wts-early-root');
    })->with([0, 2_000, 10_000, 40_000]);

    it('resizes the terminal of a runAs session', function () {
        $ssh = sshTestConfig();
        $this->bridge = makeSshBridge(ConnectionConfig::fromArray([
            'type' => 'ssh',
            'host' => $ssh['host'],
            'port' => $ssh['port'],
            'username' => 'root',
            'private_key' => file_get_contents($ssh['key_path']),
            'run_as' => 'wts-app',
        ]));
        $this->bridge->start();
        $this->bridge->write("echo wts-ready-$((8000+8))\n");
        pollPtyOutput($this->bridge, 'wts-ready-8008');
        $this->bridge->resize(123, 45);
        $this->bridge->write("echo wts-size-\$(stty size | tr ' ' x)\n");

        expect(pollPtyOutput($this->bridge, 'wts-size-45x123'))->toContain('wts-size-45x123');
    });

    it('starts in the runAs home when that account cannot enter the directory', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::fromArray([
            'type' => 'ssh',
            'host' => $ssh['host'],
            'port' => $ssh['port'],
            'username' => 'root',
            'private_key' => file_get_contents($ssh['key_path']),
            'working_directory' => '/root',
            'run_as' => 'wts-app',
        ]);

        $this->bridge = makeSshBridge($config);
        $this->bridge->start();
        $this->bridge->write("echo wts-home-$((6000+6))-\$(pwd)\n");

        expect(pollPtyOutput($this->bridge, 'wts-home-6006-/home/wts-app'))->toContain('wts-home-6006-/home/wts-app');
    });

    it('authenticates with the committed private key', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::sshWithKey(
            host: $ssh['host'],
            username: $ssh['username'],
            privateKey: file_get_contents($ssh['key_path']),
            port: $ssh['port'],
            timeout: 10,
        );

        $this->bridge = makeSshBridge($config);
        $this->bridge->start();

        expect($this->bridge->isRunning())->toBeTrue();

        $this->bridge->write("echo wts-key-$((2000+448))\n");

        expect(pollPtyOutput($this->bridge, 'wts-key-2448'))->toContain('wts-key-2448');
    });

    it('authenticates with a passphrase-protected private key', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::sshWithKey(
            host: $ssh['host'],
            username: $ssh['username'],
            privateKey: file_get_contents($ssh['key_pw_path']),
            passphrase: $ssh['key_passphrase'],
            port: $ssh['port'],
            timeout: 10,
        );

        $this->bridge = makeSshBridge($config);
        $this->bridge->start();

        expect($this->bridge->isRunning())->toBeTrue();

        $this->bridge->write("echo wts-kpw-$((3000+559))\n");

        expect(pollPtyOutput($this->bridge, 'wts-kpw-3559'))->toContain('wts-kpw-3559');
    });

    it('propagates resize to the remote PTY', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::sshWithPassword(
            host: $ssh['host'],
            username: $ssh['username'],
            password: $ssh['password'],
            port: $ssh['port'],
            timeout: 10,
        );

        $this->bridge = makeSshBridge($config);
        $this->bridge->start();

        $this->bridge->resize(120, 40);
        $this->bridge->write("stty size\n");

        // `stty size` prints "rows cols".
        expect(pollPtyOutput($this->bridge, '40 120'))->toContain('40 120');
    });

    it('reports not running after terminate', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::sshWithPassword(
            host: $ssh['host'],
            username: $ssh['username'],
            password: $ssh['password'],
            port: $ssh['port'],
            timeout: 10,
        );

        $this->bridge = makeSshBridge($config);
        $this->bridge->start();
        expect($this->bridge->isRunning())->toBeTrue();

        $this->bridge->terminate();

        expect($this->bridge->isRunning())->toBeFalse();
    });

    it('throws on a wrong password', function () {
        $ssh = sshTestConfig();
        $config = ConnectionConfig::sshWithPassword(
            host: $ssh['host'],
            username: $ssh['username'],
            password: 'definitely-not-the-password',
            port: $ssh['port'],
            timeout: 10,
        );

        $bridge = makeSshBridge($config);

        expect(fn () => $bridge->start())
            ->toThrow(RuntimeException::class, 'SSH password authentication failed');
    });
});
