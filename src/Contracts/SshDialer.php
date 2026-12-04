<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\Contracts;

use MWGuerra\WebTerminalStream\Data\ConnectionConfig;

/**
 * Where the SSH client really connects for a session.
 *
 * The default dials the configured host and port. An application whose
 * servers are not reachable directly (behind a bastion, on a private network)
 * binds its own and returns the address of whatever leads there — a forwarded
 * local port, a `unix://` socket (port 0). The host and port of the config
 * stay the ones a person recognises: they are what the events, the logs and
 * the host key check name.
 */
interface SshDialer
{
    /**
     * @return array{0: string, 1: int} the address and port handed to the SSH client
     */
    public function dial(ConnectionConfig $config): array;
}
