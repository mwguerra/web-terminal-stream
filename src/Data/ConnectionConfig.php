<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\Data;

use InvalidArgumentException;
use MWGuerra\WebTerminalStream\Enums\ConnectionType;

/**
 * Data Transfer Object for connection configuration.
 *
 * This readonly class holds all configuration needed to establish
 * a connection for command execution.
 */
readonly class ConnectionConfig
{
    /**
     * @param  ConnectionType  $type  The type of connection
     * @param  string|null  $host  The host to connect to (required for SSH)
     * @param  string|null  $username  The username for authentication
     * @param  string|null  $password  The password for authentication (mutually exclusive with privateKey for SSH)
     * @param  string|null  $privateKey  Private key content for SSH authentication
     * @param  string|null  $passphrase  Passphrase for encrypted private key
     * @param  int|null  $port  The port to connect to (uses default if null)
     * @param  int  $timeout  Connection/command timeout in seconds
     * @param  string|null  $workingDirectory  Working directory for command execution
     * @param  array<string, string>  $environment  Additional environment variables
     * @param  string|null  $route  Opaque value for the application's SshDialer (how to reach the host); never shown
     * @param  string|null  $runAs  SSH only: once logged in (as root), switch to this account (`runuser`) — an `exit` ends the session
     * @param  string|null  $startupCommand  SSH only: a command run in the shell as soon as it opens (after `cd` and `runAs`)
     */
    public function __construct(
        public ConnectionType $type,
        public ?string $host = null,
        public ?string $username = null,
        public ?string $password = null,
        public ?string $privateKey = null,
        public ?string $passphrase = null,
        public ?int $port = null,
        public int $timeout = 10,
        public ?string $workingDirectory = null,
        public array $environment = [],
        public ?string $route = null,
        public ?string $runAs = null,
        public ?string $startupCommand = null,
    ) {
        $this->validate();
    }

    /**
     * Create a local connection configuration.
     */
    public static function local(
        int $timeout = 10,
        ?string $workingDirectory = null,
        array $environment = [],
    ): self {
        return new self(
            type: ConnectionType::Local,
            timeout: $timeout,
            workingDirectory: $workingDirectory,
            environment: $environment,
        );
    }

    /**
     * Create an SSH connection configuration with password authentication.
     */
    public static function sshWithPassword(
        string $host,
        string $username,
        string $password,
        ?int $port = null,
        int $timeout = 10,
        ?string $workingDirectory = null,
        array $environment = [],
    ): self {
        return new self(
            type: ConnectionType::SSH,
            host: $host,
            username: $username,
            password: $password,
            port: $port,
            timeout: $timeout,
            workingDirectory: $workingDirectory,
            environment: $environment,
        );
    }

    /**
     * Create an SSH connection configuration with key authentication.
     */
    public static function sshWithKey(
        string $host,
        string $username,
        string $privateKey,
        ?string $passphrase = null,
        ?int $port = null,
        int $timeout = 10,
        ?string $workingDirectory = null,
        array $environment = [],
    ): self {
        return new self(
            type: ConnectionType::SSH,
            host: $host,
            username: $username,
            privateKey: $privateKey,
            passphrase: $passphrase,
            port: $port,
            timeout: $timeout,
            workingDirectory: $workingDirectory,
            environment: $environment,
        );
    }

    /**
     * Create from an array of configuration values.
     *
     * @param  array<string, mixed>  $config
     */
    public static function fromArray(array $config): self
    {
        $type = $config['type'] ?? 'local';

        if (is_string($type)) {
            $type = ConnectionType::from($type);
        }

        return new self(
            type: $type,
            host: $config['host'] ?? null,
            username: $config['username'] ?? null,
            password: $config['password'] ?? null,
            privateKey: $config['private_key'] ?? null,
            passphrase: $config['passphrase'] ?? $config['private_key_passphrase'] ?? null,
            port: $config['port'] ?? null,
            timeout: $config['timeout'] ?? 10,
            workingDirectory: $config['working_directory'] ?? null,
            environment: $config['environment'] ?? [],
            route: is_string($config['route'] ?? null) ? $config['route'] : null,
            runAs: self::filledString($config['run_as'] ?? null),
            startupCommand: self::filledString($config['startup_command'] ?? null),
        );
    }

    /**
     * Get the effective port (configured or default for connection type).
     */
    public function effectivePort(): ?int
    {
        return $this->port ?? $this->type->defaultPort();
    }

    /**
     * Check if this configuration uses key-based authentication.
     */
    public function usesKeyAuthentication(): bool
    {
        return $this->privateKey !== null;
    }

    /**
     * Check if this configuration uses password authentication.
     */
    public function usesPasswordAuthentication(): bool
    {
        return $this->password !== null && $this->privateKey === null;
    }

    /**
     * Convert to array (excluding sensitive data).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'host' => $this->host,
            'username' => $this->username,
            'port' => $this->port,
            'timeout' => $this->timeout,
            'working_directory' => $this->workingDirectory,
            'run_as' => $this->runAs,
            'uses_key_auth' => $this->usesKeyAuthentication(),
        ];
    }

    /**
     * Convert to the full wire-format array handed to the PTY bridge
     * and Livewire connection props. Includes credentials — never log
     * or display this; use toArray() for anything user-facing.
     *
     * @return array<string, mixed>
     */
    public function toTransportArray(): array
    {
        return [
            'type' => $this->type->value,
            'host' => $this->host,
            'username' => $this->username,
            'password' => $this->password,
            'private_key' => $this->privateKey,
            'passphrase' => $this->passphrase,
            'port' => $this->port,
            'timeout' => $this->timeout,
            'working_directory' => $this->workingDirectory,
            'environment' => $this->environment,
        ] + array_filter([
            'route' => $this->route,
            'run_as' => $this->runAs,
            'startup_command' => $this->startupCommand,
        ], fn (?string $value): bool => $value !== null);
    }

    /**
     * Validate the configuration.
     *
     * @throws InvalidArgumentException
     */
    private function validate(): void
    {
        if ($this->runAs !== null && preg_match('/^[a-z_][a-z0-9_-]{0,31}$/i', $this->runAs) !== 1) {
            throw new InvalidArgumentException('runAs must be a plain account name.');
        }

        if ($this->type->requiresCredentials()) {
            if ($this->host === null || $this->host === '') {
                throw new InvalidArgumentException(
                    "Host is required for {$this->type->value} connections"
                );
            }

            if ($this->username === null || $this->username === '') {
                throw new InvalidArgumentException(
                    "Username is required for {$this->type->value} connections"
                );
            }

            if ($this->type === ConnectionType::SSH) {
                if ($this->password === null && $this->privateKey === null) {
                    throw new InvalidArgumentException(
                        'Either password or private key is required for SSH connections'
                    );
                }
            }
        }

        if ($this->timeout < 1) {
            throw new InvalidArgumentException('Timeout must be at least 1 second');
        }

        if ($this->port !== null && ($this->port < 1 || $this->port > 65535)) {
            throw new InvalidArgumentException('Port must be between 1 and 65535');
        }
    }

    /**
     * The line typed into an SSH shell as soon as it opens — with runAs, the
     * command the session runs INSTEAD of a login shell —, or null when there
     * is nothing to do: change to the working directory, switch to the
     * runAs account (with `exec`, so leaving that shell ends the session —
     * never back to the login account), then run the startup command.
     */
    public function sshStartupLine(): ?string
    {
        if ($this->type !== ConnectionType::SSH) {
            return null;
        }

        $steps = [];

        if ($this->workingDirectory !== null && $this->workingDirectory !== '') {
            $steps[] = 'cd -- '.escapeshellarg($this->workingDirectory).($this->runAs !== null ? ' 2>/dev/null || cd' : '');
        }

        if ($this->runAs === null) {
            if ($this->startupCommand !== null) {
                $steps[] = $this->startupCommand;
            }

            // A leading space keeps the line out of the shell history.
            return $steps === [] ? null : ' '.implode('; ', $steps);
        }

        $steps[] = 'clear';

        if ($this->startupCommand !== null) {
            $steps[] = $this->startupCommand;
        }

        $steps[] = 'exec bash -l';
        $user = escapeshellarg($this->runAs);

        return ' exec runuser -u '.$user.' -- env HOME="$(getent passwd '.$user.' | cut -d: -f6)" USER='.$user.' LOGNAME='.$user
            .' bash -c '.escapeshellarg(implode('; ', $steps));
    }

    private static function filledString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? str_replace(["\r", "\n"], ' ', $value) : null;
    }
}
