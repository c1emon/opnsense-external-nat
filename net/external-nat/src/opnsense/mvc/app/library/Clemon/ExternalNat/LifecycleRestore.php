<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Prepare a separate replacement and invalidate old device observations after isolated recovery. */
final class LifecycleRestore
{
    /** Also required after restoring an appliance snapshot that can include the previous /var/run. */
    public static function resetEvidence(StateStore $store, string $revision): array
    {
        return $store->locked(static function ($lock) use ($store, $revision) {
            $state = $store->mappings();
            if ($state['revision'] !== $revision || !$state['emergencyDisabled']
                || StateStore::markers($lock) || $store->disabling()) {
                throw new \DomainException('RestoreProtectionUnconfirmed');
            }
            $store->stability->invalidate();
            $store->hint->reset();
            $file = $store->evidenceFile;
            clearstatcache(true, $file);
            if ((is_link($file) || file_exists($file)) && !unlink($file)) {
                throw new RuntimeException('Cannot reset previous observations');
            }
            self::resetContinuity($state);
            $saved = $store->saveMappings($state, cleanupOnly: true);
            return ['revision' => $saved['revision'], 'emergencyDisabled' => true, 'evidenceReset' => true];
        });
    }

    private static function resetContinuity(array &$state): void
    {
        foreach ($state['records'] as &$row) {
            if (DynamicRows::parent($row) && $row['entry']['family'] === 'IPv4') {
                $row['reset'] = true;
            }
        }
    }

    public static function prepare(string $source, string $workspace, string $revision): array
    {
        if (!MappingRecord::version($revision) || LifecycleBackup::verify($source)['revision'] !== $revision) {
            throw new RuntimeException('Unexpected backup revision');
        }
        LifecycleBackup::checkDestination($workspace);
        $mask = umask(0077);
        try {
            if (!mkdir($workspace, 0700)) {
                throw new RuntimeException('New private workspace required');
            }
            // An interruption leaves only an unpublished work directory. Retain it for inspection.
            $work = "$workspace/incomplete";
            LifecycleBackup::stage($source, $work);
            $offline = new StateStore($work, "$workspace/offline.lock");
            $state = $offline->mappings();
            if ($state['revision'] !== $revision) {
                throw new RuntimeException('Backup changed');
            }
            $state['emergencyDisabled'] = true;
            MappingRecovery::restrictRecords($state['records']);
            self::resetContinuity($state);
            $saved = $offline->saveMappings($state, cleanupOnly: true);
            $result = LifecycleBackup::verify($work);
            if (!$saved['emergencyDisabled'] || $saved['revision'] !== $result['revision']
                || !rename($work, "$workspace/ready")) {
                throw new RuntimeException('Offline protection unconfirmed');
            }
            return $result + ['sourceRevision' => $revision, 'emergencyDisabled' => true,
                'retiring' => $saved['retiring'], 'installed' => false];
        } finally {
            umask($mask);
        }
    }
}
