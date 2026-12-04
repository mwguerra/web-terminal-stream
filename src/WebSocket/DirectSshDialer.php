<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket;

use MWGuerra\WebTerminalStream\Contracts\SshDialer;
use MWGuerra\WebTerminalStream\Data\ConnectionConfig;

final class DirectSshDialer implements SshDialer
{
    public function dial(ConnectionConfig $config): array
    {
        return [(string) $config->host, $config->port ?? 22];
    }
}
