<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\Security;

use MWGuerra\WebTerminalStream\Contracts\SessionGuard;
use MWGuerra\WebTerminalStream\Data\SessionDescriptor;

/**
 * The default guard: every session the token and the connection policy let
 * through may open and may stay.
 */
final class OpenSessionGuard implements SessionGuard
{
    public function refusal(SessionDescriptor $session, array $open): ?string
    {
        return null;
    }

    public function stillAllowed(SessionDescriptor $session): bool
    {
        return true;
    }
}
