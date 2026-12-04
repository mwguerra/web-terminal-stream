<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\Contracts;

use MWGuerra\WebTerminalStream\Data\SessionDescriptor;

/**
 * Keeps what a terminal showed, for applications that must be able to look at
 * a session afterwards (an audit of privileged shells, for instance).
 *
 * Nothing is bound by default and nothing is recorded: bind your own
 * implementation to turn it on.
 *
 * Only the OUTPUT is handed over — what the server sent to the browser, in
 * order. What the person typed is never given to a recorder, so a password
 * typed at a prompt that does not echo is not in a recording. Output can still
 * hold secrets (a `cat .env`): store it as you would store them.
 *
 * Every method runs inside the terminal server, between two reads of a
 * session: keep them short (append to a buffer, write in batches). A recorder
 * that throws stops the recording of that session and never the session.
 *
 * Bind it with `bind()`, not as a singleton resolved at boot: with one
 * process per session, every session process must get its own.
 */
interface SessionRecorder
{
    /**
     * Whether this session is recorded. Asked once, when the session opens.
     */
    public function records(SessionDescriptor $session): bool;

    /**
     * A piece of what the terminal showed: valid UTF-8, exactly as handed to
     * the browser's connection (a piece is recorded even if the connection
     * drops before delivering it).
     */
    public function output(SessionDescriptor $session, string $text): void;

    /**
     * The session is over; nothing more comes for it. Called once for every
     * session records() took, also after output() threw. Best effort: a
     * server process that is killed or crashes cannot call it, so do not
     * depend on it to make what output() received durable.
     */
    public function ended(SessionDescriptor $session): void;
}
