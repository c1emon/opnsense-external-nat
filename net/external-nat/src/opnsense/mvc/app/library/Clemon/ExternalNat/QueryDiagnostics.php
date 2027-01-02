<?php
namespace Clemon\ExternalNat;

/** Local diagnostics only. Never expose driver messages or change Gateway v1 reasons. */
final class QueryDiagnostics
{
    /** Standalone scripts only. PHP warnings can include paths and SQL, even on a handled failure. */
    public static function guardOutput(): void
    {
        set_error_handler(static function (int $level): bool {
            if (error_reporting() & $level) {
                syslog(LOG_WARNING, 'External NAT worker runtime warning');
            }
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED);
    }

    public static function log(string $operation, \Throwable $error): string
    {
        $reason = self::reason($error);
        $level = $error instanceof StateBusy || $error instanceof FilterBusy ? LOG_NOTICE : LOG_ERR;
        syslog($level, "External NAT $operation unconfirmed ($reason)");
        return $reason;
    }

    public static function console(\Throwable $error): string
    {
        return match (self::reason($error)) {
            'StateBusy' => 'External NAT is busy. Another operation is in progress. Retry shortly.',
            'FilterBusy' => 'Firewall operation in progress. Retry after it completes.',
            'StorageBusy' => 'External NAT database is busy. State unconfirmed. Recheck shortly.',
            'FilterUnavailable' => 'Firewall lock unavailable. Check the system filter before verifying mappings.',
            'StorageUnavailable' => 'External NAT storage unavailable. Check storage and permissions before making changes.',
            'StateInvalid' => 'Invalid External NAT state. Stop changes and verify storage and protection. Isolate if protection is uncertain.',
            default => 'External NAT query unconfirmed. Check device logs and verify protection before making changes.',
        };
    }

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
