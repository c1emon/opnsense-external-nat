<?php

namespace Clemon\ExternalNat;

use RuntimeException;

/** Projections of validated declarations. Only actual attempts have PF identities. */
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

    public static function usage(array $declarations): array
    {
        $endpoints = 0;
        foreach ($declarations as $declaration) {
            foreach ($declaration['attempts'] as $attempt) {
                if (self::countsEndpoint($declaration['phase'], $attempt)) {
                    ++$endpoints;
                }
            }
        }
        return ['mappings' => count($declarations), 'endpoints' => $endpoints];
    }

    /** Keep the original entry for admission checks. Never turn a Dynamic grant into a Static one. */
    public static function rows(array $declarations): array
    {
        $rows = [];
        foreach ($declarations as $key => $declaration) {
            $attempts = $declaration['attempts'];
            unset($declaration['attempts']);
            $dynamic = $declaration['entry']['addressType'] === 'Dynamic';
            foreach ($attempts as $attempt) {
                $id = $key;
                if ($dynamic) {
                    // '/' cannot occur in a mapping ID, a canonical IP or a version.
                    $id .= '/' . $declaration['mappingVersion'] . '/' . $attempt['address'] . '/' . $attempt['endpointVersion'];
                } else {
                    unset($attempt['address']);
                }
                if (isset($rows[$id])) {
                    throw new RuntimeException('Ambiguous attempt identity');
                }
                $rows[$id] = $declaration + $attempt;
            }
        }
        return $rows;
    }
}
