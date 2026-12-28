<?php

namespace Clemon\ExternalNat;

/** One actual attempt owns at most one endpoint slot. */
final class MappingAttempts
{
    public static function countsEndpoint(string $phase, array $attempt): bool
    {
        if ($attempt['endpointVersion'] === null) {
            return false;
        }
        if ($attempt['withdraw'] || $attempt['confirming'] || $attempt['result'] === 'Pending'
            || ($phase === 'Active' && $attempt['result'] === 'Succeeded')) {
            return true;
        }
        // A stopped or failed attempt still owns one slot until all drift is withdrawn.
        foreach ($attempt['deviations'] as $deviation) {
            if ($deviation['withdrawal'] !== 'Verified') {
                return true;
            }
        }
        return false;
    }
}
