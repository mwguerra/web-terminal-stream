<?php

declare(strict_types=1);

namespace MWGuerra\WebTerminalStream\WebSocket\Isolation;

use MWGuerra\WebTerminalStream\Metrics\ServerMetrics;

/**
 * A session process counts nothing itself: it tells the supervisor, which
 * publishes one snapshot for the whole server. A file per session process
 * would read as a fleet of one-session workers.
 *
 * @internal
 */
final class RelayedMetrics extends ServerMetrics
{
    public function __construct(private readonly AdmissionGuard $supervisor)
    {
        parent::__construct('');
    }

    public function sessionOpened(string $type, float $connectMs): void
    {
        $this->supervisor->tell(['t' => 'opened', 'type' => $type, 'ms' => $connectMs]);
        // The last thing this process has to say.
        $this->supervisor->fallSilent();
    }

    public function sessionClosed(string $type): void {}

    public function sweepTook(float $ms): void {}

    public function refusedConnection(string $reason): void
    {
        $this->supervisor->tell(['t' => 'refused', 'reason' => $reason]);
    }

    public function refusedByApplication(): void
    {
        // A limit of the server was already counted by the supervisor, as
        // what it is.
        if (! $this->supervisor->refusedBySupervisor()) {
            $this->supervisor->tell(['t' => 'refused_by_application']);
        }
    }

    public function publish(int $live): void {}

    public function retire(): void {}
}
