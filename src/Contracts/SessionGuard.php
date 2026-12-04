<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\Contracts;

use MWGuerra\WebTerminalStream\Data\SessionDescriptor;

/**
 * The application's say over terminal sessions, asked by the SERVER — the one
 * place no client can go around.
 *
 * The package binds a guard that allows everything, so nothing changes until
 * an application binds its own:
 *
 *     $this->app->bind(SessionGuard::class, MyGuard::class);
 *
 * Both methods run inside the terminal server process, not in a web request:
 * there is no signed-in user, no session and no tenant. Read what you need
 * from the descriptor.
 */
interface SessionGuard
{
    /**
     * Asked once, before the shell is opened. Return a short sentence to
     * refuse the session (it is shown to the person, at most 120 bytes), or
     * null to let it open. Use it for limits the package cannot know — per
     * team, per target machine — by counting `$open`.
     *
     * An exception here refuses the session, and so does an empty string
     * (the person then reads a generic sentence). Control characters are
     * removed from the sentence.
     *
     * @param  list<SessionDescriptor>  $open  the sessions already open on this server process
     */
    public function refusal(SessionDescriptor $session, array $open): ?string;

    /**
     * Asked every `stream.reauthorize_interval_seconds` (0 = never, the
     * default) for each open session. Return false to end it: the account was
     * disabled, lost its role, the machine changed hands.
     *
     * An exception here keeps the session: a database that is down for a
     * moment must not close every shell that is running something. It also
     * means a guard that KEEPS failing ends nobody: this process lives for
     * days, so reconnect what you use (a database handle gone stale) and
     * watch the log — the failure is written once per session.
     */
    public function stillAllowed(SessionDescriptor $session): bool;
}
