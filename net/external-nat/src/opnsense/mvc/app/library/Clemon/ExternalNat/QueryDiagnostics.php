<?php
namespace Clemon\ExternalNat;

/** Local diagnostics only. Never expose driver messages or change Gateway v1 reasons. */
final class QueryDiagnostics
{
    public static function reason(\Throwable $error): string
    {
        return match (true) {
            $error instanceof StateBusy => 'StateBusy',
            $error instanceof FilterBusy => 'FilterBusy',
            $error instanceof FilterUnavailable => 'FilterUnavailable',
            $error instanceof StorageUnavailable => 'StorageUnavailable',
            $error instanceof StateInvalid => 'StateInvalid',
            // Primary SQLite result codes, including extended variants. LOCKED is not BUSY.
            $error instanceof \SQLite3Exception => match ($error->getCode() & 0xff) {
                5 => 'StorageBusy',
                11, 26 => 'StateInvalid', // CORRUPT, NOTADB
                default => 'StorageUnavailable',
            },
            default => 'EvidenceIncomplete',
        };
    }
}
