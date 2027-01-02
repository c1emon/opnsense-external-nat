<?php
namespace Clemon\ExternalNat;

/** One worker round. Only lock acquisition consumes the shared wait budget. */
final class InspectionAttempt
{
    public string $stage = 'boot';
    public int $acquisitionNs = 0;
    public int $sleeps = 0;

    public function diagnostic(\Throwable $error, int $round): string
    {
        return sprintf('round=%d stage=%s reason=%s lockSleeps=%d',
            $round, $this->stage, QueryDiagnostics::reason($error), $this->sleeps);
    }

    public function logFailure(\Throwable $error, string $previous): void
    {
        $busy = $error instanceof FilterBusy || $error instanceof StateBusy;
        $result = $busy ? 'deferred' : 'unconfirmed';
        $details = ($previous === '' ? '' : $previous . ' | ') . $this->diagnostic($error, 2);
        syslog($busy ? LOG_NOTICE : LOG_ERR, "External NAT inspection $result (" . QueryDiagnostics::reason($error)
            . "). " . $details);
    }
}
