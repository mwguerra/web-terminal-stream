<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket\Isolation;

use MWGuerra\WebTerminalStream\Contracts\SessionGuard;
use MWGuerra\WebTerminalStream\Data\SessionDescriptor;
use RuntimeException;

/**
 * The guard a session process uses. A session process sees only itself, so
 * the question "is there room?" goes to the supervisor, which sees them all:
 * it applies the per-account limit and answers with every session open on the
 * server — which is what the application's own guard is then asked with.
 *
 * @internal
 */
final class AdmissionGuard implements SessionGuard
{
    /**
     * @param  resource  $control  this process's end of the socket pair
     */
    public function __construct(
        private readonly SessionGuard $inner,
        private $control,
        private readonly float $timeoutSeconds = 5.0,
    ) {}

    private bool $refusedBySupervisor = false;

    public function refusal(SessionDescriptor $session, array $open): ?string
    {
        $answer = $this->ask(['t' => 'admit', 'session' => Wire::descriptor($session)]);

        $this->refusedBySupervisor = true;

        // The server is at its number of sessions: the generic sentence.
        if (($answer['full'] ?? false) === true) {
            return '';
        }

        if (is_int($answer['limit'] ?? null)) {
            return trans_choice('web-terminal-stream::terminal.closed.user_limit', $answer['limit'], ['count' => $answer['limit']]);
        }

        $this->refusedBySupervisor = false;

        $everyone = [];

        foreach (is_array($answer['open'] ?? null) ? $answer['open'] : [] as $other) {
            $descriptor = Wire::toDescriptor($other);

            if ($descriptor !== null) {
                $everyone[] = $descriptor;
            }
        }

        return $this->inner->refusal($session, $everyone);
    }

    /** Whether the last refusal was the supervisor's (a limit of the server) and not the application's. */
    public function refusedBySupervisor(): bool
    {
        return $this->refusedBySupervisor;
    }

    /**
     * Nothing more will be said to the supervisor. A local shell inherits
     * this process's descriptors, this line included: once the session is
     * open the line is closed for writing, for whoever holds it.
     */
    public function fallSilent(): void
    {
        @stream_socket_shutdown($this->control, STREAM_SHUT_WR);
    }

    public function stillAllowed(SessionDescriptor $session): bool
    {
        return $this->inner->stillAllowed($session);
    }

    /**
     * Tell the supervisor something it needs no answer to.
     *
     * @param  array<string, mixed>  $message
     */
    public function tell(array $message): void
    {
        @fwrite($this->control, Wire::line($message));
    }

    /**
     * @param  array<string, mixed>  $message
     * @return array<string, mixed>
     */
    private function ask(array $message): array
    {
        // No answer is a refusal: the caller treats a guard that throws at
        // the door as one.
        if (@fwrite($this->control, Wire::line($message)) === false) {
            throw new RuntimeException('The terminal supervisor is gone.');
        }

        $seconds = (int) floor($this->timeoutSeconds);
        stream_set_timeout($this->control, $seconds, (int) (($this->timeoutSeconds - $seconds) * 1_000_000));

        $line = fgets($this->control);
        $answer = is_string($line) ? Wire::read($line) : null;

        if ($answer === null) {
            throw new RuntimeException('The terminal supervisor did not answer.');
        }

        return $answer;
    }
}
