<?php

namespace Clemon\ExternalNat;

final class RetryDelay
{
    public static function seconds(int $failures): int
    {
        return [60, 120, 240, 480, 960, 1800][min(6, $failures) - 1];
    }

    public static function failed(array &$row): void
    {
        $failures = ($row['retry']['failures'] ?? 0) + 1;
        // Keep declaration fields before the separately stored attempt for strict readback.
        $row = ['retry' => ['failures' => $failures, 'due' => time() + self::seconds($failures)]] + $row;
    }

    public static function due(array $row): bool
    {
        return !isset($row['retry']) || $row['retry']['due'] <= time();
    }

    public static function identity(array $row): string
    {
        return implode('/', [$row['mappingVersion'], $row['endpointVersion'], $row['retry']['failures'], $row['retry']['due']]);
    }
}
