<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket\Isolation;

use MWGuerra\WebTerminalStream\Data\SessionDescriptor;

/**
 * The supervisor's table of session processes: which exist, which of them
 * were admitted, and as what. It is the one place that sees every session of
 * the server, so the per-account limit is counted here and the list handed to
 * the application's guard comes from here.
 *
 * A process is in the table from its fork to its exit, whatever happens in
 * between: the count is the process list, not a counter somebody must
 * remember to decrement.
 *
 * @internal
 */
final class SessionLedger
{
    /** @var array<int, SessionDescriptor|null> pid => its session, null until admitted */
    private array $processes = [];

    public function __construct(private readonly int $maxSessionsPerUser, private readonly int $maxSessions = 0) {}

    public function register(int $pid): void
    {
        $this->processes[$pid] = null;
    }

    public function forget(int $pid): ?SessionDescriptor
    {
        $session = $this->processes[$pid] ?? null;
        unset($this->processes[$pid]);

        return $session;
    }

    /**
     * @return list<int>
     */
    public function pids(): array
    {
        return array_keys($this->processes);
    }

    /** Every session process, admitted or still at the handshake. */
    public function processes(): int
    {
        return count($this->processes);
    }

    /** The sessions that were admitted. */
    public function admitted(): int
    {
        return count(array_filter($this->processes));
    }

    /**
     * A process asks to open this session.
     *
     * It is asked once: what a process was admitted as is never rewritten,
     * so nothing that later gets hold of its line to the supervisor can
     * change whose session it is.
     *
     * `limit` set = refused, the account is at that many sessions; `full` =
     * refused, the server is at its number of sessions.
     *
     * @return array{limit: int|null, full: bool, open: list<SessionDescriptor>}
     */
    public function admit(int $pid, SessionDescriptor $session): array
    {
        if (($this->processes[$pid] ?? null) !== null) {
            return ['limit' => null, 'full' => true, 'open' => []];
        }

        $open = [];

        foreach ($this->processes as $other => $descriptor) {
            if ($other !== $pid && $descriptor !== null) {
                $open[] = $descriptor;
            }
        }

        if ($this->maxSessionsPerUser > 0 && $session->userId !== null) {
            $sameUser = array_filter($open, static fn (SessionDescriptor $other): bool => $other->userId === $session->userId);

            if (count($sameUser) >= $this->maxSessionsPerUser) {
                return ['limit' => $this->maxSessionsPerUser, 'full' => false, 'open' => $open];
            }
        }

        if ($this->maxSessions > 0 && count($open) >= $this->maxSessions) {
            return ['limit' => null, 'full' => true, 'open' => $open];
        }

        // Counted from now: two sessions asking in the same instant must not
        // both be told there is room.
        if (array_key_exists($pid, $this->processes)) {
            $this->processes[$pid] = $session;
        }

        return ['limit' => null, 'full' => false, 'open' => $open];
    }
}
