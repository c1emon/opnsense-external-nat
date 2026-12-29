<?php
namespace Clemon\ExternalNat;

use Throwable;

/** Disposable UI evidence. No decision about loading or withdrawing rules consumes this file. */
final class ManagementEvidence
{
    private const LIMIT = 8388608;
    private const UNKNOWN = ['checkedAt' => null, 'revision' => null, 'source' => null,
        'complete' => false, 'fresh' => false, 'mappings' => []];

    public static function timely(int $checkedAt, int $tick, int $inspectionMinutes): bool
    {
        $age = time() - $checkedAt;
        $elapsed = intdiv(hrtime(true), 1000000000) - $tick;
        return $age >= 0 && $elapsed >= 0 && abs($age - $elapsed) <= 2
            && max($age, $elapsed) <= ($inspectionMinutes + 1) * 60;
    }

    /** Called with the operation lock held. The hint token is invalidated by boot and failed observations. */
    public static function read(StateStore $store, array $state): array
    {
        try {
            $file = $store->evidenceFile;
            clearstatcache(true, $file);
            $info = @lstat($file);
            if (!$info || $info['mode'] !== 0100600 || $info['uid'] !== 0 || $info['nlink'] !== 1
                || $info['size'] > self::LIMIT || !empty($state['policyUnreadable'])) {
                return self::UNKNOWN;
            }
            $data = json_decode((string)file_get_contents($file), true, 12, JSON_THROW_ON_ERROR);
            if (($data['revision'] ?? null) !== $state['revision'] || !is_string($data['token'] ?? null)
                || !is_array($data['mappings'] ?? null) || !is_int($data['checkedAt'] ?? null)
                || !is_int($data['tick'] ?? null) || !MappingRecord::version($data['sampleId'] ?? null)
                || !in_array($data['source'] ?? null, ['observe', 'inspection', 'snapshot', 'manual'], true)) {
                return self::UNKNOWN;
            }
            $fresh = self::timely($data['checkedAt'], $data['tick'], $state['inspectionMinutes'])
                && $store->hint->token($state['revision']) === $data['token'] && !$store->disabling();
            return ['sampleId' => $data['sampleId'], 'checkedAt' => $data['checkedAt'], 'source' => $data['source'], 'revision' => $data['revision'],
                'complete' => $fresh, 'fresh' => $fresh, 'mappings' => $fresh ? $data['mappings'] : []];
        } catch (Throwable) {
            return self::UNKNOWN;
        }
    }

    /** Called only on complete samples under the operation lock with umask 0077. */
    public static function publish(StateStore $store, string $revision, string $source, array $view): ?string
    {
        $file = $store->evidenceFile;
        $temp = $file . '.new';
        try {
            $mappings = [];
            foreach ($view['mappings'] as $row) {
                $id = '@' . $row['mapping']['mappingId'];
                unset($row['mapping'], $row['deviations']);
                foreach ($row['endpoints'] as &$endpoint) {
                    unset($endpoint['commit']);
                }
                unset($endpoint);
                $mappings[$id] = $row;
            }
            $sampleId = (string)hrtime(true);
            $raw = json_encode(compact('revision', 'source', 'mappings', 'sampleId') + ['token' => $view['changeToken'],
                'checkedAt' => time(), 'tick' => intdiv(hrtime(true), 1000000000)], JSON_THROW_ON_ERROR);
            if (is_file($temp) || is_link($temp)) {
                @unlink($temp);
            }
            if (strlen($raw) <= self::LIMIT && ($handle = @fopen($temp, 'xe'))) {
                try {
                    $written = @fwrite($handle, $raw) === strlen($raw) && @fflush($handle);
                } finally {
                    fclose($handle);
                }
                if ($written && @rename($temp, $file)) {
                    return $sampleId;
                }
            }
        } catch (Throwable) {
            // Optional evidence must never fail the underlying observation.
        }
        foreach ([$temp, $file] as $path) {
            try {
                if (is_file($path)) {
                    @unlink($path);
                }
            } catch (Throwable) {
                // A warning handler may promote filesystem errors to exceptions.
            }
        }
        return null;
    }
}
